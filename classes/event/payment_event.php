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
 * Base of the webhook events that concern one payment (row of local_stripeconnect_payment = objectid).
 *
 * @property-read array $other {
 *      - string stripeeventid: Stripe event id (evt_...)
 *      - int paymentaccountid: core payment account
 *      - string component: component of the payable
 *      - string paymentarea: payment area of the payable
 *      - string itemid: item id of the payable (cart identifier for local_shopping_cart)
 *      - string connectedaccount: account that received the money (acct_...)
 *      - string chargeid: Stripe charge (ch_...)
 *      - string currency: ISO currency code
 *      plus the values of the concrete event
 * }
 *
 * @package    local_stripeconnect
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
abstract class payment_event extends webhook_event {
    /**
     * Keys of the concrete event, in addition to the payment keys.
     *
     * @return string[]
     */
    abstract protected static function event_other(): array;

    /**
     * Init method.
     */
    protected function init() {
        parent::init();
        $this->data['objecttable'] = 'local_stripeconnect_payment';
    }

    /**
     * Payment keys plus the keys of the concrete event.
     *
     * @return string[]
     */
    protected static function required_other(): array {
        return array_merge(
            ['stripeeventid', 'paymentaccountid', 'component', 'paymentarea', 'itemid', 'connectedaccount', 'chargeid',
                'currency'],
            static::event_other()
        );
    }

    /**
     * Describes the payment for the log.
     *
     * @return string
     */
    protected function describe_payment(): string {
        return "payment {$this->objectid} (charge {$this->other['chargeid']}, item '{$this->other['itemid']}' of " .
            "{$this->other['component']}/{$this->other['paymentarea']}, payment account {$this->other['paymentaccountid']}, " .
            "connected account {$this->other['connectedaccount']})";
    }
}
