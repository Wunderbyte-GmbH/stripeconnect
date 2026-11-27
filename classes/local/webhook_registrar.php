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

namespace local_stripeconnect\local;

use moodle_exception;
use paygw_stripe\stripe_helper;
use Stripe\Exception\ApiErrorException;
use Stripe\Exception\InvalidRequestException;
use Stripe\StripeClient;

/**
 * Registers the platform and the Connect webhook endpoint of local_stripeconnect at Stripe.
 *
 * Safe to run repeatedly: existing endpoints are kept, repaired or, if deleted at Stripe, created again.
 *
 * @package    local_stripeconnect
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class webhook_registrar {
    /** @var string Endpoint was created. */
    public const RESULT_CREATED = 'created';
    /** @var string Endpoint exists at Stripe as expected. */
    public const RESULT_UNCHANGED = 'unchanged';
    /** @var string Endpoint existed and was repaired (URL, events, enabled). */
    public const RESULT_UPDATED = 'updated';
    /** @var string Endpoint was deleted at Stripe and created again. */
    public const RESULT_RECREATED = 'recreated';

    /** @var array<string, string[]> Stripe events per endpoint. */
    public const EVENTS = [
        webhook_repository::ENDPOINT_PLATFORM => [
            'checkout.session.completed',
            'checkout.session.async_payment_succeeded',
            'checkout.session.async_payment_failed',
            'checkout.session.expired',
            'charge.refunded',
            'refund.updated',
            'charge.dispute.created',
            'charge.dispute.closed',
        ],
        webhook_repository::ENDPOINT_CONNECT => [
            'account.updated',
            'payout.paid',
            'payout.failed',
        ],
    ];

    /**
     * Constructor.
     *
     * @param client_provider $clients Provides the Stripe client of a payment account.
     * @param webhook_repository $webhooks Stores the registered endpoints.
     */
    public function __construct(
        /** @var client_provider Provides the Stripe client of a payment account. */
        private readonly client_provider $clients,
        /** @var webhook_repository Stores the registered endpoints. */
        private readonly webhook_repository $webhooks
    ) {
    }

    /**
     * Registers both endpoints with the keys of a payment account.
     *
     * @param int $paymentaccountid Payment account whose platform keys are used.
     * @return array<string, string> Result (RESULT_*) per endpoint.
     * @throws moodle_exception If Stripe refuses a request.
     */
    public function register(int $paymentaccountid): array {
        $client = $this->clients->get_client($paymentaccountid);
        $livemode = $this->clients->is_livemode($paymentaccountid);

        $results = [];
        foreach (array_keys(self::EVENTS) as $endpoint) {
            try {
                $results[$endpoint] = $this->register_endpoint($client, $endpoint, $livemode, $paymentaccountid);
            } catch (ApiErrorException $e) {
                throw new moodle_exception('error_webhookregistration', 'local_stripeconnect', '', $endpoint, $e->getMessage());
            }
        }
        return $results;
    }

    /**
     * Creates, keeps, repairs or recreates one endpoint.
     *
     * @param StripeClient $client
     * @param string $endpoint webhook_repository::ENDPOINT_*.
     * @param bool $livemode
     * @param int $paymentaccountid
     * @return string RESULT_*
     * @throws ApiErrorException
     */
    private function register_endpoint(StripeClient $client, string $endpoint, bool $livemode, int $paymentaccountid): string {
        $existing = $this->webhooks->find($endpoint, $livemode);
        if ($existing === null) {
            $this->create($client, $endpoint, $livemode, $paymentaccountid);
            return self::RESULT_CREATED;
        }

        try {
            $current = $client->webhookEndpoints->retrieve($existing->endpointid);
        } catch (InvalidRequestException $e) {
            if ($e->getHttpStatus() !== 404) {
                throw $e;
            }
            $this->create($client, $endpoint, $livemode, $paymentaccountid);
            return self::RESULT_RECREATED;
        }

        $url = self::url($endpoint);
        $events = (array)($current->enabled_events ?? []);
        $missing = in_array('*', $events, true) ? [] : array_diff(self::EVENTS[$endpoint], $events);
        if ($current->url === $url && !$missing && $current->status !== 'disabled') {
            return self::RESULT_UNCHANGED;
        }

        $client->webhookEndpoints->update($existing->endpointid, [
            'url' => $url,
            'enabled_events' => array_values(array_unique(array_merge($events, $missing))),
            'disabled' => false,
        ]);
        return self::RESULT_UPDATED;
    }

    /**
     * Creates an endpoint at Stripe and stores its id and signing secret.
     *
     * @param StripeClient $client
     * @param string $endpoint webhook_repository::ENDPOINT_*.
     * @param bool $livemode
     * @param int $paymentaccountid
     * @throws ApiErrorException
     */
    private function create(StripeClient $client, string $endpoint, bool $livemode, int $paymentaccountid): void {
        $created = $client->webhookEndpoints->create([
            'url' => self::url($endpoint),
            'enabled_events' => self::EVENTS[$endpoint],
            'api_version' => stripe_helper::$apiversion,
            'connect' => $endpoint === webhook_repository::ENDPOINT_CONNECT,
            'description' => "local_stripeconnect {$endpoint} events",
        ]);
        $this->webhooks->save($endpoint, $livemode, (string)$created->id, (string)$created->secret, $paymentaccountid);
    }

    /**
     * URL Stripe sends the events of an endpoint to.
     *
     * @param string $endpoint webhook_repository::ENDPOINT_*.
     * @return string
     */
    private static function url(string $endpoint): string {
        return (new \moodle_url('/local/stripeconnect/webhook.php', ['endpoint' => $endpoint]))->out(false);
    }
}
