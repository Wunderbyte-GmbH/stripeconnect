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
 * Tests for handling checkout.session.* webhook events.
 *
 * @package    local_stripeconnect
 * @category   test
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

declare(strict_types=1);

namespace local_stripeconnect\local\webhook;

use local_stripeconnect\local\account_settings;
use local_stripeconnect\local\client_provider;
use local_stripeconnect\local\event_store;
use local_stripeconnect\local\payment_repository;
use local_stripeconnect\tests\fake_stripe_http_client;
use paygw_stripe\stripe_helper;
use PHPUnit\Framework\Attributes\CoversClass;
use Stripe\Event;
use Stripe\StripeClient;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/local/stripeconnect/tests/fixtures/fake_stripe_http_client.php');

/**
 * Tests for checkout_session_handler.
 */
#[CoversClass(checkout_session_handler::class)]
final class checkout_session_handler_test extends \advanced_testcase {
    /** @var string Stripe path of the PaymentIntent. */
    private const PAYMENTINTENT = '/v1/payment_intents/pi_1';

    /** @var fake_stripe_http_client Fake Stripe transport. */
    private fake_stripe_http_client $http;

    /** @var payment_repository Payment rows. */
    private payment_repository $payments;

    /** @var int Open payment row of the checkout. */
    private int $paymentid;

    /**
     * Installs the fake Stripe transport and creates an open payment row.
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
    }

    /**
     * Restores the Stripe transport.
     */
    protected function tearDown(): void {
        $this->http->uninstall();
        parent::tearDown();
    }

    /**
     * A paid checkout stores session, PaymentIntent, charge, transfer and application fee and succeeds.
     */
    public function test_completed_and_paid_succeeds_with_all_ids(): void {
        $this->respond_paymentintent();

        $status = $this->handler()->handle($this->event('checkout.session.completed', 'paid'));

        $this->assertSame(event_store::STATUS_PROCESSED, $status);
        $row = $this->payments->get($this->paymentid);
        $this->assertSame(payment_repository::STATUS_SUCCEEDED, $row->status);
        $this->assertSame('cs_test_1', $row->checkoutsessionid);
        $this->assertSame('pi_1', $row->paymentintentid);
        $this->assertSame('ch_1', $row->chargeid);
        $this->assertSame('tr_1', $row->transferid);
        $this->assertSame('fee_1', $row->applicationfeeid);
        $request = $this->http->requests_to('GET', self::PAYMENTINTENT)[0];
        $this->assertSame(['latest_charge'], $request['params']['expand']);
    }

    /**
     * Without commission there is no application fee; the payment still succeeds.
     */
    public function test_completed_without_application_fee(): void {
        $this->respond_paymentintent(null);

        $this->handler()->handle($this->event('checkout.session.completed', 'paid'));

        $row = $this->payments->get($this->paymentid);
        $this->assertSame(payment_repository::STATUS_SUCCEEDED, $row->status);
        $this->assertNull($row->applicationfeeid);
        $this->assertSame('tr_1', $row->transferid);
    }

    /**
     * A completed checkout with a delayed payment method (e.g. SEPA) stores the ids and stays open.
     */
    public function test_completed_but_unpaid_stays_open(): void {
        $status = $this->handler()->handle($this->event('checkout.session.completed', 'unpaid'));

        $this->assertSame(event_store::STATUS_PROCESSED, $status);
        $row = $this->payments->get($this->paymentid);
        $this->assertSame(payment_repository::STATUS_OPEN, $row->status);
        $this->assertSame('cs_test_1', $row->checkoutsessionid);
        $this->assertSame('pi_1', $row->paymentintentid);
        $this->assertNull($row->chargeid);
        $this->assertSame([], $this->http->requests);
    }

    /**
     * The delayed payment succeeds later.
     */
    public function test_async_payment_succeeded(): void {
        $this->handler()->handle($this->event('checkout.session.completed', 'unpaid'));
        $this->respond_paymentintent();

        $status = $this->handler()->handle($this->event('checkout.session.async_payment_succeeded', 'paid'));

        $this->assertSame(event_store::STATUS_PROCESSED, $status);
        $row = $this->payments->get($this->paymentid);
        $this->assertSame(payment_repository::STATUS_SUCCEEDED, $row->status);
        $this->assertSame('ch_1', $row->chargeid);
    }

    /**
     * The delayed payment fails.
     */
    public function test_async_payment_failed(): void {
        $status = $this->handler()->handle($this->event('checkout.session.async_payment_failed', 'unpaid'));

        $this->assertSame(event_store::STATUS_PROCESSED, $status);
        $row = $this->payments->get($this->paymentid);
        $this->assertSame(payment_repository::STATUS_FAILED, $row->status);
        $this->assertSame('cs_test_1', $row->checkoutsessionid);
    }

    /**
     * An abandoned checkout expires; there is no PaymentIntent.
     */
    public function test_expired(): void {
        $status = $this->handler()->handle($this->event('checkout.session.expired', 'unpaid', null));

        $this->assertSame(event_store::STATUS_PROCESSED, $status);
        $row = $this->payments->get($this->paymentid);
        $this->assertSame(payment_repository::STATUS_EXPIRED, $row->status);
        $this->assertSame('cs_test_1', $row->checkoutsessionid);
        $this->assertNull($row->paymentintentid);
    }

    /**
     * A checkout without payment (100 % discount) succeeds without Stripe payment ids.
     */
    public function test_completed_without_payment_required(): void {
        $status = $this->handler()->handle($this->event('checkout.session.completed', 'no_payment_required', null));

        $this->assertSame(event_store::STATUS_PROCESSED, $status);
        $this->assertSame(payment_repository::STATUS_SUCCEEDED, $this->payments->get($this->paymentid)->status);
        $this->assertSame([], $this->http->requests);
    }

