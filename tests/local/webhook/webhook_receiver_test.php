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
 * Tests for receiving Stripe webhook requests.
 *
 * @package    local_stripeconnect
 * @category   test
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

declare(strict_types=1);

namespace local_stripeconnect\local\webhook;

use local_stripeconnect\event\charge_refunded;
use local_stripeconnect\event\connected_account_updated;
use local_stripeconnect\local\account_settings;
use local_stripeconnect\local\client_provider;
use local_stripeconnect\local\event_store;
use local_stripeconnect\local\payment_repository;
use local_stripeconnect\local\webhook_repository;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Tests for webhook_receiver.
 */
#[CoversClass(webhook_receiver::class)]
final class webhook_receiver_test extends \advanced_testcase {
    /** @var string Signing secret of the platform endpoint (test mode). */
    private const PLATFORMSECRET = 'whsec_platform';

    /** @var string Signing secret of the Connect endpoint (test mode). */
    private const CONNECTSECRET = 'whsec_connect';

    /** @var int Payment account of the provider. */
    private int $paymentaccountid;

    /**
     * Stores both endpoints and a payment account with the provider's Express account.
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

        $webhooks = new webhook_repository();
        $accountid = $this->paymentaccountid;
        $webhooks->save(webhook_repository::ENDPOINT_PLATFORM, false, 'we_1Platform', self::PLATFORMSECRET, $accountid);
        $webhooks->save(webhook_repository::ENDPOINT_CONNECT, false, 'we_1Connect', self::CONNECTSECRET, $accountid);
        \core\di::set(client_provider::class, $this->createMock(client_provider::class));
    }

    /**
     * A signed event is stored, handled and answered with 200.
     */
    public function test_signed_event_is_processed(): void {
        $sink = $this->redirectEvents();
        $payload = $this->account_updated('evt_1');

        $code = $this->receiver()->receive('connect', $payload, $this->signature($payload, self::CONNECTSECRET));

        $this->assertSame(200, $code);
        $this->assertSame(event_store::STATUS_PROCESSED, $this->stored('evt_1')->status);
        $this->assertSame($payload, $this->stored('evt_1')->payload);
        $this->assertCount(1, $this->events_of($sink, connected_account_updated::class));
    }

    /**
     * A redelivered event is answered with 200 but not handled again.
     */
    public function test_redelivered_event_is_not_handled_again(): void {
        $payload = $this->account_updated('evt_1');
        $this->receiver()->receive('connect', $payload, $this->signature($payload, self::CONNECTSECRET));
        $sink = $this->redirectEvents();

        $code = $this->receiver()->receive('connect', $payload, $this->signature($payload, self::CONNECTSECRET));

        $this->assertSame(200, $code);
        $this->assertSame([], $sink->get_events());
    }

    /**
     * Requests that are not signed with the secret of the endpoint are refused with 400 and not stored.
     *
     * @param string $endpoint Endpoint in the URL.
     * @param string $secret Secret used for signing.
     * @param int $age Age of the signature in seconds.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('unverifiable_provider')]
    public function test_unverifiable_request_is_refused(string $endpoint, string $secret, int $age): void {
        global $DB;
        $payload = $this->account_updated('evt_1');

        $code = $this->receiver()->receive($endpoint, $payload, $this->signature($payload, $secret, time() - $age));

        $this->assertSame(400, $code);
        $this->assertSame(0, $DB->count_records('local_stripeconnect_event'));
    }

    /**
     * Requests that cannot be verified.
     *
     * @return array
     */
    public static function unverifiable_provider(): array {
        return [
            'wrong secret' => ['connect', 'whsec_forged', 0],
            'secret of the other endpoint' => ['connect', self::PLATFORMSECRET, 0],
            'replayed old request' => ['connect', self::CONNECTSECRET, 3600],
            'unknown endpoint' => ['payments', self::CONNECTSECRET, 0],
        ];
    }

    /**
     * Without a stored endpoint for the mode of the event there is no secret: 400.
     */
    public function test_event_of_unregistered_mode_is_refused(): void {
        $payload = $this->account_updated('evt_1', true);

        $code = $this->receiver()->receive('connect', $payload, $this->signature($payload, self::CONNECTSECRET));

        $this->assertSame(400, $code);
    }

    /**
     * A body that is not JSON or has no signature header is refused.
     */
    public function test_malformed_request_is_refused(): void {
        $notjson = $this->signature('not json', self::CONNECTSECRET);
        $this->assertSame(400, $this->receiver()->receive('connect', 'not json', $notjson));
        $payload = $this->account_updated('evt_1');
        $this->assertSame(400, $this->receiver()->receive('connect', $payload, ''));
    }

