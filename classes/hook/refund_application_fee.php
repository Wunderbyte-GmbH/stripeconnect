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

namespace local_stripeconnect\hook;

/**
 * Asks whether a refund of a Stripe Connect Express payment also refunds the application fee pro rata.
 *
 * Without an answer the platform keeps the fee (Stripe default).
 *
 * @package    local_stripeconnect
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\core\attribute\label('Decides whether a refund of a Stripe Connect Express payment also refunds the application fee.')]
#[\core\attribute\tags('payment')]
final class refund_application_fee {
    /** @var bool Whether the application fee is refunded pro rata. */
    private bool $refund = false;

    /**
     * Constructor.
     *
     * @param int $paymentaccountid Payment account id of the payment.
     * @param string $identifier Item id of the payment (cart identifier for local_shopping_cart).
     */
    public function __construct(
        /** @var int Payment account id of the payment. */
        public readonly int $paymentaccountid,
        /** @var string Item id of the payment. */
        public readonly string $identifier
    ) {
    }

    /**
     * Sets whether the application fee is refunded pro rata.
     *
     * @param bool $refund
     */
    public function set_refund(bool $refund): void {
        $this->refund = $refund;
    }

    /**
     * Whether the application fee is refunded pro rata.
     *
     * @return bool
     */
    public function should_refund(): bool {
        return $this->refund;
    }
}
