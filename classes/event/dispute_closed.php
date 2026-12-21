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
 * A dispute over a Stripe charge was closed.
 *
 * @property-read array $other {
 *      payment keys (see payment_event) plus
 *      - string disputeid: Stripe dispute (du_...)
 *      - int amount: disputed amount in cents
 *      - string status: Stripe dispute status: won, lost or warning_closed
 *      - int fee: dispute fees Stripe kept in cents (net of fees returned on a won dispute)
 * }
 *
 * @package    local_stripeconnect
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class dispute_closed extends payment_event {
    /**
     * Returns the localised event name.
     *
     * @return string
     */
    public static function get_name() {
        return get_string('event_disputeclosed', 'local_stripeconnect');
    }

    /**
     * Returns a non-localised description for the log.
     *
     * @return string
     */
    public function get_description() {
        return "The dispute {$this->other['disputeid']} over {$this->other['amount']} {$this->other['currency']} cents " .
            "was closed with status {$this->other['status']} for " . $this->describe_payment() . '.';
    }

    /**
     * Keys of this event.
     *
     * @return string[]
     */
    protected static function event_other(): array {
        return ['disputeid', 'amount', 'status', 'fee'];
    }
}
