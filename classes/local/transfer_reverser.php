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

use stdClass;
use Stripe\Exception\ApiErrorException;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/payment/gateway/stripe/.extlib/stripe-php/init.php');

/**
 * Pulls money back from a connected account by reversing (part of) a transfer.
 *
 * Used by local_marketplace for disputes and debt offsets, not for normal refunds (those use
 * reverse_transfer on the refund). The reversals are not stored here, only a transfer id that was missing.
 *
 * @package    local_stripeconnect
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class transfer_reverser {
    /**
     * Constructor.
     *
     * @param client_provider $clients Stripe clients per payment account.
     * @param payment_repository $payments Payment rows.
     */
    public function __construct(
        /** @var client_provider Stripe clients per payment account. */
        private readonly client_provider $clients,
        /** @var payment_repository Payment rows. */
        private readonly payment_repository $payments
    ) {
    }

    /**
     * Transfer of a payment made through the platform.
     *
     * Stripe makes the transfer a moment after the payment, often after checkout.session.completed was handled. A
     * missing id is therefore read from the charge when it is needed, and stored.
     *
     * @param stdClass $payment Row of local_stripeconnect_payment.
     * @return string|null Null if there is no transfer (yet) or Stripe did not answer.
     */
    public function transferid(stdClass $payment): ?string {
        if (!empty($payment->transferid)) {
            return (string)$payment->transferid;
        }
        if (empty($payment->chargeid)) {
            return null;
        }
        try {
            $charge = $this->clients->get_client((int)$payment->paymentaccountid)->charges->retrieve((string)$payment->chargeid);
        } catch (ApiErrorException $e) {
            return null;
        }
        $ids = stripe_ids::of_charge($charge);
        $this->payments->record_stripe_ids((int)$payment->id, $ids);
        return $ids['transferid'];
    }

    /**
     * Reverses (part of) a transfer.
     *
     * @param int $paymentaccountid Payment account whose keys made the transfer.
     * @param string $transferid Stripe transfer (tr_...).
     * @param int $amount Amount in cents.
     * @param string $idempotencykey Key of the caller.
     * @return reversal_result
     * @throws \coding_exception For invalid arguments.
     */
    public function reverse_transfer(
        int $paymentaccountid,
        string $transferid,
        int $amount,
        string $idempotencykey
    ): reversal_result {
        if (!preg_match('/^tr_[A-Za-z0-9]+$/', $transferid)) {
            throw new \coding_exception("Invalid transfer id '{$transferid}'.");
        }
        if ($amount <= 0) {
            throw new \coding_exception("Invalid reversal amount {$amount}.");
        }
        if ($idempotencykey === '') {
            throw new \coding_exception('The idempotency key must not be empty.');
        }

        try {
            $reversal = $this->clients->get_client($paymentaccountid)->transfers->createReversal(
                $transferid,
                ['amount' => $amount],
                ['idempotency_key' => $idempotencykey]
            );
        } catch (ApiErrorException $e) {
            return new reversal_result(
                reversal_result::STATUS_FAILED,
                error: $e->getMessage(),
                errorcode: $e->getStripeCode(),
                uncertain: (int)$e->getHttpStatus() === 0 || (int)$e->getHttpStatus() >= 500
            );
        }
        return new reversal_result(reversal_result::STATUS_OK, (string)$reversal->id, (int)$reversal->amount);
    }

    /**
     * Sends money from the platform to a connected account, e.g. the share reclaimed for a dispute that was won.
     *
     * The platform needs the amount in its available balance; otherwise Stripe refuses and the caller tries again.
     *
     * @param int $paymentaccountid Payment account whose keys are used.
     * @param string $account Connected account (acct_...).
     * @param int $amount Amount in cents.
     * @param string $idempotencykey Key of the caller.
     * @param array<string, string> $metadata Stored on the transfer.
     * @return reversal_result Status, error and uncertainty; reversalid holds the id of the new transfer (tr_...).
     * @throws \coding_exception For invalid arguments.
     */
    public function retransfer(
        int $paymentaccountid,
        string $account,
        int $amount,
        string $idempotencykey,
        array $metadata = []
    ): reversal_result {
        if (!preg_match('/^acct_[A-Za-z0-9]+$/', $account)) {
            throw new \coding_exception("Invalid connected account '{$account}'.");
        }
        if ($amount <= 0) {
            throw new \coding_exception("Invalid transfer amount {$amount}.");
        }
        if ($idempotencykey === '') {
            throw new \coding_exception('The idempotency key must not be empty.');
        }
        try {
            $transfer = $this->clients->get_client($paymentaccountid)->transfers->create(
                [
                    'amount' => $amount,
                    'currency' => strtolower(payout_service::CURRENCY),
                    'destination' => $account,
                    'metadata' => array_map('strval', $metadata),
                ],
                ['idempotency_key' => $idempotencykey]
            );
        } catch (ApiErrorException $e) {
            return new reversal_result(
                reversal_result::STATUS_FAILED,
                error: $e->getMessage(),
                errorcode: $e->getStripeCode(),
                uncertain: (int)$e->getHttpStatus() === 0 || (int)$e->getHttpStatus() >= 500
            );
        }
        return new reversal_result(reversal_result::STATUS_OK, (string)$transfer->id, (int)$transfer->amount);
    }

    /**
     * How much of a transfer can still be pulled back: its amount minus what was reversed so far.
     *
     * @param int $paymentaccountid Payment account whose keys made the transfer.
     * @param string $transferid Stripe transfer (tr_...).
     * @return int|null Cents, null if Stripe did not answer.
     */
    public function transfer_left(int $paymentaccountid, string $transferid): ?int {
        try {
            $transfer = $this->clients->get_client($paymentaccountid)->transfers->retrieve($transferid);
        } catch (ApiErrorException $e) {
            return null;
        }
        return max(0, (int)$transfer->amount - (int)$transfer->amount_reversed);
    }

    /**
     * How much of a transfer was pulled back so far, also outside this plugin (e.g. in the Stripe Dashboard).
     *
     * @param int $paymentaccountid Payment account whose keys made the transfer.
     * @param string $transferid Stripe transfer (tr_...).
     * @return int|null Cents, null if Stripe did not answer.
     */
    public function reversed_amount(int $paymentaccountid, string $transferid): ?int {
        try {
            return (int)$this->clients->get_client($paymentaccountid)->transfers->retrieve($transferid)->amount_reversed;
        } catch (ApiErrorException $e) {
            return null;
        }
    }
}
