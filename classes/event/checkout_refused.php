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
 * A Stripe Connect checkout was refused before any money moved.
 *
 * @property-read array $other {
 *      - string reason: refusal reason (checkout_params::REASON_*)
 *      - int paymentaccountid: core payment account
 *      - string component: component of the payable
 *      - string paymentarea: payment area of the payable
 *      - string itemid: item id of the payable
 *      - string|null connectedaccount: Express account, if known
 * }
 *
 * @package    local_stripeconnect
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class checkout_refused extends \core\event\base {
    /**
     * Init method.
     */
    protected function init() {
        $this->data['crud'] = 'r';
        $this->data['edulevel'] = self::LEVEL_OTHER;
    }

    /**
     * Returns the localised event name.
     *
     * @return string
     */
    public static function get_name() {
        return get_string('event_checkoutrefused', 'local_stripeconnect');
    }

    /**
     * Returns a non-localised description for the log.
     *
     * @return string
     */
    public function get_description() {
        $account = $this->other['connectedaccount'] ?? '-';
        return "The Stripe Connect checkout of item '{$this->other['itemid']}' " .
            "({$this->other['component']}/{$this->other['paymentarea']}) on payment account " .
            "{$this->other['paymentaccountid']} was refused for the user with id '{$this->userid}'. " .
            "Reason: {$this->other['reason']}. Connected account: {$account}.";
    }

    /**
     * Validates the custom data.
     *
     * @throws \coding_exception
     */
    protected function validate_data() {
        parent::validate_data();
        foreach (['reason', 'paymentaccountid', 'component', 'paymentarea', 'itemid'] as $key) {
            if (!isset($this->other[$key])) {
                throw new \coding_exception("The '{$key}' value must be set in other.");
            }
        }
    }

    /**
     * No mapping needed: the event references no Moodle objects that are restored.
     *
     * @return bool
     */
    public static function get_other_mapping() {
        return false;
    }
}
