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
 * Tests for handling charge refund and dispute webhook events.
 *
 * @package    local_stripeconnect
 * @category   test
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

declare(strict_types=1);

namespace local_stripeconnect\local\webhook;

use local_stripeconnect\event\charge_refunded;
use local_stripeconnect\event\dispute_closed;
use local_stripeconnect\event\dispute_created;
use local_stripeconnect\event\refund_updated;
use local_stripeconnect\local\account_settings;
use local_stripeconnect\local\client_provider;
use local_stripeconnect\local\event_store;
use local_stripeconnect\local\payment_repository;
use local_stripeconnect\local\refund_repository;
use local_stripeconnect\tests\fake_stripe_http_client;
use paygw_stripe\stripe_helper;
use PHPUnit\Framework\Attributes\CoversClass;
use Stripe\Event;
use Stripe\StripeClient;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/local/stripeconnect/tests/fixtures/fake_stripe_http_client.php');

/**
 * Tests for charge_handler.
 */
#[CoversClass(charge_handler::class)]
final class charge_handler_test extends \advanced_testcase {
    /** @var string Stripe path of the charge. */
    private const CHARGE = '/v1/charges/ch_1';

    /** @var fake_stripe_http_client Fake Stripe transport. */
    private fake_stripe_http_client $http;

    /** @var payment_repository Payment rows. */
    private payment_repository $payments;

    /** @var int Succeeded payment row. */
    private int $paymentid;

    /**
     * Installs the fake Stripe transport and creates a succeeded payment row.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->http = new fake_stripe_http_client();
        $this->http->install();
        $this->payments = new payment_repository();
        $this->paymentid = $this->payments->create_open(
            7,
            'local_shopping_cart',
            'main',
            '1234',
            account_settings::MODE_EXPRESS,
            'acct_1Provider',
            10000,
            'EUR',
            749,
            false
        );
        $this->payments->record_stripe_ids($this->paymentid, [
            'checkoutsessionid' => 'cs_test_1',
            'paymentintentid' => 'pi_1',
            'chargeid' => 'ch_1',
        ]);
        $this->payments->change_status($this->paymentid, payment_repository::STATUS_SUCCEEDED);
    }

    /**
     * Restores the Stripe transport.
     */
    protected function tearDown(): void {
        $this->http->uninstall();
        parent::tearDown();
    }

    /**
     * A partial refund sets partially_refunded and fires charge_refunded with the payment data.
     */
    public function test_partial_refund(): void {
        $sink = $this->redirectEvents();

        $status = $this->handler()->handle($this->event('evt_r1', 'charge.refunded', $this->charge(4000)));

        $this->assertSame(event_store::STATUS_PROCESSED, $status);
        $this->assertSame(payment_repository::STATUS_PARTIALLY_REFUNDED, $this->payments->get($this->paymentid)->status);
        $events = $this->events_of($sink, charge_refunded::class);
        $this->assertCount(1, $events);
        $this->assertSame($this->paymentid, (int)$events[0]->objectid);
        $this->assertSame([
            'stripeeventid' => 'evt_r1',
            'paymentaccountid' => 7,
            'component' => 'local_shopping_cart',
            'paymentarea' => 'main',
            'itemid' => '1234',
            'connectedaccount' => 'acct_1Provider',
            'chargeid' => 'ch_1',
            'currency' => 'EUR',
            'amount' => 10000,
            'amountrefunded' => 4000,
            'fullyrefunded' => false,
        ], $events[0]->other);
    }

    /**
     * A full refund sets refunded.
     */
    public function test_full_refund(): void {
        $sink = $this->redirectEvents();

        $this->handler()->handle($this->event('evt_r2', 'charge.refunded', $this->charge(10000)));

        $this->assertSame(payment_repository::STATUS_REFUNDED, $this->payments->get($this->paymentid)->status);
        $events = $this->events_of($sink, charge_refunded::class);
        $this->assertTrue($events[0]->other['fullyrefunded']);
        $this->assertSame(10000, $events[0]->other['amountrefunded']);
    }

