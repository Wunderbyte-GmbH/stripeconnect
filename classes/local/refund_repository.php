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

/**
 * Reads and writes the Stripe refunds created by local_stripeconnect.
 *
 * @package    local_stripeconnect
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class refund_repository {
    /** @var string Refund accepted by Stripe, money not returned yet. */
    public const STATUS_PENDING = 'pending';
    /** @var string Refund completed. */
    public const STATUS_SUCCEEDED = 'succeeded';
    /** @var string Refund failed or was canceled. */
    public const STATUS_FAILED = 'failed';

    /** @var string No application fee to refund. */
    public const FEE_NONE = 'none';
    /** @var string Application fee refund still to be made (first attempt or retry). */
    public const FEE_PENDING = 'pending';
    /** @var string Application fee refunded. */
    public const FEE_SUCCEEDED = 'succeeded';

    /** @var string[] Valid statuses. */
    private const STATUSES = [self::STATUS_PENDING, self::STATUS_SUCCEEDED, self::STATUS_FAILED];

    /** @var string Table name. */
    private const TABLE = 'local_stripeconnect_refund';

    /**
     * Stores a refund that Stripe created.
     *
     * @param int $paymentaccountid Payment account whose keys refunded.
     * @param int|null $paymentid Payment row (express payments), null for platform payments.
     * @param string $component Component of the payable.
     * @param string $paymentarea Payment area of the payable.
     * @param string $itemid Item id of the payable.
     * @param string $chargeid Refunded charge.
     * @param string $refundid Stripe refund id.
     * @param int $amount Refunded amount in cents.
     * @param string $currency ISO currency code.
     * @param int $reversedamount Amount pulled back from the connected account.
     * @param int $applicationfeerefunded Application fee refunded with this refund.
     * @param string|null $reason Reason given by the caller.
     * @param string $status STATUS_PENDING, STATUS_SUCCEEDED or STATUS_FAILED.
     * @param string $idempotencykey Idempotency key of the caller.
     * @param bool $livemode Whether a live key was used.
     * @param string|null $applicationfeeid Application fee of the charge (fee_...).
     * @param int $feeamount Application fee still to refund for this refund; > 0 makes the fee refund pending.
     * @return int Id of the new row.
     * @throws \coding_exception If a value is invalid.
     */
    public function create(
        int $paymentaccountid,
        ?int $paymentid,
        string $component,
        string $paymentarea,
        string $itemid,
        string $chargeid,
        string $refundid,
        int $amount,
        string $currency,
        int $reversedamount,
        int $applicationfeerefunded,
        ?string $reason,
        string $status,
        string $idempotencykey,
        bool $livemode,
        ?string $applicationfeeid = null,
        int $feeamount = 0
    ): int {
        global $DB;

        $currency = strtoupper($currency);
        if ($amount <= 0 || $reversedamount < 0 || $applicationfeerefunded < 0 || $feeamount < 0) {
            throw new \coding_exception("Invalid refund amounts {$amount}/{$reversedamount}/{$applicationfeerefunded}.");
        }
        if (!preg_match('/^[A-Z]{3}$/', $currency)) {
            throw new \coding_exception("Invalid currency '{$currency}'.");
        }
        self::validate_status($status);
        if ($idempotencykey === '') {
            throw new \coding_exception('The idempotency key must not be empty.');
        }

        $now = time();
        return (int)$DB->insert_record(self::TABLE, (object)[
            'paymentaccountid' => $paymentaccountid,
            'paymentid' => $paymentid,
            'component' => $component,
            'paymentarea' => $paymentarea,
            'itemid' => $itemid,
            'chargeid' => $chargeid,
            'refundid' => $refundid,
            'amount' => $amount,
            'currency' => $currency,
            'reversedamount' => $reversedamount,
            'applicationfeerefunded' => $applicationfeerefunded,
            'reason' => $reason === null ? null : \core_text::substr($reason, 0, 255),
            'status' => $status,
            'idempotencykey' => $idempotencykey,
            'livemode' => $livemode ? 1 : 0,
            'applicationfeeid' => $applicationfeeid,
            'feeamount' => $feeamount,
            'feerefundid' => null,
            'feestatus' => $feeamount > 0 ? self::FEE_PENDING : self::FEE_NONE,
            'feeattempts' => 0,
            'feeerror' => null,
            'timecreated' => $now,
            'timemodified' => $now,
        ]);
    }

    /**
     * Returns the refund created with an idempotency key.
     *
     * @param string $idempotencykey
     * @return stdClass|null
     */
    public function find_by_idempotencykey(string $idempotencykey): ?stdClass {
        global $DB;
        return $DB->get_record(self::TABLE, ['idempotencykey' => $idempotencykey]) ?: null;
    }

    /**
     * Returns a refund by its Stripe id.
     *
     * @param string $refundid
     * @return stdClass|null
     */
    public function find_by_refundid(string $refundid): ?stdClass {
        global $DB;
        return $DB->get_record(self::TABLE, ['refundid' => $refundid]) ?: null;
    }

    /**
     * Updates the status of a refund (webhook refund.updated).
     *
     * @param int $id Refund row id.
     * @param string $status New status.
     * @param string|null $failurereason Stripe failure reason.
     * @return bool Whether something changed.
     */
    public function update_status(int $id, string $status, ?string $failurereason): bool {
        global $DB;
        self::validate_status($status);
        $record = $DB->get_record(self::TABLE, ['id' => $id], 'id, status, failurereason', MUST_EXIST);
        if ($record->status === $status && $record->failurereason === $failurereason) {
            return false;
        }
        $DB->update_record(self::TABLE, (object)[
            'id' => $id,
            'status' => $status,
            'failurereason' => $failurereason,
            'timemodified' => time(),
        ]);
        return true;
    }

    /**
     * Sum of the application fee refunded so far for a charge.
     *
     * @param string $chargeid
     * @return int Cents.
     */
    public function applicationfee_refunded_for_charge(string $chargeid): int {
        global $DB;
        return (int)$DB->get_field_sql(
            'SELECT COALESCE(SUM(applicationfeerefunded), 0) FROM {' . self::TABLE . '} WHERE chargeid = :chargeid',
            ['chargeid' => $chargeid]
        );
    }

    /**
     * Application fee refunded or still to be refunded for a charge: the claims of all its refunds.
     *
     * @param string $chargeid
     * @return int Cents.
     */
    public function applicationfee_claimed_for_charge(string $chargeid): int {
        global $DB;
        return (int)$DB->get_field_sql(
            'SELECT COALESCE(SUM(feeamount), 0) FROM {' . self::TABLE . '} WHERE chargeid = :chargeid AND feestatus <> :none',
            ['chargeid' => $chargeid, 'none' => self::FEE_NONE]
        );
    }

    /**
     * Amount pulled back from the connected account by the refunds of a payment; failed refunds do not count.
     *
     * @param int $paymentid Row of local_stripeconnect_payment.
     * @return int Cents.
     */
    public function reversed_for_payment(int $paymentid): int {
        global $DB;
        return (int)$DB->get_field_sql(
            'SELECT COALESCE(SUM(reversedamount), 0) FROM {' . self::TABLE . '} WHERE paymentid = :paymentid AND status <> :failed',
            ['paymentid' => $paymentid, 'failed' => self::STATUS_FAILED]
        );
    }

    /**
     * Refunds whose application fee refund is still to be made.
     *
     * @return stdClass[]
     */
    public function find_pending_fee_refunds(): array {
        global $DB;
        return array_values($DB->get_records(self::TABLE, ['feestatus' => self::FEE_PENDING], 'id'));
    }

    /**
     * Returns a refund row.
     *
     * @param int $id
     * @return stdClass
     */
    public function get(int $id): stdClass {
        global $DB;
        return $DB->get_record(self::TABLE, ['id' => $id], '*', MUST_EXIST);
    }

    /**
     * Records the application fee refund Stripe made.
     *
     * @param int $id Refund row id.
     * @param string $feerefundid Stripe application fee refund (fr_...).
     * @param int $amount Refunded fee in cents.
     */
    public function fee_succeeded(int $id, string $feerefundid, int $amount): void {
        global $DB;
        $DB->update_record(self::TABLE, (object)[
            'id' => $id,
            'feerefundid' => $feerefundid,
            'feestatus' => self::FEE_SUCCEEDED,
            'applicationfeerefunded' => $amount,
            'feeerror' => null,
            'timemodified' => time(),
        ]);
    }

    /**
     * Counts a failed application fee refund; it stays pending for the retry task.
     *
     * @param int $id Refund row id.
     * @param string $error Stripe error.
     */
    public function fee_failed(int $id, string $error): void {
        global $DB;
        $attempts = (int)$DB->get_field(self::TABLE, 'feeattempts', ['id' => $id], MUST_EXIST);
        $DB->update_record(self::TABLE, (object)[
            'id' => $id,
            'feeattempts' => $attempts + 1,
            'feeerror' => \core_text::substr($error, 0, 255),
            'timemodified' => time(),
        ]);
    }

    /**
     * Refuses unknown statuses.
     *
     * @param string $status
     * @throws \coding_exception
     */
    private static function validate_status(string $status): void {
        if (!in_array($status, self::STATUSES, true)) {
            throw new \coding_exception("Unknown refund status '{$status}'.");
        }
    }
}
