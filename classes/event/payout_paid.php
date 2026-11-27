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

namespace local_stripeconnect\event;

/**
 * A payout from an Express account to the provider's bank account was paid.
 *
 * @property-read array $other {
 *      - string stripeeventid: Stripe event id (evt_...)
 *      - int paymentaccountid: payment account the Express account belongs to
 *      - string connectedaccount: Express account (acct_...)
 *      - string payoutid: Stripe payout (po_...)
 *      - int amount: paid out amount in cents
 *      - string currency: ISO currency code
 *      - int arrivaldate: expected arrival at the bank (Unix timestamp)
 * }
 *
 * @package    local_stripeconnect
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class payout_paid extends webhook_event {
    /** @var string[] Keys of every payout event. */
    public const PAYOUT_KEYS = ['stripeeventid', 'paymentaccountid', 'connectedaccount', 'payoutid', 'amount', 'currency',
        'arrivaldate'];

    /**
     * Returns the localised event name.
     *
     * @return string
     */
    public static function get_name() {
        return get_string('event_payoutpaid', 'local_stripeconnect');
    }

    /**
     * Returns a non-localised description for the log.
     *
     * @return string
     */
    public function get_description() {
        return "The payout {$this->other['payoutid']} of {$this->other['amount']} {$this->other['currency']} cents " .
            "from the Stripe account {$this->other['connectedaccount']} (payment account " .
            "{$this->other['paymentaccountid']}) was paid.";
    }

    /**
     * Keys of this event.
     *
     * @return string[]
     */
    protected static function required_other(): array {
        return self::PAYOUT_KEYS;
    }
}