    /**
     * A redelivered refund is processed again; observers recognise it by the Stripe event id.
     */
    public function test_redelivered_refund(): void {
        $this->handler()->handle($this->event('evt_r3', 'charge.refunded', $this->charge(10000)));
        $sink = $this->redirectEvents();

        $status = $this->handler()->handle($this->event('evt_r3', 'charge.refunded', $this->charge(10000)));

        $this->assertSame(event_store::STATUS_PROCESSED, $status);
        $this->assertSame('evt_r3', $this->events_of($sink, charge_refunded::class)[0]->other['stripeeventid']);
    }

    /**
     * A dispute sets disputed and fires dispute_created.
     */
    public function test_dispute_created(): void {
        $sink = $this->redirectEvents();

        $status = $this->handler()->handle($this->event('evt_d1', 'charge.dispute.created', $this->dispute('needs_response')));

        $this->assertSame(event_store::STATUS_PROCESSED, $status);
        $this->assertSame(payment_repository::STATUS_DISPUTED, $this->payments->get($this->paymentid)->status);
        $events = $this->events_of($sink, dispute_created::class);
        $this->assertCount(1, $events);
        $this->assertSame('du_1', $events[0]->other['disputeid']);
        $this->assertSame(10000, $events[0]->other['amount']);
        $this->assertSame('fraudulent', $events[0]->other['reason']);
        $this->assertSame('ch_1', $events[0]->other['chargeid']);
        $this->assertSame('needs_response', $events[0]->other['status']);
        $this->assertSame(1800000000, $events[0]->other['duedate']);
    }

    /**
     * The closed event carries the fees Stripe kept: charged minus returned (#2651).
     */
    public function test_dispute_closed_carries_fees(): void {
        $this->handler()->handle($this->event('evt_d1', 'charge.dispute.created', $this->dispute('needs_response')));
        $this->http->respond('GET', self::CHARGE, $this->charge(0));
        $sink = $this->redirectEvents();
        $won = $this->dispute('won', [
            ['object' => 'balance_transaction', 'amount' => -10000, 'fee' => 2000],
            ['object' => 'balance_transaction', 'amount' => -2000, 'fee' => 2000],
            ['object' => 'balance_transaction', 'amount' => 12000, 'fee' => -2000],
        ]);

        $this->handler()->handle($this->event('evt_d6', 'charge.dispute.closed', $won));

        $this->assertSame(2000, $this->events_of($sink, dispute_closed::class)[0]->other['fee']);
    }

    /**
     * A lost dispute keeps the payment disputed and fires dispute_closed.
     */
    public function test_dispute_lost(): void {
        $this->handler()->handle($this->event('evt_d1', 'charge.dispute.created', $this->dispute('needs_response')));
        $sink = $this->redirectEvents();

        $status = $this->handler()->handle($this->event('evt_d2', 'charge.dispute.closed', $this->dispute('lost')));

        $this->assertSame(event_store::STATUS_PROCESSED, $status);
        $this->assertSame(payment_repository::STATUS_DISPUTED, $this->payments->get($this->paymentid)->status);
        $events = $this->events_of($sink, dispute_closed::class);
        $this->assertSame('lost', $events[0]->other['status']);
        $this->assertSame(0, $events[0]->other['fee']);
        $this->assertSame([], $this->http->requests_to('GET', self::CHARGE));
    }

    /**
     * A won dispute restores the status from the charge (here: partially refunded before).
     */
    public function test_dispute_won_restores_status_from_charge(): void {
        $this->handler()->handle($this->event('evt_d1', 'charge.dispute.created', $this->dispute('needs_response')));
        $this->http->respond('GET', self::CHARGE, $this->charge(4000));
        $sink = $this->redirectEvents();

        $status = $this->handler()->handle($this->event('evt_d3', 'charge.dispute.closed', $this->dispute('won')));

        $this->assertSame(event_store::STATUS_PROCESSED, $status);
        $this->assertSame(payment_repository::STATUS_PARTIALLY_REFUNDED, $this->payments->get($this->paymentid)->status);
        $this->assertSame('won', $this->events_of($sink, dispute_closed::class)[0]->other['status']);
    }

