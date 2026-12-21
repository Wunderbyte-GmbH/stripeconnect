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

use local_stripeconnect\event\charge_refunded;
use local_stripeconnect\event\dispute_closed;
use local_stripeconnect\event\dispute_created;
use local_stripeconnect\event\refund_updated;
use local_stripeconnect\local\client_provider;
use local_stripeconnect\local\event_store;
use local_stripeconnect\local\payment_repository;
use local_stripeconnect\local\refund_repository;
use local_stripeconnect\local\refund_service;
use stdClass;
use Stripe\Event;
use Stripe\StripeObject;

/**
 * Handles refunds and disputes of Connect payments (platform endpoint) and fires the Moodle events.
 *
 * The payment row is found by the PaymentIntent. The Moodle event is fired whenever Stripe moved money,
 * even if the row status cannot follow (e.g. a dispute on a refunded payment).
 *
 * @package    local_stripeconnect
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class charge_handler implements event_handler {
    /** @var string[] Event types handled here. */
    public const TYPES = ['charge.refunded', 'refund.updated', 'charge.dispute.created', 'charge.dispute.closed'];

    /**
     * Constructor.
     *
     * @param payment_repository $payments Payment rows.
     * @param refund_repository $refunds Refund rows.
     * @param client_provider $clients Stripe clients per payment account.
     */
    public function __construct(
        /** @var payment_repository Payment rows. */
        private readonly payment_repository $payments,
        /** @var refund_repository Refund rows. */
        private readonly refund_repository $refunds,
        /** @var client_provider Stripe clients per payment account. */
        private readonly client_provider $clients
    ) {
    }

    /**
     * Handles a refund or dispute event.
     *
     * @param Event $event Verified Stripe event.
     * @return string event_store::STATUS_PROCESSED or event_store::STATUS_IGNORED.
     * @throws \moodle_exception If the event arrived before the payment was completed (Stripe retries).
     */
    public function handle(Event $event): string {
        if (!in_array($event->type, self::TYPES, true)) {
            return event_store::STATUS_IGNORED;
        }
        if ($event->type === 'refund.updated') {
            return $this->refund_updated($event);
        }
        $object = $event->data->object;
        $paymentintentid = self::id_of($object->payment_intent ?? null);
        $row = $paymentintentid === null ? null : $this->payments->find_by_paymentintent($paymentintentid);
        if ($row === null || (bool)$row->livemode !== (bool)$event->livemode) {
            return event_store::STATUS_IGNORED;
        }
        if ($row->status === payment_repository::STATUS_OPEN) {
            throw new \moodle_exception('error_webhookoutoforder', 'local_stripeconnect', '', "{$event->type} {$event->id}");
        }

        $chargeid = $event->type === 'charge.refunded' ? (string)$object->id : (string)self::id_of($object->charge ?? null);
        $this->payments->record_stripe_ids((int)$row->id, ['chargeid' => $chargeid]);
        $other = $this->payment_other($row, $event, $chargeid);

        switch ($event->type) {
            case 'charge.refunded':
                $status = self::status_of_charge($object);
                if ($status !== payment_repository::STATUS_SUCCEEDED) {
                    $this->payments->change_status((int)$row->id, $status);
                }
                $this->trigger(charge_refunded::class, $row, $other + [
                    'amount' => (int)$object->amount,
                    'amountrefunded' => (int)$object->amount_refunded,
                    'fullyrefunded' => (bool)$object->refunded,
                ]);
                break;

            case 'charge.dispute.created':
                $this->payments->change_status((int)$row->id, payment_repository::STATUS_DISPUTED);
                $this->trigger(dispute_created::class, $row, $other + [
                    'disputeid' => (string)$object->id,
                    'amount' => (int)$object->amount,
                    'reason' => (string)$object->reason,
                    'status' => (string)$object->status,
                    'duedate' => (int)($object->evidence_details->due_by ?? 0),
                ]);
                break;

            case 'charge.dispute.closed':
                if (in_array($object->status, ['won', 'warning_closed'], true)) {
                    $charge = $this->clients->get_client((int)$row->paymentaccountid)->charges->retrieve($chargeid);
                    $this->payments->change_status((int)$row->id, self::status_of_charge($charge));
                }
                $this->trigger(dispute_closed::class, $row, $other + [
                    'disputeid' => (string)$object->id,
                    'amount' => (int)$object->amount,
                    'status' => (string)$object->status,
                    'fee' => self::dispute_fee($object),
                ]);
                break;
        }
        return event_store::STATUS_PROCESSED;
    }

    /**
     * Updates the status of a refund created by local_stripeconnect and fires refund_updated on a change.
     *
     * Refunds created elsewhere (e.g. in the Stripe dashboard) are ignored.
     *
     * @param Event $event refund.updated event.
     * @return string event_store::STATUS_PROCESSED or event_store::STATUS_IGNORED.
     */
    private function refund_updated(Event $event): string {
        $refund = $event->data->object;
        $row = $this->refunds->find_by_refundid((string)$refund->id);
        if ($row === null || (bool)$row->livemode !== (bool)$event->livemode) {
            return event_store::STATUS_IGNORED;
        }
        $status = refund_service::map_status((string)$refund->status);
        $failurereason = isset($refund->failure_reason) ? (string)$refund->failure_reason : null;
        if ($this->refunds->update_status((int)$row->id, $status, $failurereason)) {
            refund_updated::create([
                'context' => \context_system::instance(),
                'objectid' => (int)$row->id,
                'other' => [
                    'stripeeventid' => (string)$event->id,
                    'paymentaccountid' => (int)$row->paymentaccountid,
                    'component' => $row->component,
                    'paymentarea' => $row->paymentarea,
                    'itemid' => $row->itemid,
                    'refundid' => $row->refundid,
                    'chargeid' => $row->chargeid,
                    'amount' => (int)$row->amount,
                    'currency' => $row->currency,
                    'status' => $status,
                    'failurereason' => $failurereason,
                ],
            ])->trigger();
        }
        return event_store::STATUS_PROCESSED;
    }

    /**
     * Fees Stripe kept for a dispute: the sum over its balance transactions (a won dispute returns some of them).
     *
     * @param StripeObject $dispute
     * @return int Cents, never negative.
     */
    private static function dispute_fee(StripeObject $dispute): int {
        $fee = 0;
        foreach ($dispute->balance_transactions ?? [] as $transaction) {
            if ($transaction instanceof StripeObject) {
                $fee += (int)($transaction->fee ?? 0);
            }
        }
        return max(0, $fee);
    }

    /**
     * Payment status that matches the refunds of a charge.
     *
     * @param StripeObject $charge Stripe charge.
     * @return string
     */
    private static function status_of_charge(StripeObject $charge): string {
        if ($charge->refunded) {
            return payment_repository::STATUS_REFUNDED;
        }
        return (int)$charge->amount_refunded > 0
            ? payment_repository::STATUS_PARTIALLY_REFUNDED
            : payment_repository::STATUS_SUCCEEDED;
    }

    /**
     * Payment keys of the Moodle events (see payment_event).
     *
     * @param stdClass $row Payment row.
     * @param Event $event Stripe event.
     * @param string $chargeid Stripe charge.
     * @return array
     */
    private function payment_other(stdClass $row, Event $event, string $chargeid): array {
        return [
            'stripeeventid' => (string)$event->id,
            'paymentaccountid' => (int)$row->paymentaccountid,
            'component' => $row->component,
            'paymentarea' => $row->paymentarea,
            'itemid' => $row->itemid,
            'connectedaccount' => $row->connectedaccount,
            'chargeid' => $chargeid,
            'currency' => $row->currency,
        ];
    }

    /**
     * Fires a payment event.
     *
     * @param string $class Event class (subclass of payment_event).
     * @param stdClass $row Payment row.
     * @param array $other Event data.
     */
    private function trigger(string $class, stdClass $row, array $other): void {
        $class::create(['context' => \context_system::instance(), 'objectid' => (int)$row->id, 'other' => $other])->trigger();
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
