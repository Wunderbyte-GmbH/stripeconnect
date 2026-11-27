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
 * A Stripe charge was (partially) refunded.
 *
 * @property-read array $other {
 *      payment keys (see payment_event) plus
 *      - int amount: charged amount in cents
 *      - int amountrefunded: total refunded amount in cents (all refunds so far)
 *      - bool fullyrefunded: whether the charge is refunded completely
 * }
 *
 * @package    local_stripeconnect
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class charge_refunded extends payment_event {
    /**
     * Returns the localised event name.
     *
     * @return string
     */
    public static function get_name() {
        return get_string('event_chargerefunded', 'local_stripeconnect');
    }

    /**
     * Returns a non-localised description for the log.
     *
     * @return string
     */
    public function get_description() {
        $state = $this->other['fullyrefunded'] ? 'fully' : 'partially';
        return "Stripe refunded {$this->other['amountrefunded']} of {$this->other['amount']} " .
            "{$this->other['currency']} cents ({$state}) for " . $this->describe_payment() . '.';
    }

    /**
     * Keys of this event.
     *
     * @return string[]
     */
    protected static function event_other(): array {
        return ['amount', 'amountrefunded', 'fullyrefunded'];
    }
}
