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
 * The status of a refund created by local_stripeconnect changed (e.g. pending → succeeded or failed).
 *
 * objectid is the row of local_stripeconnect_refund.
 *
 * @property-read array $other {
 *      - string stripeeventid: Stripe event id (evt_...)
 *      - int paymentaccountid: payment account whose keys refunded
 *      - string component: component of the payable
 *      - string paymentarea: payment area of the payable
 *      - string itemid: item id of the payable (cart identifier for local_shopping_cart)
 *      - string refundid: Stripe refund (re_...)
 *      - string chargeid: refunded charge
 *      - int amount: refunded amount in cents
 *      - string currency: ISO currency code
 *      - string status: new status: pending, succeeded or failed
 *      - string|null failurereason: Stripe failure reason of a failed refund
 * }
 *
 * @package    local_stripeconnect
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class refund_updated extends webhook_event {
    /**
     * Init method.
     */
    protected function init() {
        parent::init();
        $this->data['objecttable'] = 'local_stripeconnect_refund';
    }

    /**
     * Returns the localised event name.
     *
     * @return string
     */
    public static function get_name() {
        return get_string('event_refundupdated', 'local_stripeconnect');
    }

    /**
     * Returns a non-localised description for the log.
     *
     * @return string
     */
    public function get_description() {
        $reason = $this->other['failurereason'] ?? '-';
        return "The Stripe refund {$this->other['refundid']} of {$this->other['amount']} {$this->other['currency']} cents " .
            "(charge {$this->other['chargeid']}, item '{$this->other['itemid']}' of " .
            "{$this->other['component']}/{$this->other['paymentarea']}) changed to status {$this->other['status']} " .
            "(failure reason: {$reason}).";
    }

    /**
     * Keys of this event.
     *
     * @return string[]
     */
    protected static function required_other(): array {
        return ['stripeeventid', 'paymentaccountid', 'component', 'paymentarea', 'itemid', 'refundid', 'chargeid',
            'amount', 'currency', 'status', 'failurereason'];
    }
}
