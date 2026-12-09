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

/**
 * Tests for the hooks local_stripeconnect offers to other plugins.
 *
 * @package    local_stripeconnect
 * @category   test
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

declare(strict_types=1);

namespace local_stripeconnect\hook;

use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Tests for application_fee, refund_application_fee and excluded_payment_methods.
 */
#[CoversClass(application_fee::class)]
#[CoversClass(refund_application_fee::class)]
#[CoversClass(excluded_payment_methods::class)]
final class hooks_test extends \advanced_testcase {
    /**
     * The application fee hook carries the payment context and has no fee until a callback sets one.
     */
    public function test_application_fee_context_and_default(): void {
        $hook = new application_fee(7, 'local_shopping_cart', 'main', '1234', 100.0, 'EUR');

        $this->assertSame(7, $hook->paymentaccountid);
        $this->assertSame('local_shopping_cart', $hook->component);
        $this->assertSame('main', $hook->paymentarea);
        $this->assertSame('1234', $hook->itemid);
        $this->assertSame(100.0, $hook->amount);
        $this->assertSame('EUR', $hook->currency);
        $this->assertFalse($hook->has_fee());
        $this->assertNull($hook->get_fee());
    }

    /**
     * A callback sets the fee in cents; zero is a valid answer.
     */
    public function test_application_fee_set_fee(): void {
        $hook = new application_fee(7, 'local_shopping_cart', 'main', '1234', 100.0, 'EUR');

        $hook->set_fee(749);
        $this->assertTrue($hook->has_fee());
        $this->assertSame(749, $hook->get_fee());

        $hook->set_fee(0);
        $this->assertTrue($hook->has_fee());
        $this->assertSame(0, $hook->get_fee());
    }

    /**
     * Negative fees and fees above the charged amount are refused.
     */
    public function test_application_fee_rejects_invalid_fee(): void {
        $hook = new application_fee(7, 'local_shopping_cart', 'main', '1234', 100.0, 'EUR');

        foreach ([-1, 10001] as $invalid) {
            try {
                $hook->set_fee($invalid);
                $this->fail('Fee ' . $invalid . ' must be refused.');
            } catch (\coding_exception $e) {
                $this->assertStringContainsString('fee', $e->getMessage());
            }
        }
        $this->assertFalse($hook->has_fee());

        // The full amount (in cents) is still allowed.
        $hook->set_fee(10000);
        $this->assertSame(10000, $hook->get_fee());
    }

    /**
     * The refund hook defaults to keeping the application fee; the answer is an amount, never negative.
     */
    public function test_refund_application_fee_default_and_set(): void {
        $hook = new refund_application_fee(7, '1234', 4000, 120);

        $this->assertSame(7, $hook->paymentaccountid);
        $this->assertSame('1234', $hook->identifier);
        $this->assertSame(4000, $hook->refundamount);
        $this->assertSame(120, $hook->feerefunded);
        $this->assertSame(0, $hook->get_amount());

        $hook->set_amount(300);
        $this->assertSame(300, $hook->get_amount());

        $hook->set_amount(-5);
        $this->assertSame(0, $hook->get_amount());
    }

    /**
     * Excluded payment methods are collected without duplicates, in the order they were added.
     */
    public function test_excluded_payment_methods_collects_unique_types(): void {
        $hook = new excluded_payment_methods(7, 'local_shopping_cart', 'main', '1234');

        $this->assertSame(7, $hook->paymentaccountid);
        $this->assertSame('local_shopping_cart', $hook->component);
        $this->assertSame('main', $hook->paymentarea);
        $this->assertSame('1234', $hook->itemid);
        $this->assertSame([], $hook->get_excluded());

        $hook->exclude('paypal');
        $hook->exclude('klarna');
        $hook->exclude('paypal');

        $this->assertSame(['paypal', 'klarna'], $hook->get_excluded());
    }

    /**
     * Payment method types must look like Stripe payment method types.
     */
    public function test_excluded_payment_methods_rejects_invalid_type(): void {
        $hook = new excluded_payment_methods(7, 'local_shopping_cart', 'main', '1234');

        $this->expectException(\coding_exception::class);
        $hook->exclude('PayPal via Stripe');
    }

    /**
     * Callbacks registered through the hook manager can answer the hooks.
     */
    public function test_hooks_can_be_answered_by_callbacks(): void {
        $this->redirectHook(application_fee::class, static fn(application_fee $hook) => $hook->set_fee(329));
        $this->redirectHook(refund_application_fee::class, static fn(refund_application_fee $hook) => $hook->set_amount(250));
        $this->redirectHook(excluded_payment_methods::class, static fn(excluded_payment_methods $hook) => $hook->exclude('paypal'));
        $manager = \core\di::get(\core\hook\manager::class);

        $fee = $manager->dispatch(new application_fee(7, 'local_shopping_cart', 'main', '1234', 100.0, 'EUR'));
        $refund = $manager->dispatch(new refund_application_fee(7, '1234', 4000));
        $excluded = $manager->dispatch(new excluded_payment_methods(7, 'local_shopping_cart', 'main', '1234'));

        $this->assertSame(329, $fee->get_fee());
        $this->assertSame(250, $refund->get_amount());
        $this->assertSame(['paypal'], $excluded->get_excluded());
    }
}
