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

/**
 * Status of an Express account as Stripe reports it.
 *
 * @package    local_stripeconnect
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class account_status {
    /**
     * Constructor.
     *
     * @param string $id Stripe account id (acct_...).
     * @param bool $transfersactive Whether the account can receive transfers (needed to sell).
     * @param bool $payoutsenabled Whether payouts to the bank account are possible.
     * @param bool $payoutsmanual Whether the payout schedule is manual (payouts released by local_marketplace).
     * @param string[] $requirementsdue Descriptions of information Stripe needs now (currently or past due).
     * @param array<string, string|null> $businessdata Data Stripe collected: country, entitytype, legalname,
     *     givenname, surname, email (for DAC7 prefill).
     */
    public function __construct(
        /** @var string Stripe account id. */
        public readonly string $id,
        /** @var bool Whether the account can receive transfers. */
        public readonly bool $transfersactive,
        /** @var bool Whether payouts are possible. */
        public readonly bool $payoutsenabled,
        /** @var bool Whether the payout schedule is manual. */
        public readonly bool $payoutsmanual,
        /** @var string[] Information Stripe needs now. */
        public readonly array $requirementsdue,
        /** @var array<string, string|null> Business data Stripe collected. */
        public readonly array $businessdata
    ) {
    }
}