    /**
     * Event types without handler are stored as ignored and answered with 200, so Stripe does not retry.
     */
    public function test_unhandled_event_type_is_ignored(): void {
        $payload = $this->payload(['id' => 'evt_2', 'type' => 'customer.created', 'data' => ['object' => ['id' => 'cus_1']]]);

        $code = $this->receiver()->receive('platform', $payload, $this->signature($payload, self::PLATFORMSECRET));

        $this->assertSame(200, $code);
        $this->assertSame(event_store::STATUS_IGNORED, $this->stored('evt_2')->status);
    }

    /**
     * Handlers are chosen per endpoint: a Connect event type on the platform endpoint is not handled.
     */
    public function test_handlers_are_chosen_per_endpoint(): void {
        $sink = $this->redirectEvents();
        $payload = $this->account_updated('evt_1');

        $code = $this->receiver()->receive('platform', $payload, $this->signature($payload, self::PLATFORMSECRET));

        $this->assertSame(200, $code);
        $this->assertSame(event_store::STATUS_IGNORED, $this->stored('evt_1')->status);
        $this->assertSame([], $sink->get_events());
    }

    /**
     * A failing handler leads to 500 and status failed; nothing it wrote is kept; Stripe's retry is processed.
     */
    public function test_failing_handler_is_retried(): void {
        // The receiver rolls back its own transaction; that needs a test without the outer test transaction.
        $this->preventResetByRollback();
        $payments = new payment_repository();
        $paymentid = $payments->create_open(
            $this->paymentaccountid,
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
        $payments->record_stripe_ids($paymentid, ['checkoutsessionid' => 'cs_test_1', 'paymentintentid' => 'pi_1']);
        $payload = $this->payload(['id' => 'evt_3', 'type' => 'charge.refunded', 'data' => ['object' => [
            'id' => 'ch_1',
            'object' => 'charge',
            'payment_intent' => 'pi_1',
            'amount' => 10000,
            'amount_refunded' => 10000,
            'refunded' => true,
            'currency' => 'eur',
        ]]]);

        // The refund arrives before the payment is completed.
        $code = $this->receiver()->receive('platform', $payload, $this->signature($payload, self::PLATFORMSECRET));

        $this->assertSame(500, $code);
        $this->assertDebuggingCalled();
        $this->assertSame(event_store::STATUS_FAILED, $this->stored('evt_3')->status);
        $this->assertNull($payments->get($paymentid)->chargeid);

        // Stripe retries after the completion.
        $payments->change_status($paymentid, payment_repository::STATUS_SUCCEEDED);
        $sink = $this->redirectEvents();
        $code = $this->receiver()->receive('platform', $payload, $this->signature($payload, self::PLATFORMSECRET));

        $this->assertSame(200, $code);
        $this->assertSame(event_store::STATUS_PROCESSED, $this->stored('evt_3')->status);
        $this->assertSame(payment_repository::STATUS_REFUNDED, $payments->get($paymentid)->status);
        $this->assertCount(1, $this->events_of($sink, charge_refunded::class));
    }

    /**
     * Builds the receiver like webhook.php does.
     *
     * @return webhook_receiver
     */
    private function receiver(): webhook_receiver {
        return \core\di::get(webhook_receiver::class);
    }

    /**
     * Returns the stored event.
     *
     * @param string $eventid Stripe event id.
     * @return \stdClass
     */
    private function stored(string $eventid): \stdClass {
        global $DB;
        return $DB->get_record('local_stripeconnect_event', ['eventid' => $eventid], '*', MUST_EXIST);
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
     * Builds the body of an account.updated event of the provider.
     *
     * @param string $id Event id.
     * @param bool $livemode Live or test mode.
     * @return string
     */
    private function account_updated(string $id, bool $livemode = false): string {
        return $this->payload([
            'id' => $id,
            'type' => 'account.updated',
            'account' => 'acct_1Provider',
            'livemode' => $livemode,
            'data' => ['object' => [
                'id' => 'acct_1Provider',
                'object' => 'account',
                'capabilities' => ['transfers' => 'active'],
                'payouts_enabled' => true,
                'requirements' => ['currently_due' => []],
            ]],
        ]);
    }

    /**
     * Builds a request body as Stripe sends it.
     *
     * @param array $event Event values.
     * @return string
     */
    private function payload(array $event): string {
        return json_encode($event + [
            'object' => 'event',
            'api_version' => '2025-01-27.acacia',
            'created' => time(),
            'livemode' => false,
        ]);
    }

    /**
     * Builds the Stripe-Signature header.
     *
     * @param string $payload Request body.
     * @param string $secret Signing secret.
     * @param int|null $time Signing time.
     * @return string
     */
    private function signature(string $payload, string $secret, ?int $time = null): string {
        $time ??= time();
        return 't=' . $time . ',v1=' . hash_hmac('sha256', "{$time}.{$payload}", $secret);
    }
}
