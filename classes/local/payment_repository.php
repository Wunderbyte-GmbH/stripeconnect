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
