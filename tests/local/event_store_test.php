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
 * Tests for the store of received Stripe webhook events.
 *
 * @package    local_stripeconnect
 * @category   test
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

declare(strict_types=1);

namespace local_stripeconnect\local;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Stripe\Event;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/payment/gateway/stripe/.extlib/stripe-php/init.php');

/**
 * Tests for event_store.
 */
#[CoversClass(event_store::class)]
final class event_store_test extends \advanced_testcase {
    /** @var string Table name. */
    private const TABLE = 'local_stripeconnect_event';

    /**
     * Resets the database after each test.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
    }

    /**
     * A new event is stored with its key data and the raw payload, ready for processing.
     */
    public function test_begin_stores_new_event(): void {
        $account = ['id' => 'acct_1Provider', 'object' => 'account'];
        $event = $this->event('evt_1', 'account.updated', 'acct_1Provider', $account, true);

        $id = (new event_store())->begin($event, webhook_repository::ENDPOINT_CONNECT, '{"id":"evt_1"}');

        $this->assertNotNull($id);
        $record = (new event_store())->get($id);
        $this->assertSame('evt_1', $record->eventid);
        $this->assertSame('account.updated', $record->type);
        $this->assertSame(webhook_repository::ENDPOINT_CONNECT, $record->endpoint);
        $this->assertSame('acct_1Provider', $record->account);
        $this->assertSame('acct_1Provider', $record->objectid);
        $this->assertSame(1, (int)$record->livemode);
        $this->assertSame(event_store::STATUS_RECEIVED, $record->status);
        $this->assertSame('{"id":"evt_1"}', $record->payload);
        $this->assertGreaterThan(0, (int)$record->timecreated);
        $this->assertNull($record->timeprocessed);
    }

    /**
     * Platform events have no connected account; events without data object id are stored without one.
     */
    public function test_begin_without_account_and_object_id(): void {
        $event = $this->event('evt_2', 'checkout.session.completed', null, ['object' => 'checkout.session']);

        $id = (new event_store())->begin($event, webhook_repository::ENDPOINT_PLATFORM, '{}');

        $record = (new event_store())->get($id);
        $this->assertNull($record->account);
        $this->assertNull($record->objectid);
        $this->assertSame(0, (int)$record->livemode);
    }

    /**
     * Stripe delivers events at least once: a finished event is not processed again.
     *
     * @param string $status Final status of the first delivery.
     */
    #[DataProvider('finished_statuses')]
    public function test_begin_skips_finished_event(string $status): void {
        global $DB;
        $store = new event_store();
        $id = $store->begin($this->checkout_event('evt_3'), webhook_repository::ENDPOINT_PLATFORM, '{}');
        $store->finish($id, $status);

        $this->assertNull($store->begin($this->checkout_event('evt_3'), webhook_repository::ENDPOINT_PLATFORM, '{}'));
        $this->assertSame(1, $DB->count_records(self::TABLE));
        $this->assertSame($status, $store->get($id)->status);
    }

    /**
     * Final statuses that end processing.
     *
     * @return array
     */
    public static function finished_statuses(): array {
        return [
            'processed' => [event_store::STATUS_PROCESSED],
            'ignored' => [event_store::STATUS_IGNORED],
        ];
    }

    /**
     * A failed event is processed again when Stripe retries it.
     */
    public function test_begin_retries_failed_event(): void {
        global $DB;
        $store = new event_store();
        $id = $store->begin($this->checkout_event('evt_4'), webhook_repository::ENDPOINT_PLATFORM, '{"try":1}');
        $store->finish($id, event_store::STATUS_FAILED);

        $retry = $store->begin($this->checkout_event('evt_4'), webhook_repository::ENDPOINT_PLATFORM, '{"try":2}');

        $this->assertSame($id, $retry);
        $this->assertSame(1, $DB->count_records(self::TABLE));
        $record = $store->get($id);
        $this->assertSame(event_store::STATUS_RECEIVED, $record->status);
        $this->assertNull($record->timeprocessed);
        $this->assertSame('{"try":2}', $record->payload);
    }

    /**
     * An event whose processing was interrupted (still received) is processed again.
     */
    public function test_begin_retries_interrupted_event(): void {
        $store = new event_store();
        $id = $store->begin($this->checkout_event('evt_5'), webhook_repository::ENDPOINT_PLATFORM, '{}');

        $this->assertSame($id, $store->begin($this->checkout_event('evt_5'), webhook_repository::ENDPOINT_PLATFORM, '{}'));
    }

    /**
     * Finishing sets the status and the processing time.
     */
    public function test_finish_sets_status_and_time(): void {
        $store = new event_store();
        $id = $store->begin($this->checkout_event('evt_6'), webhook_repository::ENDPOINT_PLATFORM, '{}');

        $store->finish($id, event_store::STATUS_PROCESSED);

        $record = $store->get($id);
        $this->assertSame(event_store::STATUS_PROCESSED, $record->status);
        $this->assertGreaterThan(0, (int)$record->timeprocessed);
    }

    /**
     * Only final statuses can be set when finishing.
     */
    public function test_finish_rejects_unknown_status(): void {
        $store = new event_store();
        $id = $store->begin($this->checkout_event('evt_7'), webhook_repository::ENDPOINT_PLATFORM, '{}');

        $this->expectException(\coding_exception::class);
        $store->finish($id, event_store::STATUS_RECEIVED);
    }

    /**
     * Unknown endpoint types are refused.
     */
    public function test_begin_rejects_unknown_endpoint(): void {
        $this->expectException(\coding_exception::class);
        (new event_store())->begin($this->checkout_event('evt_8'), 'payments', '{}');
    }

    /**
     * Payloads older than the limit are cleared, the event rows stay for idempotency.
     */
    public function test_clear_payloads_before(): void {
        global $DB;
        $store = new event_store();
        $old = $store->begin($this->checkout_event('evt_old'), webhook_repository::ENDPOINT_PLATFORM, '{"old":true}');
        $new = $store->begin($this->checkout_event('evt_new'), webhook_repository::ENDPOINT_PLATFORM, '{"new":true}');
        $DB->set_field(self::TABLE, 'timecreated', time() - 31 * DAYSECS, ['id' => $old]);

        $cleared = $store->clear_payloads_before(time() - 30 * DAYSECS);

        $this->assertSame(1, $cleared);
        $this->assertNull($store->get($old)->payload);
        $this->assertSame('evt_old', $store->get($old)->eventid);
        $this->assertSame('{"new":true}', $store->get($new)->payload);
        // Already cleared rows are not counted again.
        $this->assertSame(0, $store->clear_payloads_before(time() - 30 * DAYSECS));
    }

    /**
     * Builds a checkout.session.completed event of the platform account.
     *
     * @param string $id Event id.
     * @return Event
     */
    private function checkout_event(string $id): Event {
        return $this->event($id, 'checkout.session.completed', null, ['id' => 'cs_test_1', 'object' => 'checkout.session']);
    }

    /**
     * Builds a Stripe event.
     *
     * @param string $id Event id.
     * @param string $type Event type.
     * @param string|null $account Connected account for Connect events.
     * @param array $object Data object.
     * @param bool $livemode Live or test mode.
     * @return Event
     */
    private function event(string $id, string $type, ?string $account, array $object, bool $livemode = false): Event {
        $values = [
            'id' => $id,
            'object' => 'event',
            'type' => $type,
            'livemode' => $livemode,
            'created' => time(),
            'data' => ['object' => $object],
        ];
        if ($account !== null) {
            $values['account'] = $account;
        }
        return Event::constructFrom($values);
    }
}
