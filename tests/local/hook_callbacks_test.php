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
 * Tests for the hook callbacks of local_stripeconnect.
 *
 * @package    local_stripeconnect
 * @category   test
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

declare(strict_types=1);

namespace local_stripeconnect\local;

use local_stripeconnect\hook\application_fee;
use paygw_stripe\hook\checkout_session_params;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Tests for hook_callbacks.
 */
#[CoversClass(hook_callbacks::class)]
final class hook_callbacks_test extends \advanced_testcase {
    /**
     * local_stripeconnect is registered for the paygw_stripe hook.
     */
    public function test_callback_is_registered(): void {
        $callbacks = \core\di::get(\core\hook\manager::class)->get_callbacks_for_hook(checkout_session_params::class);

        $components = array_column($callbacks, 'component');
        $this->assertContains('local_stripeconnect', $components);
    }

    /**
     * Dispatching the paygw_stripe hook runs the Connect checkout for an Express payment account.
     */
    public function test_dispatch_applies_connect_parameters(): void {
        $this->resetAfterTest();
        /** @var \core_payment_generator $generator */
        $generator = $this->getDataGenerator()->get_plugin_generator('core_payment');
        $paymentaccountid = (int)$generator->create_payment_account(['gateways' => 'stripe'])->get('id');
        $settings = account_settings::load($paymentaccountid);
        $settings->set_expressaccount('acct_1Provider');
        $settings->set_mode(account_settings::MODE_EXPRESS);

        $reader = $this->createMock(connected_account_reader::class);
        $reader->method('read')->willReturn(new connected_account('acct_1Provider', true, 'Yoga Anna'));
        $clients = $this->createMock(client_provider::class);
        $clients->method('is_livemode')->willReturn(false);
        \core\di::set(connected_account_reader::class, $reader);
        \core\di::set(client_provider::class, $clients);
        $this->redirectHook(application_fee::class, static fn(application_fee $hook) => $hook->set_fee(749));

        $hook = new checkout_session_params($paymentaccountid, 'local_shopping_cart', 'main', '1234', 100.0, 'EUR', [
            'mode' => 'payment',
            'payment_intent_data' => ['metadata' => ['itemid' => '1234']],
        ]);
        \core\di::get(\core\hook\manager::class)->dispatch($hook);

        $intent = $hook->get_params()['payment_intent_data'];
        $this->assertSame(['destination' => 'acct_1Provider'], $intent['transfer_data']);
        $this->assertSame(749, $intent['application_fee_amount']);
    }

    /**
     * Payment accounts without Connect settings keep the upstream behaviour.
     */
    public function test_dispatch_without_connect_settings_changes_nothing(): void {
        $this->resetAfterTest();
        /** @var \core_payment_generator $generator */
        $generator = $this->getDataGenerator()->get_plugin_generator('core_payment');
        $paymentaccountid = (int)$generator->create_payment_account(['gateways' => 'stripe'])->get('id');
        $params = ['mode' => 'payment', 'payment_intent_data' => ['metadata' => ['itemid' => '1234']]];

        $hook = new checkout_session_params($paymentaccountid, 'local_shopping_cart', 'main', '1234', 100.0, 'EUR', $params);
        \core\di::get(\core\hook\manager::class)->dispatch($hook);

        $this->assertSame($params, $hook->get_params());
    }
}
