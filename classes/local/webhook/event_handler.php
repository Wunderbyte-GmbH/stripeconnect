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

namespace local_stripeconnect\local\webhook;

use Stripe\Event;

/**
 * Handles verified Stripe webhook events of some types.
 *
 * Handlers must be idempotent: Stripe delivers events at least once and not in order.
 *
 * @package    local_stripeconnect
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
interface event_handler {
    /**
     * Handles an event.
     *
     * @param Event $event Verified Stripe event.
     * @return string event_store::STATUS_PROCESSED or event_store::STATUS_IGNORED.
     * @throws \Throwable If processing failed; the event is marked failed and Stripe retries it.
     */
    public function handle(Event $event): string;
}
