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

use local_stripeconnect\local\event_store;
use local_stripeconnect\local\webhook_repository;
use Stripe\Exception\SignatureVerificationException;
use Stripe\Webhook;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/payment/gateway/stripe/.extlib/stripe-php/init.php');

/**
 * Receives a Stripe webhook request: verifies the signature, stores the event once and runs its handler.
 *
 * Answers: 200 handled, ignored or already finished; 400 not verifiable (Stripe retries, the dashboard
 * shows it); 500 handler failed (event marked failed, Stripe retries).
 *
 * @package    local_stripeconnect
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class webhook_receiver {
    /**
     * Constructor.
     *
     * @param webhook_repository $webhooks Registered endpoints and their secrets.
     * @param event_store $events Received events.
     * @param checkout_session_handler $checkout Handler for checkout.session.*.
     * @param charge_handler $charges Handler for refunds and disputes.
     * @param connect_handler $connect Handler for connected account events.
     */
    public function __construct(
        /** @var webhook_repository Registered endpoints and their secrets. */
        private readonly webhook_repository $webhooks,
        /** @var event_store Received events. */
        private readonly event_store $events,
        /** @var checkout_session_handler Handler for checkout.session.*. */
        private readonly checkout_session_handler $checkout,
        /** @var charge_handler Handler for refunds and disputes. */
        private readonly charge_handler $charges,
        /** @var connect_handler Handler for connected account events. */
        private readonly connect_handler $connect
    ) {
    }

    /**
     * Handles one webhook request.
     *
     * @param string $endpoint Endpoint from the URL (platform or connect).
     * @param string $payload Raw request body.
     * @param string $signature Stripe-Signature header.
     * @return int HTTP status code for the answer.
     */
    public function receive(string $endpoint, string $payload, string $signature): int {
        global $DB;
        if (!in_array($endpoint, [webhook_repository::ENDPOINT_PLATFORM, webhook_repository::ENDPOINT_CONNECT], true)) {
            return 400;
        }
        $data = json_decode($payload, true);
        if ($signature === '' || !is_array($data)) {
            return 400;
        }
        // The mode only selects the secret; the signature check below covers it.
        $webhook = $this->webhooks->find($endpoint, !empty($data['livemode']));
        if ($webhook === null) {
            return 400;
        }
        try {
            $event = Webhook::constructEvent($payload, $signature, $webhook->secret);
        } catch (SignatureVerificationException | \UnexpectedValueException $e) {
            return 400;
        }

        $id = $this->events->begin($event, $endpoint, $payload);
        if ($id === null) {
            return 200;
        }
        $handler = $this->handler_for($endpoint, (string)$event->type);
        if ($handler === null) {
            $this->events->finish($id, event_store::STATUS_IGNORED);
            return 200;
        }

        $transaction = $DB->start_delegated_transaction();
        try {
            $status = $handler->handle($event);
            $transaction->allow_commit();
        } catch (\Throwable $e) {
            try {
                $transaction->rollback($e);
            } catch (\Throwable $rethrown) {
                // Rollback always rethrows the original exception.
                unset($rethrown);
            }
            $this->events->finish($id, event_store::STATUS_FAILED);
            debugging("local_stripeconnect: webhook event {$event->id} ({$event->type}) failed: " .
                get_class($e) . ' ' . $e->getMessage(), DEBUG_DEVELOPER);
            return 500;
        }
        $this->events->finish($id, $status);
        return 200;
    }

    /**
     * Handler for an event type on an endpoint.
     *
     * @param string $endpoint platform or connect.
     * @param string $type Event type.
     * @return event_handler|null
     */
    private function handler_for(string $endpoint, string $type): ?event_handler {
        if ($endpoint === webhook_repository::ENDPOINT_CONNECT) {
            return in_array($type, connect_handler::TYPES, true) ? $this->connect : null;
        }
        if (in_array($type, checkout_session_handler::TYPES, true)) {
            return $this->checkout;
        }
        if (in_array($type, charge_handler::TYPES, true)) {
            return $this->charges;
        }
        return null;
    }
}
