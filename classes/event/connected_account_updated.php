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
 * The Stripe Express account of a payment account changed (capabilities, payouts, requirements).
 *
 * @property-read array $other {
 *      - string stripeeventid: Stripe event id (evt_...)
 *      - int paymentaccountid: payment account the Express account belongs to
 *      - string connectedaccount: Express account (acct_...)
 *      - bool transfersactive: whether the account can receive transfers (needed to sell)
 *      - bool payoutsenabled: whether payouts to the bank account are possible
 *      - string[] requirementsdue: Stripe requirements currently due, e.g. external_account
 * }
 *
 * @package    local_stripeconnect
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class connected_account_updated extends webhook_event {
    /**
     * Returns the localised event name.
     *
     * @return string
     */
    public static function get_name() {
        return get_string('event_connectedaccountupdated', 'local_stripeconnect');
    }

    /**
     * Returns a non-localised description for the log.
     *
     * @return string
     */
    public function get_description() {
        $transfers = $this->other['transfersactive'] ? 'active' : 'inactive';
        $payouts = $this->other['payoutsenabled'] ? 'enabled' : 'disabled';
        $due = count((array)$this->other['requirementsdue']);
        return "The Stripe account {$this->other['connectedaccount']} of payment account " .
            "{$this->other['paymentaccountid']} was updated: transfers {$transfers}, payouts {$payouts}, " .
            "{$due} requirements due.";
    }

    /**
     * Keys of this event.
     *
     * @return string[]
     */
    protected static function required_other(): array {
        return ['stripeeventid', 'paymentaccountid', 'connectedaccount', 'transfersactive', 'payoutsenabled',
            'requirementsdue'];
    }
}
