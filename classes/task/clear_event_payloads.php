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

namespace local_stripeconnect\task;

use local_stripeconnect\local\event_store;

/**
 * Clears the payload (customer data) of received webhook events after 30 days; the event rows stay.
 *
 * @package    local_stripeconnect
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class clear_event_payloads extends \core\task\scheduled_task {
    /** @var int Days a payload is kept. */
    public const RETENTION_DAYS = 30;

    /**
     * Returns the task name.
     *
     * @return string
     */
    public function get_name() {
        return get_string('task_cleareventpayloads', 'local_stripeconnect');
    }

    /**
     * Clears the old payloads.
     */
    public function execute() {
        $cleared = \core\di::get(event_store::class)->clear_payloads_before(time() - self::RETENTION_DAYS * DAYSECS);
        mtrace("Cleared {$cleared} Stripe webhook payloads.");
    }
}