    /**
     * A won dispute without refunds sets succeeded again.
     */
    public function test_dispute_won_without_refund(): void {
        $this->handler()->handle($this->event('evt_d1', 'charge.dispute.created', $this->dispute('needs_response')));
        $this->http->respond('GET', self::CHARGE, $this->charge(0));

        $this->handler()->handle($this->event('evt_d4', 'charge.dispute.closed', $this->dispute('warning_closed')));

        $this->assertSame(payment_repository::STATUS_SUCCEEDED, $this->payments->get($this->paymentid)->status);
    }

    /**
     * Money still moved at Stripe: a dispute on a refunded payment is reported, the status stays.
     */
    public function test_dispute_on_refunded_payment_is_reported(): void {
        $this->handler()->handle($this->event('evt_r4', 'charge.refunded', $this->charge(10000)));
        $sink = $this->redirectEvents();

        $status = $this->handler()->handle($this->event('evt_d5', 'charge.dispute.created', $this->dispute('needs_response')));

        $this->assertSame(event_store::STATUS_PROCESSED, $status);
        $this->assertSame(payment_repository::STATUS_REFUNDED, $this->payments->get($this->paymentid)->status);
        $this->assertCount(1, $this->events_of($sink, dispute_created::class));
    }

    /**
     * An event that arrives before checkout.session.completed is refused, so Stripe delivers it again later.
     */
    public function test_event_before_completion_is_retried(): void {
        global $DB;
        $DB->set_field('local_stripeconnect_payment', 'status', payment_repository::STATUS_OPEN, ['id' => $this->paymentid]);
        $sink = $this->redirectEvents();

        try {
            $this->handler()->handle($this->event('evt_r5', 'charge.refunded', $this->charge(4000)));
            $this->fail('An event before the completion must be refused.');
        } catch (\moodle_exception $e) {
            $this->assertSame('error_webhookoutoforder', $e->errorcode);
        }
        $this->assertSame(payment_repository::STATUS_OPEN, $this->payments->get($this->paymentid)->status);
        $this->assertSame([], $this->events_of($sink, charge_refunded::class));
    }

    /**
     * Charges of other checkouts (unknown PaymentIntent, other mode) are ignored.
     */
    public function test_foreign_charges_are_ignored(): void {
        $sink = $this->redirectEvents();
        $foreign = $this->charge(4000);
        $foreign['payment_intent'] = 'pi_other';

        $this->assertSame(event_store::STATUS_IGNORED, $this->handler()->handle(
            $this->event('evt_r6', 'charge.refunded', $foreign)
        ));
        $this->assertSame(event_store::STATUS_IGNORED, $this->handler()->handle(
            $this->event('evt_r7', 'charge.refunded', $this->charge(4000), true)
        ));
        $this->assertSame(payment_repository::STATUS_SUCCEEDED, $this->payments->get($this->paymentid)->status);
        $this->assertSame([], $this->events_of($sink, charge_refunded::class));
    }

    /**
     * A pending refund that fails later updates the refund row and fires refund_updated.
     */
    public function test_refund_updated_updates_status(): void {
        $refundrowid = $this->stored_refund(refund_repository::STATUS_PENDING);
        $sink = $this->redirectEvents();

        $status = $this->handler()->handle($this->event('evt_u1', 'refund.updated', $this->refund_object('failed')));

        $this->assertSame(event_store::STATUS_PROCESSED, $status);
        $row = (new refund_repository())->find_by_refundid('re_1');
        $this->assertSame(refund_repository::STATUS_FAILED, $row->status);
        $this->assertSame('insufficient_funds', $row->failurereason);
        $events = $this->events_of($sink, refund_updated::class);
        $this->assertCount(1, $events);
        $this->assertSame($refundrowid, (int)$events[0]->objectid);
        $this->assertSame([
            'stripeeventid' => 'evt_u1',
            'paymentaccountid' => 7,
            'component' => 'local_shopping_cart',
            'paymentarea' => 'main',
            'itemid' => '1234',
            'refundid' => 're_1',
            'chargeid' => 'ch_1',
            'amount' => 4000,
            'currency' => 'EUR',
            'status' => refund_repository::STATUS_FAILED,
            'failurereason' => 'insufficient_funds',
        ], $events[0]->other);
        $this->assertSame([], $this->http->requests);
    }

