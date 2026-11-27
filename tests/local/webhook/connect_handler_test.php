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
 * Tests for handling events of connected accounts (Connect endpoint).
 *
 * @package    local_stripeconnect
 * @category   test
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

declare(strict_types=1);

namespace local_stripeconnect\local\webhook;

use local_stripeconnect\event\connected_account_updated;
use local_stripeconnect\event\payout_failed;
use local_stripeconnect\event\payout_paid;
use local_stripeconnect\local\account_settings;
use local_stripeconnect\local\event_store;
use PHPUnit\Framework\Attributes\CoversClass;
use Stripe\Event;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/payment/gateway/stripe/.extlib/stripe-php/init.php');

/**
 * Tests for connect_handler.
 */
#[CoversClass(connect_handler::class)]
final class connect_handler_test extends \advanced_testcase {
    /** @var int Payment account of the provider. */
    private int $paymentaccountid;

    /**
     * Creates a payment account with the provider's Express account.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        /** @var \core_payment_generator $generator */
        $generator = $this->getDataGenerator()->get_plugin_generator('core_payment');
        $this->paymentaccountid = (int)$generator->create_payment_account(['gateways' => 'stripe'])->get('id');
        $settings = account_settings::load($this->paymentaccountid);
        $settings->set_expressaccount('acct_1Provider');
        $settings->set_mode(account_settings::MODE_EXPRESS);
    }

    /**
     * An account update is routed to the payment account and reports transfers, payouts and requirements.
     */
    public function test_account_updated(): void {
        $sink = $this->redirectEvents();

        $status = (new connect_handler())->handle($this->event('evt_a1', 'account.updated', 'acct_1Provider', [
            'id' => 'acct_1Provider',
            'object' => 'account',
            'capabilities' => ['transfers' => 'active'],
            'payouts_enabled' => true,
            'requirements' => ['currently_due' => []],
        ]));

        $this->assertSame(event_store::STATUS_PROCESSED, $status);
        $events = $this->events_of($sink, connected_account_updated::class);
        $this->assertCount(1, $events);
        $this->assertSame([
            'stripeeventid' => 'evt_a1',
            'paymentaccountid' => $this->paymentaccountid,
            'connectedaccount' => 'acct_1Provider',
            'transfersactive' => true,
            'payoutsenabled' => true,
            'requirementsdue' => [],
        ], $events[0]->other);
    }

    /**
     * Missing information (e.g. pending verification) is reported as not active.
     */
    public function test_account_updated_with_open_requirements(): void {
        $sink = $this->redirectEvents();

        (new connect_handler())->handle($this->event('evt_a2', 'account.updated', 'acct_1Provider', [
            'id' => 'acct_1Provider',
            'object' => 'account',
            'capabilities' => ['transfers' => 'pending'],
            'payouts_enabled' => false,
            'requirements' => ['currently_due' => ['external_account', 'individual.verification.document']],
        ]));

        $other = $this->events_of($sink, connected_account_updated::class)[0]->other;
        $this->assertFalse($other['transfersactive']);
        $this->assertFalse($other['payoutsenabled']);
        $this->assertSame(['external_account', 'individual.verification.document'], $other['requirementsdue']);
    }

    /**
     * Fields Stripe leaves out count as not active and no requirements.
     */
    public function test_account_updated_without_details(): void {
        $sink = $this->redirectEvents();

        (new connect_handler())->handle($this->event('evt_a3', 'account.updated', 'acct_1Provider', [
            'id' => 'acct_1Provider',
            'object' => 'account',
        ]));

        $other = $this->events_of($sink, connected_account_updated::class)[0]->other;
        $this->assertFalse($other['transfersactive']);
        $this->assertFalse($other['payoutsenabled']);
        $this->assertSame([], $other['requirementsdue']);
    }

    /**
     * A paid payout is reported with amount, currency and arrival date.
     */
    public function test_payout_paid(): void {
        $sink = $this->redirectEvents();

        $status = (new connect_handler())->handle($this->event('evt_p1', 'payout.paid', 'acct_1Provider', $this->payout()));

        $this->assertSame(event_store::STATUS_PROCESSED, $status);
        $events = $this->events_of($sink, payout_paid::class);
        $this->assertCount(1, $events);
        $this->assertSame([
            'stripeeventid' => 'evt_p1',
            'paymentaccountid' => $this->paymentaccountid,
            'connectedaccount' => 'acct_1Provider',
            'payoutid' => 'po_1',
            'amount' => 25000,
            'currency' => 'EUR',
            'arrivaldate' => 1795000000,
        ], $events[0]->other);
    }

    /**
     * A failed payout is reported with Stripe's failure reason.
     */
    public function test_payout_failed(): void {
        $sink = $this->redirectEvents();
        $payout = $this->payout() + ['failure_code' => 'account_closed', 'failure_message' => 'The bank account has been closed.'];

        $status = (new connect_handler())->handle($this->event('evt_p2', 'payout.failed', 'acct_1Provider', $payout));

        $this->assertSame(event_store::STATUS_PROCESSED, $status);
        $other = $this->events_of($sink, payout_failed::class)[0]->other;
        $this->assertSame('po_1', $other['payoutid']);
        $this->assertSame('account_closed', $other['failurecode']);
        $this->assertSame('The bank account has been closed.', $other['failuremessage']);
    }

    /**
     * Without failure reason the values are null.
     */
    public function test_payout_failed_without_reason(): void {
        $sink = $this->redirectEvents();

        (new connect_handler())->handle($this->event('evt_p3', 'payout.failed', 'acct_1Provider', $this->payout()));

        $other = $this->events_of($sink, payout_failed::class)[0]->other;
        $this->assertNull($other['failurecode']);
        $this->assertNull($other['failuremessage']);
    }

    /**
     * Events of accounts no payment account knows (other platforms, deleted providers) are ignored.
     */
    public function test_unknown_account_is_ignored(): void {
        $sink = $this->redirectEvents();

        $unknown = $this->event('evt_x1', 'payout.paid', 'acct_1Unknown', $this->payout());
        $noaccount = $this->event('evt_x2', 'payout.paid', null, $this->payout());

        $this->assertSame(event_store::STATUS_IGNORED, (new connect_handler())->handle($unknown));
        $this->assertSame(event_store::STATUS_IGNORED, (new connect_handler())->handle($noaccount));
        $this->assertSame([], $sink->get_events());
    }

    /**
     * Other event types are not handled.
     */
    public function test_other_event_type_is_ignored(): void {
        $sink = $this->redirectEvents();

        $status = (new connect_handler())->handle($this->event('evt_x3', 'payout.created', 'acct_1Provider', $this->payout()));

        $this->assertSame(event_store::STATUS_IGNORED, $status);
        $this->assertSame([], $sink->get_events());
    }

    /**
     * Returns the triggered events of a class.
     *
     * @param \phpunit_event_sink $sink
     * @param string $class Event class.
     * @return \core\event\base[]
     */
    private function events_of(\phpunit_event_sink $sink, string $class): array {
        return array_values(array_filter($sink->get_events(), static fn($event) => $event instanceof $class));
    }

    /**
     * Builds a payout of the provider.
     *
     * @return array
     */
    private function payout(): array {
        return [
            'id' => 'po_1',
            'object' => 'payout',
            'amount' => 25000,
            'currency' => 'eur',
            'arrival_date' => 1795000000,
        ];
    }

    /**
     * Builds a Connect event.
     *
     * @param string $id Event id.
     * @param string $type Event type.
     * @param string|null $account Connected account the event belongs to.
     * @param array $object Data object.
     * @return Event
     */
    private function event(string $id, string $type, ?string $account, array $object): Event {
        $values = [
            'id' => $id,
            'object' => 'event',
            'type' => $type,
            'livemode' => false,
            'data' => ['object' => $object],
        ];
        if ($account !== null) {
            $values['account'] = $account;
        }
        return Event::constructFrom($values);
    }
}
