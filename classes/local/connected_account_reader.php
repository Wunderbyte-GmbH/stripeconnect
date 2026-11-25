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

/**
 * Reads the checkout-relevant state of a connected account from Stripe (Accounts v2).
 *
 * Not final, so the checkout can receive a mocked reader in tests.
 *
 * @package    local_stripeconnect
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class connected_account_reader {
    /**
     * Constructor.
     *
     * @param client_provider $clients Provides the Stripe client of a payment account.
     */
    public function __construct(
        /** @var client_provider Provides the Stripe client of a payment account. */
        private readonly client_provider $clients
    ) {
    }

    /**
     * Reads a connected account with its recipient configuration.
     *
     * @param int $paymentaccountid Payment account whose platform keys are used.
     * @param string $accountid Connected account id (acct_...).
     * @return connected_account
     * @throws moodle_exception If Stripe cannot be reached or refuses the request.
     */
    public function read(int $paymentaccountid, string $accountid): connected_account {
        try {
            $account = $this->clients->get_client($paymentaccountid)->v2->core->accounts->retrieve(
                $accountid,
                ['include' => ['configuration.recipient']]
            );
        } catch (ApiErrorException $e) {
            throw new moodle_exception(
                'error_connectedaccountunavailable',
                'local_stripeconnect',
                '',
                $accountid,
                $e->getMessage()
            );
        }

        $status = $account->configuration->recipient->capabilities->stripe_balance->stripe_transfers->status ?? null;
        $displayname = $account->display_name ?? null;

        return new connected_account(
            (string)$account->id,
            $status === 'active',
            $displayname === null || $displayname === '' ? null : (string)$displayname
        );
    }
}
