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
 * Collects Stripe payment method types that must not be offered for a Stripe Connect Express checkout.
 *
 * @package    local_stripeconnect
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\core\attribute\label('Collects Stripe payment method types that must not be offered for a Stripe Connect Express checkout.')]
#[\core\attribute\tags('payment')]
final class excluded_payment_methods {
    /** @var string[] Excluded Stripe payment method types, unique, in the order they were added. */
    private array $excluded = [];

    /**
     * Constructor.
     *
     * @param int $paymentaccountid Payment account id of the checkout.
     * @param string $component Component of the payable.
     * @param string $paymentarea Payment area of the payable.
     * @param string $itemid Item id of the payable (cart identifier for local_shopping_cart).
     */
    public function __construct(
        /** @var int Payment account id of the checkout. */
        public readonly int $paymentaccountid,
        /** @var string Component of the payable. */
        public readonly string $component,
        /** @var string Payment area of the payable. */
        public readonly string $paymentarea,
        /** @var string Item id of the payable. */
        public readonly string $itemid
    ) {
    }

    /**
     * Excludes a Stripe payment method type, e.g. "paypal".
     *
     * @param string $type Stripe payment method type.
     * @throws \coding_exception If the type does not look like a Stripe payment method type.
     */
    public function exclude(string $type): void {
        if (!preg_match('/^[a-z0-9_]+$/', $type)) {
            throw new \coding_exception("Invalid Stripe payment method type '{$type}'.");
        }
        if (!in_array($type, $this->excluded, true)) {
            $this->excluded[] = $type;
        }
    }

    /**
     * Returns the excluded Stripe payment method types.
     *
     * @return string[]
     */
    public function get_excluded(): array {
        return $this->excluded;
    }
}
