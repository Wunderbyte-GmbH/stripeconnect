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
 * Base of the Moodle events fired from Stripe webhooks.
 *
 * Every event carries the Stripe event id (other['stripeeventid']), observers can use it as idempotency key.
 *
 * @package    local_stripeconnect
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
abstract class webhook_event extends \core\event\base {
    /**
     * Keys that must be present in other (null is allowed as value).
     *
     * @return string[]
     */
    abstract protected static function required_other(): array;

    /**
     * Init method.
     */
    protected function init() {
        $this->data['crud'] = 'u';
        $this->data['edulevel'] = self::LEVEL_OTHER;
    }

    /**
     * Validates the custom data.
     *
     * @throws \coding_exception
     */
    protected function validate_data() {
        parent::validate_data();
        if (!empty($this->data['objecttable']) && empty($this->objectid)) {
            throw new \coding_exception("The 'objectid' value must be set.");
        }
        foreach (static::required_other() as $key) {
            if (!is_array($this->other) || !array_key_exists($key, $this->other)) {
                throw new \coding_exception("The '{$key}' value must be set in other.");
            }
        }
    }

    /**
     * The object is not restored with a course.
     *
     * @return int
     */
    public static function get_objectid_mapping() {
        return self::NOT_MAPPED;
    }

    /**
     * No mapping needed: other references no Moodle objects that are restored.
     *
     * @return bool
     */
    public static function get_other_mapping() {
        return false;
    }
}