    /**
     * An update without change (e.g. the creation of the refund) fires no event.
     */
    public function test_refund_updated_without_change(): void {
        $this->stored_refund(refund_repository::STATUS_PENDING);
        $sink = $this->redirectEvents();

        $status = $this->handler()->handle($this->event('evt_u2', 'refund.updated', $this->refund_object('pending')));

        $this->assertSame(event_store::STATUS_PROCESSED, $status);
        $this->assertSame([], $this->events_of($sink, refund_updated::class));
    }

    /**
     * Refunds not created by local_stripeconnect (e.g. in the Stripe dashboard) or of the other mode are ignored.
     */
    public function test_refund_updated_of_unknown_refund_is_ignored(): void {
        $this->stored_refund(refund_repository::STATUS_PENDING);
        $unknown = $this->refund_object('failed');
        $unknown['id'] = 're_dashboard';

        $this->assertSame(
            event_store::STATUS_IGNORED,
            $this->handler()->handle($this->event('evt_u3', 'refund.updated', $unknown))
        );
        $this->assertSame(
            event_store::STATUS_IGNORED,
            $this->handler()->handle($this->event('evt_u4', 'refund.updated', $this->refund_object('failed'), true))
        );
        $this->assertSame(refund_repository::STATUS_PENDING, (new refund_repository())->find_by_refundid('re_1')->status);
    }

    /**
     * Stores refund re_1 of the payment.
     *
     * @param string $status Refund status.
     * @return int Refund row id
     */
    private function stored_refund(string $status): int {
        return (new refund_repository())->create(
            7,
            $this->paymentid,
            'local_shopping_cart',
            'main',
            '1234',
            'ch_1',
            're_1',
            4000,
            'EUR',
            3700,
            0,
            'Partial',
            $status,
            'key-1',
            false
        );
    }

    /**
     * Builds the Stripe refund of the payment.
     *
     * @param string $status Stripe refund status.
     * @return array
     */
    private function refund_object(string $status): array {
        return [
            'id' => 're_1',
            'object' => 'refund',
            'amount' => 4000,
            'charge' => 'ch_1',
            'payment_intent' => 'pi_1',
            'status' => $status,
            'failure_reason' => $status === 'failed' ? 'insufficient_funds' : null,
        ];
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
     * Builds the handler with a client provider for payment account 7.
     *
     * @return charge_handler
     */
    private function handler(): charge_handler {
        $clients = $this->createMock(client_provider::class);
        $clients->method('get_client')->with(7)->willReturn(new StripeClient([
            'api_key' => 'sk_test_fake',
            'stripe_version' => stripe_helper::$apiversion,
        ]));
        return new charge_handler($this->payments, new refund_repository(), $clients);
    }

    /**
     * Builds the charge of the payment.
     *
     * @param int $amountrefunded Refunded amount in cents.
     * @return array
     */
    private function charge(int $amountrefunded): array {
        return [
            'id' => 'ch_1',
            'object' => 'charge',
            'payment_intent' => 'pi_1',
            'amount' => 10000,
            'amount_refunded' => $amountrefunded,
            'refunded' => $amountrefunded === 10000,
            'currency' => 'eur',
        ];
    }

    /**
     * Builds a dispute over the charge.
     *
     * @param string $status Dispute status.
     * @param array $transactions Balance transactions of the dispute.
     * @return array
     */
    private function dispute(string $status, array $transactions = []): array {
        return [
            'id' => 'du_1',
            'object' => 'dispute',
            'charge' => 'ch_1',
            'payment_intent' => 'pi_1',
            'amount' => 10000,
            'currency' => 'eur',
            'reason' => 'fraudulent',
            'status' => $status,
            'evidence_details' => ['due_by' => 1800000000],
            'balance_transactions' => $transactions,
        ];
    }

    /**
     * Builds a Stripe event.
     *
     * @param string $id Event id.
     * @param string $type Event type.
     * @param array $object Data object.
     * @param bool $livemode Live or test mode.
     * @return Event
     */
    private function event(string $id, string $type, array $object, bool $livemode = false): Event {
        return Event::constructFrom([
            'id' => $id,
            'object' => 'event',
            'type' => $type,
            'livemode' => $livemode,
            'data' => ['object' => $object],
        ]);
    }
}
