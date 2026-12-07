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
 * Reads and writes the Stripe Connect payment rows (one row per checkout attempt).
 *
 * @package    local_stripeconnect
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class payment_repository {
    /** @var string Checkout Session created, not paid yet. */
    public const STATUS_OPEN = 'open';
    /** @var string Payment succeeded. */
    public const STATUS_SUCCEEDED = 'succeeded';
    /** @var string Payment failed. */
    public const STATUS_FAILED = 'failed';
    /** @var string Checkout Session expired without payment. */
    public const STATUS_EXPIRED = 'expired';
    /** @var string Fully refunded. */
    public const STATUS_REFUNDED = 'refunded';
    /** @var string Partially refunded. */
    public const STATUS_PARTIALLY_REFUNDED = 'partially_refunded';
    /** @var string Disputed by the customer. */
    public const STATUS_DISPUTED = 'disputed';

    /** @var string Table name. */
    private const TABLE = 'local_stripeconnect_payment';

    /** @var string[] Fields that hold Stripe ids of the checkout. */
    private const STRIPE_ID_FIELDS = ['checkoutsessionid', 'paymentintentid', 'chargeid', 'transferid', 'applicationfeeid'];

    /** @var array<string, string[]> Allowed status changes, by current status. */
    private const TRANSITIONS = [
        self::STATUS_OPEN => [self::STATUS_SUCCEEDED, self::STATUS_FAILED, self::STATUS_EXPIRED],
        self::STATUS_SUCCEEDED => [self::STATUS_PARTIALLY_REFUNDED, self::STATUS_REFUNDED, self::STATUS_DISPUTED],
        self::STATUS_PARTIALLY_REFUNDED => [self::STATUS_REFUNDED, self::STATUS_DISPUTED],
        self::STATUS_DISPUTED => [self::STATUS_SUCCEEDED, self::STATUS_PARTIALLY_REFUNDED, self::STATUS_REFUNDED],
        self::STATUS_FAILED => [],
        self::STATUS_EXPIRED => [],
        self::STATUS_REFUNDED => [],
    ];

    /**
     * Returns the payment row of a PaymentIntent (used by charge, refund and dispute events).
     *
     * @param string $paymentintentid Stripe PaymentIntent id (pi_...).
     * @return stdClass|null
     */
    public function find_by_paymentintent(string $paymentintentid): ?stdClass {
        global $DB;
        return $DB->get_record(self::TABLE, ['paymentintentid' => $paymentintentid]) ?: null;
    }

    /**
     * Returns the latest paid checkout of a payable (succeeded, partially refunded, refunded or disputed).
     *
     * @param string $component Component of the payable.
     * @param string $paymentarea Payment area of the payable.
     * @param string $itemid Item id of the payable.
     * @return stdClass|null
     */
    public function find_paid(string $component, string $paymentarea, string $itemid): ?stdClass {
        global $DB;
        [$insql, $params] = $DB->get_in_or_equal([
            self::STATUS_SUCCEEDED,
            self::STATUS_PARTIALLY_REFUNDED,
            self::STATUS_REFUNDED,
            self::STATUS_DISPUTED,
        ], SQL_PARAMS_NAMED);
        $params += ['component' => $component, 'paymentarea' => $paymentarea, 'itemid' => $itemid];
        $records = $DB->get_records_select(
            self::TABLE,
            "component = :component AND paymentarea = :paymentarea AND itemid = :itemid AND status {$insql}",
            $params,
            'id DESC',
            '*',
            0,
            1
        );
        return $records ? reset($records) : null;
    }

    /**
     * Returns the latest checkout of a payable that was not given up (open or paid).
     *
     * For the delivery of a cart, when the webhook may not have marked the payment as succeeded yet.
     *
     * @param string $component Component of the payable.
     * @param string $paymentarea Payment area of the payable.
     * @param string $itemid Item id of the payable.
     * @return stdClass|null
     */
    public function find_latest_checkout(string $component, string $paymentarea, string $itemid): ?stdClass {
        global $DB;
        [$notinsql, $params] = $DB->get_in_or_equal(
            [self::STATUS_FAILED, self::STATUS_EXPIRED],
            SQL_PARAMS_NAMED,
            'status',
            false
        );
        $params += ['component' => $component, 'paymentarea' => $paymentarea, 'itemid' => $itemid];
        $records = $DB->get_records_select(
            self::TABLE,
            "component = :component AND paymentarea = :paymentarea AND itemid = :itemid AND status {$notinsql}",
            $params,
            'id DESC',
            '*',
            0,
            1
        );
        return $records ? reset($records) : null;
    }

    /**
     * Stores Stripe ids of the checkout. Empty values keep the stored id, equal values are accepted.
     *
     * @param int $id Payment row id.
     * @param array<string, string|null> $ids Values for checkoutsessionid, paymentintentid, chargeid, transferid,
     *     applicationfeeid.
     * @throws \coding_exception For other fields, or an id that conflicts with a stored one; nothing is written then.
     */
    public function record_stripe_ids(int $id, array $ids): void {
        global $DB;
        $unknown = array_diff(array_keys($ids), self::STRIPE_ID_FIELDS);
        if ($unknown) {
            throw new \coding_exception('Not a Stripe id field: ' . implode(', ', $unknown));
        }

        $record = $DB->get_record(self::TABLE, ['id' => $id], '*', MUST_EXIST);
        $update = ['id' => $id];
        foreach ($ids as $field => $value) {
            if ($value === null || $value === '') {
                continue;
            }
            if (!empty($record->$field) && $record->$field !== $value) {
                throw new \coding_exception("Payment {$id} already has {$field} '{$record->$field}', refusing '{$value}'.");
            }
            $update[$field] = $value;
        }
        if (
            isset($update['checkoutsessionid'])
            && $DB->record_exists_select(
                self::TABLE,
                'checkoutsessionid = :session AND id <> :id',
                ['session' => $update['checkoutsessionid'], 'id' => $id]
            )
        ) {
            throw new \coding_exception("Checkout Session '{$update['checkoutsessionid']}' belongs to another payment.");
        }

        if (count($update) > 1) {
            $update['timemodified'] = time();
            $DB->update_record(self::TABLE, (object)$update);
        }
    }

    /**
     * Changes the status along the payment's life cycle.
     *
     * @param int $id Payment row id.
     * @param string $status New status (STATUS_...).
     * @return bool True if the row has this status now, false if the change does not fit the life cycle.
     * @throws \coding_exception For an unknown status.
     */
    public function change_status(int $id, string $status): bool {
        global $DB;
        if (!array_key_exists($status, self::TRANSITIONS)) {
            throw new \coding_exception("Unknown payment status '{$status}'.");
        }

        $current = $DB->get_field(self::TABLE, 'status', ['id' => $id], MUST_EXIST);
        if ($current === $status) {
            return true;
        }
        if (!in_array($status, self::TRANSITIONS[$current] ?? [], true)) {
            return false;
        }
        $DB->update_record(self::TABLE, (object)['id' => $id, 'status' => $status, 'timemodified' => time()]);
        return true;
    }

    /**
     * Creates the row for a new checkout attempt, before the Checkout Session exists.
     *
     * @param int $paymentaccountid Core payment account.
     * @param string $component Component of the payable.
     * @param string $paymentarea Payment area of the payable.
     * @param string $itemid Item id of the payable (cart identifier for local_shopping_cart).
     * @param string $mode Connect mode at time of payment.
     * @param string $connectedaccount Connected account receiving the money (acct_...).
     * @param int $amount Charged amount in cents.
     * @param string $currency ISO currency code.
     * @param int $applicationfeeamount Requested application fee in cents.
     * @param bool $livemode Whether a live key is used.
     * @return int Id of the new row.
     * @throws \coding_exception If a value is invalid.
     */
    public function create_open(
        int $paymentaccountid,
        string $component,
        string $paymentarea,
        string $itemid,
        string $mode,
        string $connectedaccount,
        int $amount,
        string $currency,
        int $applicationfeeamount,
        bool $livemode
    ): int {
        global $DB;

        $currency = strtoupper($currency);
        if ($amount < 0) {
            throw new \coding_exception("Invalid amount {$amount}.");
        }
        if ($applicationfeeamount < 0 || $applicationfeeamount > $amount) {
            throw new \coding_exception("Invalid application fee {$applicationfeeamount} for amount {$amount}.");
        }
        if (!preg_match('/^[A-Z]{3}$/', $currency)) {
            throw new \coding_exception("Invalid currency '{$currency}'.");
        }
        if (!preg_match('/^acct_[A-Za-z0-9]+$/', $connectedaccount)) {
            throw new \coding_exception("Invalid connected account '{$connectedaccount}'.");
        }

        $now = time();
        return (int)$DB->insert_record(self::TABLE, (object)[
            'paymentaccountid' => $paymentaccountid,
            'component' => $component,
            'paymentarea' => $paymentarea,
            'itemid' => $itemid,
            'mode' => $mode,
            'connectedaccount' => $connectedaccount,
            'amount' => $amount,
            'currency' => $currency,
            'applicationfeeamount' => $applicationfeeamount,
            'livemode' => $livemode ? 1 : 0,
            'status' => self::STATUS_OPEN,
            'timecreated' => $now,
            'timemodified' => $now,
        ]);
    }

    /**
     * Returns a payment row.
     *
     * @param int $id Payment row id.
     * @return stdClass|null
     */
    public function get(int $id): ?stdClass {
        global $DB;
        return $DB->get_record(self::TABLE, ['id' => $id]) ?: null;
    }
}
