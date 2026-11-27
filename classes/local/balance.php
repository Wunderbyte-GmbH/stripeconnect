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
 * Stripe balance of a connected account in one currency, in cents.
 *
 * @package    local_stripeconnect
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class balance {
    /**
     * Constructor.
     *
     * @param int $available Amount that can be paid out now.
     * @param int $pending Amount not yet available (settling payments).
     * @param string $currency ISO currency code, upper case.
     */
    public function __construct(
        /** @var int Amount that can be paid out now. */
        public readonly int $available,
        /** @var int Amount not yet available. */
        public readonly int $pending,
        /** @var string ISO currency code. */
        public readonly string $currency
    ) {
    }
}
