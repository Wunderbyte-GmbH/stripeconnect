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

use coding_exception;

/**
 * Asks for the application fee (commission) of a Stripe Connect Express checkout.
 *
 * Without an answer, or if a callback refuses, an Express checkout is refused (fail closed).
 *
 * @package    local_stripeconnect
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\core\attribute\label('Provides the application fee (commission in cents) for a Stripe Connect Express checkout.')]
#[\core\attribute\tags('payment')]
final class application_fee {
    /** @var int|null Application fee in cents, null while no callback answered. */
    private ?int $fee = null;

    /** @var string|null Why a callback refused the checkout, null if none did. */
    private ?string $refusal = null;

    /**
     * Constructor.
     *
     * @param int $paymentaccountid Payment account id of the payable.
     * @param string $component Component of the payable.
     * @param string $paymentarea Payment area of the payable.
     * @param string $itemid Item id of the payable (cart identifier for local_shopping_cart).
     * @param float $amount Amount charged to the customer.
     * @param string $currency Currency code.
     */
    public function __construct(
        /** @var int Payment account id of the payable. */
        public readonly int $paymentaccountid,
        /** @var string Component of the payable. */
        public readonly string $component,
        /** @var string Payment area of the payable. */
        public readonly string $paymentarea,
        /** @var string Item id of the payable. */
        public readonly string $itemid,
        /** @var float Amount charged to the customer. */
        public readonly float $amount,
        /** @var string Currency code. */
        public readonly string $currency
    ) {
    }

    /**
     * Sets the application fee.
     *
     * @param int $fee Fee in cents, between 0 and the charged amount
     * @throws coding_exception If the fee is negative or higher than the charged amount
     */
    public function set_fee(int $fee): void {
        $maximum = (int)round($this->amount * 100);
        if ($fee < 0 || $fee > $maximum) {
            throw new coding_exception("Invalid application fee {$fee}, allowed range is 0 to {$maximum} cents.");
        }
        $this->fee = $fee;
    }

    /**
     * Refuses the checkout, e.g. because the seller may not sell. A refusal wins over any fee.
     *
     * @param string $reason Short technical reason for the admin log (not shown to the customer).
     */
    public function refuse(string $reason): void {
        $this->refusal ??= $reason;
    }

    /**
     * Why a callback refused the checkout, or null.
     *
     * @return string|null
     */
    public function get_refusal(): ?string {
        return $this->refusal;
    }

    /**
     * Whether a callback has set a fee.
     *
     * @return bool
     */
    public function has_fee(): bool {
        return $this->fee !== null;
    }

    /**
     * Returns the fee in cents, or null if no callback answered.
     *
     * @return int|null
     */
    public function get_fee(): ?int {
        return $this->fee;
    }
}
