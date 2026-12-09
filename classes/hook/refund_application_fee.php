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
 * Asks how much of the application fee a refund of a Stripe Connect Express payment returns to the provider.
 *
 * The answer is an amount in cents (#2631, plan decisions #2661): usually the plan-fee part of the refunded share,
 * while the payment processing part stays with the platform. Without an answer the platform keeps the whole fee.
 * The answer is capped at the fee not refunded yet.
 *
 * @package    local_stripeconnect
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\core\attribute\label('Asks how much of the application fee a refund of a Stripe Connect Express payment returns.')]
#[\core\attribute\tags('payment')]
final class refund_application_fee {
    /** @var int Application fee to refund in cents. */
    private int $amount = 0;

    /**
     * Constructor.
     *
     * @param int $paymentaccountid Payment account id of the payment.
     * @param string $identifier Item id of the payment (cart identifier for local_shopping_cart).
     * @param int $refundamount Amount refunded to the customer with this refund, in cents.
     * @param int $feerefunded Application fee already refunded (or being refunded) for the payment, in cents.
     */
    public function __construct(
        /** @var int Payment account id of the payment. */
        public readonly int $paymentaccountid,
        /** @var string Item id of the payment. */
        public readonly string $identifier,
        /** @var int Amount refunded to the customer with this refund, in cents. */
        public readonly int $refundamount = 0,
        /** @var int Application fee already refunded for the payment, in cents. */
        public readonly int $feerefunded = 0
    ) {
    }

    /**
     * Sets the application fee to refund.
     *
     * @param int $amount Cents; negative values count as 0.
     */
    public function set_amount(int $amount): void {
        $this->amount = max(0, $amount);
    }

    /**
     * Application fee to refund in cents.
     *
     * @return int
     */
    public function get_amount(): int {
        return $this->amount;
    }
}
