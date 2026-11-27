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
use Stripe\Exception\ApiErrorException;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/payment/gateway/stripe/.extlib/stripe-php/init.php');

/**
 * Reads balances and pays out the money of Express accounts (manual payout schedule).
 *
 * Used by local_marketplace to release a provider's money after the due date (#2649).
 *
 * @package    local_stripeconnect
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class payout_service {
    /** @var string Currency of balances and payouts (EUR only in the MVP). */
    public const CURRENCY = 'EUR';

    /** @var string Metadata key holding the payout row id of local_marketplace. */
    public const METADATA_PAYOUTROWID = 'payoutrowid';

    /**
     * Constructor.
     *
     * @param client_provider $clients Stripe clients per payment account.
     */
    public function __construct(
        /** @var client_provider Stripe clients per payment account. */
        private readonly client_provider $clients
    ) {
    }

    /**
     * Reads the EUR balance of an Express account.
     *
     * @param string $account Express account (acct_...).
     * @return balance
     * @throws moodle_exception If Stripe cannot be reached or refuses the request.
     */
    public function get_balance(string $account): balance {
        try {
            $client = $this->clients->get_client_for_expressaccount($account);
            $stripebalance = $client->balance->retrieve(null, ['stripe_account' => $account]);
        } catch (ApiErrorException $e) {
            throw new moodle_exception('error_stripeapi', 'local_stripeconnect', '', null, $e->getMessage());
        }
        return new balance(
            self::sum($stripebalance->available ?? []),
            self::sum($stripebalance->pending ?? []),
            self::CURRENCY
        );
    }

    /**
     * Pays out an amount of the available balance to the provider's bank account.
     *
     * @param string $account Express account (acct_...).
     * @param int $amount Amount in cents.
     * @param string $idempotencykey Key of the caller.
     * @param array<string, string> $metadata Stored on the payout; use METADATA_PAYOUTROWID for the payout row id.
     * @return api_result Id of the payout; failed with Stripe's code, e.g. balance_insufficient.
     * @throws \coding_exception For invalid arguments.
     */
    public function create_payout(string $account, int $amount, string $idempotencykey, array $metadata): api_result {
        if ($amount <= 0) {
            throw new \coding_exception("Invalid payout amount {$amount}.");
        }
        if ($idempotencykey === '') {
            throw new \coding_exception('The idempotency key must not be empty.');
        }
        try {
            $payout = $this->clients->get_client_for_expressaccount($account)->payouts->create(
                [
                    'amount' => $amount,
                    'currency' => strtolower(self::CURRENCY),
                    'metadata' => array_map('strval', $metadata),
                ],
                ['stripe_account' => $account, 'idempotency_key' => $idempotencykey]
            );
        } catch (ApiErrorException $e) {
            return api_result::from_exception($e);
        }
        return new api_result(api_result::STATUS_OK, (string)$payout->id);
    }

    /**
     * Lists the payouts of an Express account, including those Stripe created itself.
     *
     * @param string $account Express account (acct_...).
     * @param int $since Unix timestamp; payouts created at or after it.
     * @return payout[] Newest first.
     * @throws moodle_exception If Stripe cannot be reached or refuses the request.
     */
    public function get_payouts(string $account, int $since): array {
        $payouts = [];
        try {
            $list = $this->clients->get_client_for_expressaccount($account)->payouts->all(
                ['created' => ['gte' => $since], 'limit' => 100],
                ['stripe_account' => $account]
            );
            foreach ($list->autoPagingIterator() as $item) {
                $payouts[] = new payout(
                    (string)$item->id,
                    (int)$item->amount,
                    strtoupper((string)$item->currency),
                    (string)$item->status,
                    (int)$item->arrival_date,
                    (bool)($item->automatic ?? false),
                    isset($item->metadata[self::METADATA_PAYOUTROWID]) ? (string)$item->metadata[self::METADATA_PAYOUTROWID] : null,
                    isset($item->failure_code) ? (string)$item->failure_code : null
                );
            }
        } catch (ApiErrorException $e) {
            throw new moodle_exception('error_stripeapi', 'local_stripeconnect', '', null, $e->getMessage());
        }
        return $payouts;
    }

    /**
     * Sums the amounts of a Stripe balance list in the payout currency.
     *
     * @param iterable $amounts Entries with amount and currency.
     * @return int
     */
    private static function sum(iterable $amounts): int {
        $sum = 0;
        foreach ($amounts as $entry) {
            if (strtoupper((string)$entry->currency) === self::CURRENCY) {
                $sum += (int)$entry->amount;
            }
        }
        return $sum;
    }
}
