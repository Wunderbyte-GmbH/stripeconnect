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

use local_stripeconnect\local\refund_service;

/**
 * Retries the application fee refunds that failed after a customer refund (#2631).
 *
 * @package    local_stripeconnect
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class retry_fee_refunds extends \core\task\scheduled_task {
    /**
     * Returns the task name.
     *
     * @return string
     */
    public function get_name() {
        return get_string('task_retryfeerefunds', 'local_stripeconnect');
    }

    /**
     * Retries the pending fee refunds.
     */
    public function execute() {
        $left = \core\di::get(refund_service::class)->retry_pending_fees();
        mtrace("Application fee refunds still pending: {$left}.");
    }
}
