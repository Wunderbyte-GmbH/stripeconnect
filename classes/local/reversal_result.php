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
 * Result of transfer_reverser::reverse_transfer(); amount in cents.
 *
 * @package    local_stripeconnect
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class reversal_result {
    /** @var string Amount pulled back from the connected account. */
    public const STATUS_OK = 'ok';
    /** @var string Stripe refused the reversal (see errorcode, e.g. balance_insufficient). */
    public const STATUS_FAILED = 'failed';

    /**
     * Constructor.
     *
     * @param string $status STATUS_OK or STATUS_FAILED.
     * @param string|null $reversalid Stripe transfer reversal id (trr_...).
     * @param int $amount Reversed amount.
     * @param string|null $error Stripe error message.
     * @param string|null $errorcode Stripe error code.
     * @param bool $uncertain Failed without clear answer (network, Stripe outage): the reversal may exist at Stripe, so
     *     the caller has to repeat it with the same idempotency key and amount.
     */
    public function __construct(
        /** @var string STATUS_OK or STATUS_FAILED. */
        public readonly string $status,
        /** @var string|null Stripe transfer reversal id. */
        public readonly ?string $reversalid = null,
        /** @var int Reversed amount. */
        public readonly int $amount = 0,
        /** @var string|null Stripe error message. */
        public readonly ?string $error = null,
        /** @var string|null Stripe error code. */
        public readonly ?string $errorcode = null,
        /** @var bool Failed without clear answer; the reversal may exist at Stripe. */
        public readonly bool $uncertain = false
    ) {
    }
}
