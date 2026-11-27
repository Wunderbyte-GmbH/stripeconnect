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

use local_stripeconnect\event\connected_account_updated;
use local_stripeconnect\event\payout_failed;
use local_stripeconnect\event\payout_paid;
use local_stripeconnect\local\account_settings;
use local_stripeconnect\local\event_store;
use Stripe\Event;

/**
 * Handles events of connected accounts (Connect endpoint) and fires the Moodle events.
 *
 * Events are routed by event.account to the payment account that holds this Express account;
 * accounts no payment account knows are ignored.
 *
 * @package    local_stripeconnect
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class connect_handler implements event_handler {
    /** @var string[] Event types handled here. */
    public const TYPES = ['account.updated', 'payout.paid', 'payout.failed'];

    /**
     * Handles an account or payout event.
     *
     * @param Event $event Verified Stripe event.
     * @return string event_store::STATUS_PROCESSED or event_store::STATUS_IGNORED.
     */
    public function handle(Event $event): string {
        $accountid = $event->account ?? null;
        if (!in_array($event->type, self::TYPES, true) || !is_string($accountid) || $accountid === '') {
            return event_store::STATUS_IGNORED;
        }
        $settings = account_settings::find_by_expressaccount($accountid);
        if ($settings === null) {
            return event_store::STATUS_IGNORED;
        }

        $object = $event->data->object;
        $other = [
            'stripeeventid' => (string)$event->id,
            'paymentaccountid' => $settings->get_paymentaccountid(),
            'connectedaccount' => $accountid,
        ];

        if ($event->type === 'account.updated') {
            $this->trigger(connected_account_updated::class, $other + [
                'transfersactive' => ($object->capabilities->transfers ?? null) === 'active',
                'payoutsenabled' => (bool)($object->payouts_enabled ?? false),
                'requirementsdue' => array_values((array)($object->requirements->currently_due ?? [])),
            ]);
            return event_store::STATUS_PROCESSED;
        }

        $payout = $other + [
            'payoutid' => (string)$object->id,
            'amount' => (int)$object->amount,
            'currency' => strtoupper((string)$object->currency),
            'arrivaldate' => (int)$object->arrival_date,
        ];
        if ($event->type === 'payout.paid') {
            $this->trigger(payout_paid::class, $payout);
        } else {
            $this->trigger(payout_failed::class, $payout + [
                'failurecode' => $object->failure_code ?? null,
                'failuremessage' => $object->failure_message ?? null,
            ]);
        }
        return event_store::STATUS_PROCESSED;
    }

    /**
     * Fires an event in the system context.
     *
     * @param string $class Event class.
     * @param array $other Event data.
     */
    private function trigger(string $class, array $other): void {
        $class::create(['context' => \context_system::instance(), 'other' => $other])->trigger();
    }
}
