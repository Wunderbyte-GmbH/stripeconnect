<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

namespace local_stripeconnect\local;

use local_stripeconnect\hook\refund_application_fee;
use Stripe\Exception\ApiErrorException;
use Stripe\StripeClient;
use Stripe\StripeObject;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/payment/gateway/stripe/.extlib/stripe-php/init.php');

/**
 * Refunds paygw_stripe payments to the original payment method.
 *
 * Express payments (row in local_stripeconnect_payment) are refunded with reverse_transfer and without the
 * application fee; then the amount the refund_application_fee hook answers is returned to the connected account by a
 * partial application fee refund (#2631, plan decisions #2661). A failed fee refund stays pending and is retried by
 * the task retry_fee_refunds. Platform payments are found by the metadata paygw_stripe puts on the PaymentIntent
 * and refunded plainly.
 *
 * @package    local_stripeconnect
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class refund_service {
    /** @var string Stripe refund reason sent with every refund; the caller's reason goes to the metadata. */
    private const STRIPE_REASON = 'requested_by_customer';

    /**
     * Constructor.
     *
     * @param payment_repository $payments Payment rows.
     * @param refund_repository $refunds Refund rows.
     * @param client_provider $clients Stripe clients per payment account.
     */
    public function __construct(
        /** @var payment_repository Payment rows. */
        private readonly payment_repository $payments,
        /** @var refund_repository Refund rows. */
        private readonly refund_repository $refunds,
        /** @var client_provider Stripe clients per payment account. */
        private readonly client_provider $clients
    ) {
    }

    /**
     * Refunds (part of) a payment.
     *
     * @param int $paymentaccountid Payment account of the payment.
     * @param string $component Component of the payable.
     * @param string $paymentarea Payment area of the payable.
     * @param string $itemid Item id of the payable (cart identifier for local_shopping_cart).
     * @param int $amount Amount to refund in cents.
     * @param string $reason Reason, stored and sent to Stripe as metadata.
     * @param string $idempotencykey Key of the caller; the same key returns the stored result.
     * @return refund_result
     * @throws \coding_exception For an amount below 1 or an empty idempotency key.
     */
    public function refund(
        int $paymentaccountid,
        string $component,
        string $paymentarea,
        string $itemid,
        int $amount,
        string $reason,
        string $idempotencykey
    ): refund_result {
        if ($amount <= 0) {
            throw new \coding_exception("Invalid refund amount {$amount}.");
        }
        if ($idempotencykey === '') {
            throw new \coding_exception('The idempotency key must not be empty.');
        }
        $stored = $this->refunds->find_by_idempotencykey($idempotencykey);
        if ($stored !== null) {
            return refund_result::from_record($stored);
        }

        $metadata = ['reason' => \core_text::substr($reason, 0, 500)];
        try {
            $client = $this->clients->get_client($paymentaccountid);
            $payment = $this->payments->find_paid($component, $paymentarea, $itemid);
            $express = $payment !== null && (int)$payment->paymentaccountid === $paymentaccountid;
            if ($express) {
                if ($payment->status === payment_repository::STATUS_DISPUTED) {
                    return new refund_result(refund_result::STATUS_DISPUTED);
                }
                $paymentid = (int)$payment->id;
                $chargeid = (string)$payment->chargeid;
                $params = [
                    'reverse_transfer' => true,
                    'refund_application_fee' => false,
                    'metadata' => $metadata + ['stripeconnect_paymentid' => (string)$paymentid],
                    'expand' => ['transfer_reversal', 'charge.application_fee'],
                ];
            } else {
                $charge = $this->find_platform_charge($client, $component, $paymentarea, $itemid);
                if ($charge === null) {
                    return new refund_result(refund_result::STATUS_NOTFOUND);
                }
                if (!empty($charge->disputed)) {
                    return new refund_result(refund_result::STATUS_DISPUTED);
                }
                $paymentid = null;
                $chargeid = (string)$charge->id;
                $params = ['metadata' => $metadata];
            }
            $refund = $client->refunds->create(
                ['charge' => $chargeid, 'amount' => $amount, 'reason' => self::STRIPE_REASON] + $params,
                ['idempotency_key' => $idempotencykey]
            );
        } catch (ApiErrorException $e) {
            if ($e->getStripeCode() === 'charge_disputed') {
                return new refund_result(refund_result::STATUS_DISPUTED);
            }
            return new refund_result(refund_result::STATUS_FAILED, error: $e->getMessage());
        }

        $status = self::map_status((string)$refund->status);
        $reversed = (int)($refund->transfer_reversal->amount ?? 0);
        $feeid = null;
        $feeleft = null;
        $fee = $refund->charge->application_fee ?? null;
        if ($fee instanceof StripeObject) {
            $feeid = (string)$fee->id;
            $feeleft = (int)$fee->amount - (int)$fee->amount_refunded;
        } else if ($express && !empty($payment->applicationfeeid)) {
            $feeid = (string)$payment->applicationfeeid;
        }
        $feeamount = 0;
        if ($express && $feeid !== null && $status !== refund_repository::STATUS_FAILED) {
            $claimed = $this->refunds->applicationfee_claimed_for_charge($chargeid);
            $feeamount = $this->fee_to_refund($paymentaccountid, $itemid, (int)$refund->amount, $claimed);
            if ($feeleft !== null) {
                $feeamount = min($feeamount, max(0, $feeleft - $this->pending_fee_for_charge($chargeid)));
            }
        }

        $id = $this->refunds->create(
            $paymentaccountid,
            $paymentid,
            $component,
            $paymentarea,
            $itemid,
            $chargeid,
            (string)$refund->id,
            (int)$refund->amount,
            (string)$refund->currency,
            $reversed,
            0,
            $reason,
            $status,
            $idempotencykey,
            $this->clients->is_livemode($paymentaccountid),
            $feeid,
            $feeamount
        );
        $failurereason = $refund->failure_reason ?? null;
        if ($status === refund_repository::STATUS_FAILED && $failurereason !== null) {
            $this->refunds->update_status($id, $status, (string)$failurereason);
        }
        if ($feeamount > 0) {
            $this->refund_fee($this->refunds->get($id), false);
        }
        return refund_result::from_record($this->refunds->get($id));
    }

    /**
     * Retries the application fee refunds that failed before (task retry_fee_refunds).
     *
     * Before a new attempt Stripe is asked whether an earlier attempt went through although its answer got lost.
     *
     * @return int Number of fee refunds still pending.
     */
    public function retry_pending_fees(): int {
        $left = 0;
        foreach ($this->refunds->find_pending_fee_refunds() as $row) {
            if (!$this->refund_fee($row, true)) {
                $left++;
            }
        }
        return $left;
    }

    /**
     * Returns the stored fee amount of a refund row to the connected account.
     *
     * Each attempt has its own idempotency key, because Stripe keeps refused results under a key; the refund row id
     * goes to the metadata, so a retry finds an attempt whose answer got lost.
     *
     * @param \stdClass $row Refund row with feestatus pending.
     * @param bool $lookup Whether to look for an earlier attempt at Stripe first.
     * @return bool Whether the fee is refunded now.
     */
    private function refund_fee(\stdClass $row, bool $lookup): bool {
        if (empty($row->applicationfeeid)) {
            $this->refunds->fee_failed((int)$row->id, 'no application fee id');
            return false;
        }
        try {
            $client = $this->clients->get_client((int)$row->paymentaccountid);
            if ($lookup) {
                $refunds = $client->applicationFees->allRefunds((string)$row->applicationfeeid, ['limit' => 100]);
                foreach ($refunds->data as $existing) {
                    if (($existing->metadata['stripeconnect_refundid'] ?? null) === (string)$row->id) {
                        $this->refunds->fee_succeeded((int)$row->id, (string)$existing->id, (int)$existing->amount);
                        return true;
                    }
                }
            }
            $feerefund = $client->applicationFees->createRefund(
                (string)$row->applicationfeeid,
                ['amount' => (int)$row->feeamount, 'metadata' => ['stripeconnect_refundid' => (string)$row->id]],
                ['idempotency_key' => $row->idempotencykey . '-fee-' . (int)$row->feeattempts]
            );
        } catch (ApiErrorException $e) {
            $this->refunds->fee_failed((int)$row->id, trim($e->getStripeCode() . ' ' . $e->getMessage()));
            return false;
        }
        $this->refunds->fee_succeeded((int)$row->id, (string)$feerefund->id, (int)$feerefund->amount);
        return true;
    }

    /**
     * Asks local_marketplace how much of the application fee goes back to the provider with this refund.
     *
     * @param int $paymentaccountid
     * @param string $itemid
     * @param int $refundamount Refunded to the customer, in cents.
     * @param int $claimed Fee already refunded or pending for the charge, in cents.
     * @return int Cents.
     */
    private function fee_to_refund(int $paymentaccountid, string $itemid, int $refundamount, int $claimed): int {
        $hook = new refund_application_fee($paymentaccountid, $itemid, $refundamount, $claimed);
        \core\di::get(\core\hook\manager::class)->dispatch($hook);
        return $hook->get_amount();
    }

    /**
     * Fee claimed by refunds of a charge whose fee refund has not reached Stripe yet.
     *
     * Stripe's amount_refunded only counts fee refunds already made; pending ones must be kept free as well.
     *
     * @param string $chargeid
     * @return int Cents.
     */
    private function pending_fee_for_charge(string $chargeid): int {
        $pending = 0;
        foreach ($this->refunds->find_pending_fee_refunds() as $row) {
            if ($row->chargeid === $chargeid) {
                $pending += (int)$row->feeamount;
            }
        }
        return $pending;
    }

    /**
     * Finds the charge of a platform payment by the metadata paygw_stripe put on the PaymentIntent.
     *
     * Stripe's search index can lag up to about a minute behind a new payment.
     *
     * @param StripeClient $client
     * @param string $component
     * @param string $paymentarea
     * @param string $itemid
     * @return StripeObject|null
     */
    private function find_platform_charge(
        StripeClient $client,
        string $component,
        string $paymentarea,
        string $itemid
    ): ?StripeObject {
        $query = "metadata['component']:'" . self::quote($component) . "'" .
            " AND metadata['paymentarea']:'" . self::quote($paymentarea) . "'" .
            " AND metadata['itemid']:'" . self::quote($itemid) . "'" .
            " AND status:'succeeded'";
        $result = $client->paymentIntents->search(['query' => $query, 'expand' => ['data.latest_charge']]);
        $charge = $result->data[0]->latest_charge ?? null;
        return $charge instanceof StripeObject ? $charge : null;
    }

    /**
     * Escapes a value for the Stripe search query language.
     *
     * @param string $value
     * @return string
     */
    private static function quote(string $value): string {
        return str_replace(['\\', "'"], ['\\\\', "\\'"], $value);
    }

    /**
     * Maps a Stripe refund status to the stored status.
     *
     * @param string $stripestatus succeeded, pending, requires_action, failed or canceled.
     * @return string
     */
    public static function map_status(string $stripestatus): string {
        return match ($stripestatus) {
            'succeeded' => refund_repository::STATUS_SUCCEEDED,
            'failed', 'canceled' => refund_repository::STATUS_FAILED,
            default => refund_repository::STATUS_PENDING,
        };
    }
}