    /**
     * A redelivered completion changes nothing and is processed again without error.
     */
    public function test_redelivered_completion(): void {
        $this->respond_paymentintent();
        $this->handler()->handle($this->event('checkout.session.completed', 'paid'));

        $status = $this->handler()->handle($this->event('checkout.session.completed', 'paid'));

        $this->assertSame(event_store::STATUS_PROCESSED, $status);
        $this->assertSame(payment_repository::STATUS_SUCCEEDED, $this->payments->get($this->paymentid)->status);
    }

    /**
     * An expiry that arrives after the payment (out of order) is ignored.
     */
    public function test_expired_after_payment_is_ignored(): void {
        $this->respond_paymentintent();
        $this->handler()->handle($this->event('checkout.session.completed', 'paid'));

        $status = $this->handler()->handle($this->event('checkout.session.expired', 'paid'));

        $this->assertSame(event_store::STATUS_IGNORED, $status);
        $this->assertSame(payment_repository::STATUS_SUCCEEDED, $this->payments->get($this->paymentid)->status);
    }

    /**
     * Checkouts that local_stripeconnect did not prepare (no metadata, unknown row) are ignored.
     */
    public function test_foreign_checkouts_are_ignored(): void {
        $nometadata = $this->event('checkout.session.completed', 'paid', 'pi_1', []);
        $unknownrow = $this->event('checkout.session.completed', 'paid', 'pi_1', [
            'stripeconnect_paymentid' => (string)($this->paymentid + 1000),
            'paymentaccountid' => '7',
        ]);

        $this->assertSame(event_store::STATUS_IGNORED, $this->handler()->handle($nometadata));
        $this->assertSame(event_store::STATUS_IGNORED, $this->handler()->handle($unknownrow));
        $this->assertSame([], $this->http->requests);
        $this->assertSame(payment_repository::STATUS_OPEN, $this->payments->get($this->paymentid)->status);
    }

    /**
     * Metadata that does not match the row (other payment account, other mode) is not trusted.
     */
    public function test_mismatching_checkouts_are_ignored(): void {
        $otheraccount = $this->event('checkout.session.completed', 'paid', 'pi_1', [
            'stripeconnect_paymentid' => (string)$this->paymentid,
            'paymentaccountid' => '8',
        ]);
        $livemode = $this->event('checkout.session.completed', 'paid', 'pi_1', null, true);

        $this->assertSame(event_store::STATUS_IGNORED, $this->handler()->handle($otheraccount));
        $this->assertSame(event_store::STATUS_IGNORED, $this->handler()->handle($livemode));
        $this->assertSame(payment_repository::STATUS_OPEN, $this->payments->get($this->paymentid)->status);
    }

    /**
     * Other checkout.session events are not handled.
     */
    public function test_other_event_type_is_ignored(): void {
        $this->assertSame(
            event_store::STATUS_IGNORED,
            $this->handler()->handle($this->event('checkout.session.something_new', 'paid'))
        );
    }

    /**
     * Stripe errors are passed on, so the event is marked failed and Stripe retries; the row stays open.
     */
    public function test_stripe_error_is_passed_on(): void {
        $this->http->respond('GET', self::PAYMENTINTENT, new \Stripe\Exception\ApiConnectionException('Simulated failure'));

        try {
            $this->handler()->handle($this->event('checkout.session.completed', 'paid'));
            $this->fail('A Stripe error must be passed on.');
        } catch (\Stripe\Exception\ApiConnectionException $e) {
            $this->assertSame(payment_repository::STATUS_OPEN, $this->payments->get($this->paymentid)->status);
        }
    }

    /**
     * Prepares the PaymentIntent with its latest charge.
     *
     * @param string|null $applicationfee Application fee id, null without commission.
     */
    private function respond_paymentintent(?string $applicationfee = 'fee_1'): void {
        $this->http->respond('GET', self::PAYMENTINTENT, [
            'id' => 'pi_1',
            'object' => 'payment_intent',
            'latest_charge' => [
                'id' => 'ch_1',
                'object' => 'charge',
                'transfer' => 'tr_1',
                'application_fee' => $applicationfee,
            ],
        ]);
    }

    /**
     * Builds the handler with a client provider for payment account 7.
     *
     * @return checkout_session_handler
     */
    private function handler(): checkout_session_handler {
        $clients = $this->createMock(client_provider::class);
        $clients->method('get_client')->with(7)->willReturn(new StripeClient([
            'api_key' => 'sk_test_fake',
            'stripe_version' => stripe_helper::$apiversion,
        ]));
        return new checkout_session_handler($this->payments, $clients);
    }

    /**
     * Builds a checkout.session.* event.
     *
     * @param string $type Event type.
     * @param string $paymentstatus Checkout Session payment_status.
     * @param string|null $paymentintent PaymentIntent id.
     * @param array|null $metadata Session metadata, null for the metadata of the open row.
     * @param bool $livemode Live or test mode.
     * @return Event
     */
    private function event(
        string $type,
        string $paymentstatus,
        ?string $paymentintent = 'pi_1',
        ?array $metadata = null,
        bool $livemode = false
    ): Event {
        $metadata ??= ['stripeconnect_paymentid' => (string)$this->paymentid, 'paymentaccountid' => '7'];
        return Event::constructFrom([
            'id' => 'evt_' . random_string(8),
            'object' => 'event',
            'type' => $type,
            'livemode' => $livemode,
            'data' => ['object' => [
                'id' => 'cs_test_1',
                'object' => 'checkout.session',
                'payment_intent' => $paymentintent,
                'payment_status' => $paymentstatus,
                'metadata' => $metadata,
            ]],
        ]);
    }
}
