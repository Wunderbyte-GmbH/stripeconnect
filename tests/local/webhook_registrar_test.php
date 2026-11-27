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
 * Tests for registering the Stripe webhook endpoints.
 *
 * @package    local_stripeconnect
 * @category   test
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

declare(strict_types=1);

namespace local_stripeconnect\local;

use local_stripeconnect\tests\fake_stripe_http_client;
use paygw_stripe\stripe_helper;
use PHPUnit\Framework\Attributes\CoversClass;
use Stripe\StripeClient;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/local/stripeconnect/tests/fixtures/fake_stripe_http_client.php');

/**
 * Tests for webhook_registrar.
 */
#[CoversClass(webhook_registrar::class)]
final class webhook_registrar_test extends \advanced_testcase {
    /** @var string Stripe path for creating endpoints. */
    private const CREATE = '/v1/webhook_endpoints';

    /** @var fake_stripe_http_client Fake Stripe transport. */
    private fake_stripe_http_client $http;

    /** @var webhook_repository Stored endpoints. */
    private webhook_repository $webhooks;

    /**
     * Installs the fake Stripe transport.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->http = new fake_stripe_http_client();
        $this->http->install();
        $this->webhooks = new webhook_repository();
    }

    /**
     * Restores the Stripe transport.
     */
    protected function tearDown(): void {
        $this->http->uninstall();
        parent::tearDown();
    }

    /**
     * Without stored endpoints, one platform and one Connect endpoint are created and their secrets stored.
     */
    public function test_register_creates_both_endpoints(): void {
        $this->http->respond_sequence('POST', self::CREATE, [
            $this->endpoint('we_1Platform', 'platform', webhook_registrar::EVENTS['platform'], 'whsec_platform'),
            $this->endpoint('we_1Connect', 'connect', webhook_registrar::EVENTS['connect'], 'whsec_connect'),
        ]);

        $results = $this->registrar()->register(7);

        $this->assertSame([
            webhook_repository::ENDPOINT_PLATFORM => webhook_registrar::RESULT_CREATED,
            webhook_repository::ENDPOINT_CONNECT => webhook_registrar::RESULT_CREATED,
        ], $results);

        $platform = $this->webhooks->find(webhook_repository::ENDPOINT_PLATFORM, false);
        $this->assertSame('we_1Platform', $platform->endpointid);
        $this->assertSame('whsec_platform', $platform->secret);
        $this->assertSame(7, (int)$platform->paymentaccountid);
        $connect = $this->webhooks->find(webhook_repository::ENDPOINT_CONNECT, false);
        $this->assertSame('we_1Connect', $connect->endpointid);
        $this->assertSame('whsec_connect', $connect->secret);

        [$platformrequest, $connectrequest] = $this->http->requests_to('POST', self::CREATE);
        $this->assertSame($this->url('platform'), $platformrequest['params']['url']);
        $this->assertSame(webhook_registrar::EVENTS['platform'], $platformrequest['params']['enabled_events']);
        $this->assertSame(stripe_helper::$apiversion, $platformrequest['params']['api_version']);
        $this->assertSame('false', $platformrequest['params']['connect']);
        $this->assertSame($this->url('connect'), $connectrequest['params']['url']);
        $this->assertSame(webhook_registrar::EVENTS['connect'], $connectrequest['params']['enabled_events']);
        $this->assertSame('true', $connectrequest['params']['connect']);
    }

    /**
     * Endpoints registered with a live key are stored as live.
     */
    public function test_register_with_live_key_stores_live_endpoints(): void {
        $this->http->respond_sequence('POST', self::CREATE, [
            $this->endpoint('we_1Platform', 'platform', webhook_registrar::EVENTS['platform'], 'whsec_platform'),
            $this->endpoint('we_1Connect', 'connect', webhook_registrar::EVENTS['connect'], 'whsec_connect'),
        ]);

        $this->registrar(true)->register(7);

        $this->assertNotNull($this->webhooks->find(webhook_repository::ENDPOINT_PLATFORM, true));
        $this->assertNotNull($this->webhooks->find(webhook_repository::ENDPOINT_CONNECT, true));
        $this->assertNull($this->webhooks->find(webhook_repository::ENDPOINT_PLATFORM, false));
    }

