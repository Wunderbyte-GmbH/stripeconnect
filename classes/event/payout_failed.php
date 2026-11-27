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
 * A payout from an Express account to the provider's bank account failed; the money is back in the Stripe balance.
 *
 * @property-read array $other {
 *      payout keys (see payout_paid) plus, if Stripe sends them,
 *      - string|null failurecode: Stripe failure code, e.g. account_closed
 *      - string|null failuremessage: Stripe failure message
 * }
 *
 * @package    local_stripeconnect
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class payout_failed extends webhook_event {
    /**
     * Returns the localised event name.
     *
     * @return string
     */
    public static function get_name() {
        return get_string('event_payoutfailed', 'local_stripeconnect');
    }

    /**
     * Returns a non-localised description for the log.
     *
     * @return string
     */
    public function get_description() {
        $code = $this->other['failurecode'] ?? '-';
        return "The payout {$this->other['payoutid']} of {$this->other['amount']} {$this->other['currency']} cents " .
            "from the Stripe account {$this->other['connectedaccount']} (payment account " .
            "{$this->other['paymentaccountid']}) failed with code {$code}.";
    }

    /**
     * Keys of this event; failurecode and failuremessage are optional.
     *
     * @return string[]
     */
    protected static function required_other(): array {
        return payout_paid::PAYOUT_KEYS;
    }
}
