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
 * Express payments (row in local_stripeconnect_payment) are refunded with reverse_transfer and the
 * refund_application_fee hook; platform payments are found by the metadata paygw_stripe puts on the
 * PaymentIntent and refunded plainly.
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
            if ($payment !== null && (int)$payment->paymentaccountid === $paymentaccountid) {
                if ($payment->status === payment_repository::STATUS_DISPUTED) {
                    return new refund_result(refund_result::STATUS_DISPUTED);
                }
                $paymentid = (int)$payment->id;
                $chargeid = (string)$payment->chargeid;
                $params = [
                    'reverse_transfer' => true,
                    'refund_application_fee' => $this->refund_application_fee($paymentaccountid, $itemid),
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
        $feerefunded = 0;
        $fee = $refund->charge->application_fee ?? null;
        if ($fee instanceof StripeObject) {
            // Stripe reports the fee refunded in total; this refund's part is the difference to the stored refunds.
            $feerefunded = max(0, (int)$fee->amount_refunded - $this->refunds->applicationfee_refunded_for_charge($chargeid));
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
            $feerefunded,
            $reason,
            $status,
            $idempotencykey,
            $this->clients->is_livemode($paymentaccountid)
        );
        $failurereason = $refund->failure_reason ?? null;
        if ($status === refund_repository::STATUS_FAILED && $failurereason !== null) {
            $this->refunds->update_status($id, $status, (string)$failurereason);
        }
        return new refund_result($status, (string)$refund->id, (int)$refund->amount, $reversed, $feerefunded, $failurereason);
    }

    /**
     * Asks local_marketplace whether the application fee is refunded pro rata.
     *
     * @param int $paymentaccountid
     * @param string $itemid
     * @return bool
     */
    private function refund_application_fee(int $paymentaccountid, string $itemid): bool {
        $hook = new refund_application_fee($paymentaccountid, $itemid);
        \core\di::get(\core\hook\manager::class)->dispatch($hook);
        return $hook->should_refund();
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