    /**
     * Running the registration again changes nothing when Stripe has the endpoints as expected.
     */
    public function test_register_again_keeps_matching_endpoints(): void {
        $this->store_existing();
        $this->http->respond(
            'GET',
            '/v1/webhook_endpoints/we_1Platform',
            $this->endpoint('we_1Platform', 'platform', webhook_registrar::EVENTS['platform'])
        );
        $this->http->respond(
            'GET',
            '/v1/webhook_endpoints/we_1Connect',
            $this->endpoint('we_1Connect', 'connect', webhook_registrar::EVENTS['connect'])
        );

        $results = $this->registrar()->register(7);

        $this->assertSame(webhook_registrar::RESULT_UNCHANGED, $results[webhook_repository::ENDPOINT_PLATFORM]);
        $this->assertSame(webhook_registrar::RESULT_UNCHANGED, $results[webhook_repository::ENDPOINT_CONNECT]);
        $this->assertSame([], $this->http->requests_to('POST', self::CREATE));
        $this->assertSame('whsec_platform', $this->webhooks->find(webhook_repository::ENDPOINT_PLATFORM, false)->secret);
    }

    /**
     * Missing events, a changed URL or a disabled endpoint are repaired in place; the secret stays.
     */
    public function test_register_repairs_existing_endpoint(): void {
        $this->store_existing();
        $outdated = $this->endpoint('we_1Platform', 'platform', ['checkout.session.completed', 'customer.created']);
        $outdated['url'] = 'https://old.example.com/local/stripeconnect/webhook.php?endpoint=platform';
        $outdated['status'] = 'disabled';
        $this->http->respond('GET', '/v1/webhook_endpoints/we_1Platform', $outdated);
        $this->http->respond(
            'POST',
            '/v1/webhook_endpoints/we_1Platform',
            $this->endpoint('we_1Platform', 'platform', webhook_registrar::EVENTS['platform'])
        );
        $this->http->respond(
            'GET',
            '/v1/webhook_endpoints/we_1Connect',
            $this->endpoint('we_1Connect', 'connect', webhook_registrar::EVENTS['connect'])
        );

        $results = $this->registrar()->register(7);

        $this->assertSame(webhook_registrar::RESULT_UPDATED, $results[webhook_repository::ENDPOINT_PLATFORM]);
        $this->assertSame(webhook_registrar::RESULT_UNCHANGED, $results[webhook_repository::ENDPOINT_CONNECT]);
        $update = $this->http->requests_to('POST', '/v1/webhook_endpoints/we_1Platform')[0]['params'];
        $this->assertSame($this->url('platform'), $update['url']);
        $this->assertSame('false', $update['disabled']);
        // Required events are added, other events of the endpoint are kept.
        foreach (webhook_registrar::EVENTS['platform'] as $event) {
            $this->assertContains($event, $update['enabled_events']);
        }
        $this->assertContains('customer.created', $update['enabled_events']);
        $this->assertSame('whsec_platform', $this->webhooks->find(webhook_repository::ENDPOINT_PLATFORM, false)->secret);
    }

    /**
     * An endpoint deleted in the Stripe dashboard is created again with a new secret.
     */
    public function test_register_recreates_deleted_endpoint(): void {
        $this->store_existing();
        $this->http->respond('GET', '/v1/webhook_endpoints/we_1Platform', \Stripe\Exception\InvalidRequestException::factory(
            'No such webhook endpoint',
            404,
            null,
            null,
            null,
            'resource_missing'
        ));
        $this->http->respond(
            'POST',
            self::CREATE,
            $this->endpoint('we_2Platform', 'platform', webhook_registrar::EVENTS['platform'], 'whsec_new')
        );
        $this->http->respond(
            'GET',
            '/v1/webhook_endpoints/we_1Connect',
            $this->endpoint('we_1Connect', 'connect', webhook_registrar::EVENTS['connect'])
        );

        $results = $this->registrar()->register(7);

        $this->assertSame(webhook_registrar::RESULT_RECREATED, $results[webhook_repository::ENDPOINT_PLATFORM]);
        $platform = $this->webhooks->find(webhook_repository::ENDPOINT_PLATFORM, false);
        $this->assertSame('we_2Platform', $platform->endpointid);
        $this->assertSame('whsec_new', $platform->secret);
    }

