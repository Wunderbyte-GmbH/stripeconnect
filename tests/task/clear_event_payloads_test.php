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

/**
 * Tests for the task that clears old webhook payloads.
 *
 * @package    local_stripeconnect
 * @category   test
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

declare(strict_types=1);

namespace local_stripeconnect\task;

use local_stripeconnect\local\event_store;
use local_stripeconnect\local\webhook_repository;
use PHPUnit\Framework\Attributes\CoversClass;
use Stripe\Event;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/payment/gateway/stripe/.extlib/stripe-php/init.php');

/**
 * Tests for clear_event_payloads.
 */
#[CoversClass(clear_event_payloads::class)]
final class clear_event_payloads_test extends \advanced_testcase {
    /**
     * Payloads older than 30 days are cleared, newer ones and all event rows stay.
     */
    public function test_execute_clears_payloads_older_than_30_days(): void {
        global $DB;
        $this->resetAfterTest();
        $store = new event_store();
        $old = $store->begin($this->event('evt_old'), webhook_repository::ENDPOINT_PLATFORM, '{"old":true}');
        $recent = $store->begin($this->event('evt_recent'), webhook_repository::ENDPOINT_PLATFORM, '{"recent":true}');
        $DB->set_field('local_stripeconnect_event', 'timecreated', time() - 31 * DAYSECS, ['id' => $old]);
        $DB->set_field('local_stripeconnect_event', 'timecreated', time() - 29 * DAYSECS, ['id' => $recent]);

        $this->expectOutputRegex('/1/');
        (new clear_event_payloads())->execute();

        $this->assertNull($store->get($old)->payload);
        $this->assertSame('evt_old', $store->get($old)->eventid);
        $this->assertSame('{"recent":true}', $store->get($recent)->payload);
    }

    /**
     * The task is registered as daily scheduled task.
     */
    public function test_task_is_scheduled(): void {
        $task = \core\task\manager::get_scheduled_task(clear_event_payloads::class);

        $this->assertInstanceOf(clear_event_payloads::class, $task);
        $this->assertNotEmpty($task->get_name());
    }

    /**
     * Builds a platform event.
     *
     * @param string $id Event id.
     * @return Event
     */
    private function event(string $id): Event {
        return Event::constructFrom([
            'id' => $id,
            'object' => 'event',
            'type' => 'checkout.session.completed',
            'livemode' => false,
            'data' => ['object' => ['id' => 'cs_test_1', 'object' => 'checkout.session']],
        ]);
    }
}
