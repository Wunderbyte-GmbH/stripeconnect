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
 * A payout from a connected account to its bank account, as Stripe reports it.
 *
 * @package    local_stripeconnect
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class payout {
    /**
     * Constructor.
     *
     * @param string $id Stripe payout id (po_...).
     * @param int $amount Amount in cents.
     * @param string $currency ISO currency code, upper case.
     * @param string $status Stripe status: paid, pending, in_transit, canceled or failed.
     * @param int $arrivaldate Expected arrival at the bank (Unix timestamp).
     * @param bool $automatic Whether Stripe created the payout itself (e.g. after the 90-day limit).
     * @param string|null $payoutrowid Payout row id of local_marketplace from the metadata.
     * @param string|null $failurecode Stripe failure code of a failed payout.
     */
    public function __construct(
        /** @var string Stripe payout id. */
        public readonly string $id,
        /** @var int Amount in cents. */
        public readonly int $amount,
        /** @var string ISO currency code. */
        public readonly string $currency,
        /** @var string Stripe status. */
        public readonly string $status,
        /** @var int Expected arrival at the bank. */
        public readonly int $arrivaldate,
        /** @var bool Whether Stripe created the payout itself. */
        public readonly bool $automatic,
        /** @var string|null Payout row id of local_marketplace. */
        public readonly ?string $payoutrowid,
        /** @var string|null Stripe failure code. */
        public readonly ?string $failurecode
    ) {
    }
}
