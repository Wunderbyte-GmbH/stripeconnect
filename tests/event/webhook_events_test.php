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
 * Tests for the Moodle events fired from Stripe webhooks.
 *
 * @package    local_stripeconnect
 * @category   test
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

declare(strict_types=1);

namespace local_stripeconnect\event;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Tests for the webhook events.
 */
#[CoversClass(webhook_event::class)]
#[CoversClass(payment_event::class)]
#[CoversClass(charge_refunded::class)]
#[CoversClass(dispute_created::class)]
#[CoversClass(dispute_closed::class)]
#[CoversClass(connected_account_updated::class)]
#[CoversClass(payout_paid::class)]
#[CoversClass(payout_failed::class)]
#[CoversClass(refund_updated::class)]
final class webhook_events_test extends \advanced_testcase {
    /** @var int Row id used as objectid of events that refer to a row. */
    private const OBJECTID = 42;

    /**
     * Each event is triggered with its data and describes itself for the log.
     *
     * @param string $class Event class.
     * @param string|null $objecttable Table of the row the event refers to.
     * @param array $other Event data.
     * @param string[] $description Parts the log description must contain.
     */
    #[DataProvider('events_provider')]
    public function test_event_is_triggered_with_data(string $class, ?string $objecttable, array $other, array $description): void {
        $this->resetAfterTest();
        $sink = $this->redirectEvents();

        $event = $class::create($this->eventdata($objecttable, $other));
        $event->trigger();

        $events = $sink->get_events();
        $this->assertCount(1, $events);
        $this->assertInstanceOf($class, $events[0]);
        $this->assertSame($other, $events[0]->other);
        $this->assertSame(\context_system::instance()->id, (int)$events[0]->contextid);
        if ($objecttable !== null) {
            $this->assertSame($objecttable, $events[0]->objecttable);
            $this->assertSame(self::OBJECTID, (int)$events[0]->objectid);
        }
        $this->assertNotEmpty($class::get_name());
        foreach ($description as $part) {
            $this->assertStringContainsString($part, $events[0]->get_description());
        }
    }

    /**
     * Observers rely on the documented data: every required value must be present.
     *
     * @param string $class Event class.
     * @param string|null $objecttable Table of the row the event refers to.
     * @param array $other Event data.
     * @param array $description Unused.
     */
    #[DataProvider('events_provider')]
    public function test_event_requires_all_values(string $class, ?string $objecttable, array $other, array $description): void {
        foreach (array_keys($other) as $key) {
            $incomplete = $other;
            unset($incomplete[$key]);
            if ($class === payout_failed::class && in_array($key, ['failurecode', 'failuremessage'], true)) {
                // Optional: Stripe does not always send a failure reason.
                $this->assertInstanceOf($class, $class::create($this->eventdata($objecttable, $incomplete)));
                continue;
            }
            try {
                $class::create($this->eventdata($objecttable, $incomplete));
                $this->fail("{$class} must require '{$key}'.");
            } catch (\coding_exception $e) {
                $this->assertStringContainsString($key, $e->getMessage());
            }
        }
    }

    /**
     * Events that refer to a row must name it.
     *
     * @param string $class Event class.
     */
    #[DataProvider('row_events_provider')]
    public function test_row_event_requires_objectid(string $class): void {
        $other = self::events_provider()[$class][2];

        $this->expectException(\coding_exception::class);
        $class::create(['context' => \context_system::instance(), 'other' => $other]);
    }

    /**
     * A value that is set to null still counts as present (e.g. no requirements due).
     */
    public function test_null_values_count_as_present(): void {
        $other = self::events_provider()[payout_failed::class][2];
        $other['failurecode'] = null;
        $other['failuremessage'] = null;

        $event = payout_failed::create($this->eventdata(null, $other));

        $this->assertNull($event->other['failurecode']);
    }

    /**
     * Events that refer to a row.
     *
     * @return array
     */
    public static function row_events_provider(): array {
        return [
            charge_refunded::class => [charge_refunded::class],
            dispute_created::class => [dispute_created::class],
            dispute_closed::class => [dispute_closed::class],
            refund_updated::class => [refund_updated::class],
        ];
    }

    /**
     * All webhook events with valid data.
     *
     * @return array
     */
    public static function events_provider(): array {
        $payment = [
            'stripeeventid' => 'evt_1',
            'paymentaccountid' => 7,
            'component' => 'local_shopping_cart',
            'paymentarea' => 'main',
            'itemid' => '1234',
            'connectedaccount' => 'acct_1Provider',
            'chargeid' => 'ch_1',
            'currency' => 'EUR',
        ];
        $payout = [
            'stripeeventid' => 'evt_5',
            'paymentaccountid' => 7,
            'connectedaccount' => 'acct_1Provider',
            'payoutid' => 'po_1',
            'amount' => 25000,
            'currency' => 'EUR',
            'arrivaldate' => 1795000000,
        ];
        return [
            charge_refunded::class => [
                charge_refunded::class,
                'local_stripeconnect_payment',
                $payment + ['amount' => 10000, 'amountrefunded' => 4000, 'fullyrefunded' => false],
                ['ch_1', '4000', 'acct_1Provider'],
            ],
            dispute_created::class => [
                dispute_created::class,
                'local_stripeconnect_payment',
                $payment + ['disputeid' => 'du_1', 'amount' => 10000, 'reason' => 'fraudulent', 'status' => 'needs_response',
                    'duedate' => 1800000000],
                ['du_1', 'ch_1', 'fraudulent'],
            ],
            dispute_closed::class => [
                dispute_closed::class,
                'local_stripeconnect_payment',
                $payment + ['disputeid' => 'du_1', 'amount' => 10000, 'status' => 'lost', 'fee' => 2000],
                ['du_1', 'lost'],
            ],
            connected_account_updated::class => [
                connected_account_updated::class,
                null,
                [
                    'stripeeventid' => 'evt_4',
                    'paymentaccountid' => 7,
                    'connectedaccount' => 'acct_1Provider',
                    'transfersactive' => true,
                    'payoutsenabled' => false,
                    'requirementsdue' => ['external_account'],
                ],
                ['acct_1Provider', '7'],
            ],
            payout_paid::class => [
                payout_paid::class,
                null,
                $payout,
                ['po_1', 'acct_1Provider', '25000'],
            ],
            payout_failed::class => [
                payout_failed::class,
                null,
                $payout + ['failurecode' => 'account_closed', 'failuremessage' => 'The bank account has been closed.'],
                ['po_1', 'account_closed'],
            ],
            refund_updated::class => [
                refund_updated::class,
                'local_stripeconnect_refund',
                [
                    'stripeeventid' => 'evt_6',
                    'paymentaccountid' => 7,
                    'component' => 'local_shopping_cart',
                    'paymentarea' => 'main',
                    'itemid' => '1234',
                    'refundid' => 're_1',
                    'chargeid' => 'ch_1',
                    'amount' => 4000,
                    'currency' => 'EUR',
                    'status' => 'failed',
                    'failurereason' => 'insufficient_funds',
                ],
                ['re_1', 'failed', 'insufficient_funds'],
            ],
        ];
    }

    /**
     * Builds the data for create().
     *
     * @param string|null $objecttable Table of the row the event refers to.
     * @param array $other Event data.
     * @return array
     */
    private function eventdata(?string $objecttable, array $other): array {
        $data = ['context' => \context_system::instance(), 'other' => $other];
        if ($objecttable !== null) {
            $data['objectid'] = self::OBJECTID;
        }
        return $data;
    }
}
