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

use local_stripeconnect\local\client_provider;
use local_stripeconnect\local\event_store;
use local_stripeconnect\local\payment_repository;
use stdClass;
use Stripe\Event;
use Stripe\StripeObject;

/**
 * Completes the payment rows from checkout.session.* events of the platform endpoint.
 *
 * The row is found by the metadata stripeconnect_paymentid that checkout_params put on the session.
 * Checkouts without it (other plugins, platform mode) are ignored.
 *
 * @package    local_stripeconnect
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class checkout_session_handler implements event_handler {
    /** @var string[] Event types handled here. */
    public const TYPES = [
        'checkout.session.completed',
        'checkout.session.async_payment_succeeded',
        'checkout.session.async_payment_failed',
        'checkout.session.expired',
    ];

    /**
     * Constructor.
     *
     * @param payment_repository $payments Payment rows.
     * @param client_provider $clients Stripe clients per payment account.
     */
    public function __construct(
        /** @var payment_repository Payment rows. */
        private readonly payment_repository $payments,
        /** @var client_provider Stripe clients per payment account. */
        private readonly client_provider $clients
    ) {
    }

    /**
     * Handles a checkout.session.* event.
     *
     * @param Event $event Verified Stripe event.
     * @return string event_store::STATUS_PROCESSED or event_store::STATUS_IGNORED.
     */
    public function handle(Event $event): string {
        if (!in_array($event->type, self::TYPES, true)) {
            return event_store::STATUS_IGNORED;
        }
        $session = $event->data->object;
        $row = $this->find_payment($session, (bool)$event->livemode);
        if ($row === null) {
            return event_store::STATUS_IGNORED;
        }

        $ids = [
            'checkoutsessionid' => (string)$session->id,
            'paymentintentid' => self::id_of($session->payment_intent ?? null),
        ];
        $status = self::target_status($event->type, (string)($session->payment_status ?? ''));
        if ($status === payment_repository::STATUS_SUCCEEDED && $ids['paymentintentid'] !== null) {
            $ids += $this->charge_ids((int)$row->paymentaccountid, $ids['paymentintentid']);
        }

        $this->payments->record_stripe_ids((int)$row->id, $ids);
        if ($status === null) {
            return event_store::STATUS_PROCESSED;
        }
        return $this->payments->change_status((int)$row->id, $status)
            ? event_store::STATUS_PROCESSED
            : event_store::STATUS_IGNORED;
    }

    /**
     * Finds the payment row of a session; only if metadata, payment account and mode match.
     *
     * @param StripeObject $session Checkout Session.
     * @param bool $livemode Mode of the event.
     * @return stdClass|null
     */
    private function find_payment(StripeObject $session, bool $livemode): ?stdClass {
        $metadata = $session->metadata ?? null;
        $paymentid = (string)($metadata->stripeconnect_paymentid ?? '');
        if (!ctype_digit($paymentid)) {
            return null;
        }
        $row = $this->payments->get((int)$paymentid);
        if (
            $row === null
            || (int)$row->paymentaccountid !== (int)($metadata->paymentaccountid ?? 0)
            || (bool)$row->livemode !== $livemode
        ) {
            return null;
        }
        return $row;
    }

    /**
     * Status the event leads to; null keeps the row open (completed, payment still pending).
     *
     * @param string $type Event type.
     * @param string $paymentstatus Session payment_status: paid, unpaid or no_payment_required.
     * @return string|null
     */
    private static function target_status(string $type, string $paymentstatus): ?string {
        return match ($type) {
            'checkout.session.async_payment_failed' => payment_repository::STATUS_FAILED,
            'checkout.session.expired' => payment_repository::STATUS_EXPIRED,
            default => $paymentstatus === 'unpaid' ? null : payment_repository::STATUS_SUCCEEDED,
        };
    }

    /**
     * Reads charge, transfer and application fee of a paid PaymentIntent.
     *
     * @param int $paymentaccountid Payment account whose keys are used.
     * @param string $paymentintentid PaymentIntent (pi_...).
     * @return array<string, string|null>
     */
    private function charge_ids(int $paymentaccountid, string $paymentintentid): array {
        $intent = $this->clients->get_client($paymentaccountid)->paymentIntents->retrieve(
            $paymentintentid,
            ['expand' => ['latest_charge']]
        );
        $charge = $intent->latest_charge ?? null;
        if (!$charge instanceof StripeObject) {
            return [];
        }
        return [
            'chargeid' => self::id_of($charge),
            'transferid' => self::id_of($charge->transfer ?? null),
            'applicationfeeid' => self::id_of($charge->application_fee ?? null),
        ];
    }

    /**
     * Id of an expandable Stripe field (id string or expanded object).
     *
     * @param mixed $value
     * @return string|null
     */
    private static function id_of($value): ?string {
        if ($value instanceof StripeObject) {
            return $value->id ?? null;
        }
        return is_string($value) && $value !== '' ? $value : null;
    }
}