    /**
     * Other Stripe errors are reported as moodle_exception; nothing is stored.
     */
    public function test_register_maps_stripe_errors(): void {
        $this->http->respond('POST', self::CREATE, new \Stripe\Exception\ApiConnectionException('Simulated network failure'));

        try {
            $this->registrar()->register(7);
            $this->fail('A Stripe error must be mapped to a moodle_exception.');
        } catch (\moodle_exception $e) {
            $this->assertSame('error_webhookregistration', $e->errorcode);
            $this->assertStringContainsString('Simulated network failure', (string)$e->debuginfo);
        }
        $this->assertNull($this->webhooks->find(webhook_repository::ENDPOINT_PLATFORM, false));
    }

    /**
     * Stripe sends exactly the event types the handlers of each endpoint process.
     */
    public function test_registered_events_match_handlers(): void {
        $platform = array_merge(
            \local_stripeconnect\local\webhook\checkout_session_handler::TYPES,
            \local_stripeconnect\local\webhook\charge_handler::TYPES
        );
        $connect = \local_stripeconnect\local\webhook\connect_handler::TYPES;

        $this->assertEqualsCanonicalizing($platform, webhook_registrar::EVENTS[webhook_repository::ENDPOINT_PLATFORM]);
        $this->assertEqualsCanonicalizing($connect, webhook_registrar::EVENTS[webhook_repository::ENDPOINT_CONNECT]);
    }

    /**
     * Stores both endpoints as registered earlier.
     */
    private function store_existing(): void {
        $this->webhooks->save(webhook_repository::ENDPOINT_PLATFORM, false, 'we_1Platform', 'whsec_platform', 7);
        $this->webhooks->save(webhook_repository::ENDPOINT_CONNECT, false, 'we_1Connect', 'whsec_connect', 7);
    }

    /**
     * Builds the registrar with a client provider for payment account 7.
     *
     * @param bool $livemode Whether the payment account uses a live key.
     * @return webhook_registrar
     */
    private function registrar(bool $livemode = false): webhook_registrar {
        $clients = $this->createMock(client_provider::class);
        $clients->method('get_client')->with(7)->willReturn(new StripeClient([
            'api_key' => $livemode ? 'sk_live_fake' : 'sk_test_fake',
            'stripe_version' => stripe_helper::$apiversion,
        ]));
        $clients->method('is_livemode')->with(7)->willReturn($livemode);
        return new webhook_registrar($clients, $this->webhooks);
    }

    /**
     * Expected URL of an endpoint.
     *
     * @param string $endpoint
     * @return string
     */
    private function url(string $endpoint): string {
        return (new \moodle_url('/local/stripeconnect/webhook.php', ['endpoint' => $endpoint]))->out(false);
    }

    /**
     * Builds a Stripe webhook endpoint response.
     *
     * @param string $id Endpoint id.
     * @param string $endpoint platform or connect.
     * @param string[] $events Enabled events.
     * @param string|null $secret Secret (only returned on create).
     * @return array
     */
    private function endpoint(string $id, string $endpoint, array $events, ?string $secret = null): array {
        $response = [
            'id' => $id,
            'object' => 'webhook_endpoint',
            'url' => $this->url($endpoint),
            'enabled_events' => $events,
            'status' => 'enabled',
            'application' => null,
        ];
        if ($secret !== null) {
            $response['secret'] = $secret;
        }
        return $response;
    }
}
