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
 * What local_stripeconnect needs to know about a connected account at checkout.
 *
 * @package    local_stripeconnect
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class connected_account {
    /**
     * Constructor.
     *
     * @param string $id Stripe account id (acct_...).
     * @param bool $transfersactive Whether the stripe_transfers capability is active.
     * @param string|null $displayname Display name of the account, if set.
     */
    public function __construct(
        /** @var string Stripe account id (acct_...). */
        public readonly string $id,
        /** @var bool Whether the stripe_transfers capability is active. */
        public readonly bool $transfersactive,
        /** @var string|null Display name of the account, if set. */
        public readonly ?string $displayname
    ) {
    }
}
