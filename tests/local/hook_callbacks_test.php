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

use local_shopping_cart\hook\gateway_refund;
use local_stripeconnect\hook\application_fee;
use local_stripeconnect\tests\fake_stripe_http_client;
use paygw_stripe\stripe_helper;
use Stripe\StripeClient;
use paygw_stripe\hook\checkout_session_params;
use PHPUnit\Framework\Attributes\CoversClass;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/local/stripeconnect/tests/fixtures/fake_stripe_http_client.php');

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

    /**
     * A cart refund of a Stripe Express payment is made through refund_service and answered with its outcome (#2637).
     */
    public function test_gateway_refund_through_stripe(): void {
        $this->resetAfterTest();
        $http = new fake_stripe_http_client();
        $http->install();
        try {
            $payments = new payment_repository();
            $id = $payments->create_open(
                7,
                'local_shopping_cart',
                'main',
                '5001',
                account_settings::MODE_EXPRESS,
                'acct_1',
                2500,
                'EUR',
                300,
                false
            );
            $payments->record_stripe_ids($id, ['chargeid' => 'ch_1', 'applicationfeeid' => 'fee_1']);
            $payments->change_status($id, payment_repository::STATUS_SUCCEEDED);
            $clients = $this->createMock(client_provider::class);
            $clients->method('get_client')->willReturn(new StripeClient([
                'api_key' => 'sk_test_fake',
                'stripe_version' => stripe_helper::$apiversion,
            ]));
            $clients->method('is_livemode')->willReturn(false);
            \core\di::set(client_provider::class, $clients);
            $http->respond('POST', '/v1/refunds', [
                'id' => 're_1', 'object' => 'refund', 'amount' => 2000, 'currency' => 'eur', 'status' => 'pending',
                'charge' => ['id' => 'ch_1', 'object' => 'charge', 'application_fee' => null],
            ]);

            $hook = new gateway_refund(7, 'local_shopping_cart', 'main', 5001, 2000, 'EUR', 'cancellation', 'key-1');
            \core\di::get(\core\hook\manager::class)->dispatch($hook);

            $this->assertSame(gateway_refund::STATUS_PENDING, $hook->get_status());
            $this->assertSame('re_1', $hook->get_refundid());
            $request = $http->requests_to('POST', '/v1/refunds')[0];
            $this->assertSame(2000, $request['params']['amount']);
            $this->assertContains('Idempotency-Key: key-1', $request['headers']);
        } finally {
            $http->uninstall();
        }
    }

    /**
     * A disputed payment blocks the cancellation of its cart purchase; others are left alone (#2651).
     */
    public function test_purchase_cancellable_blocked_while_disputed(): void {
        $this->resetAfterTest();
        $payments = new payment_repository();
        $id = $payments->create_open(
            7,
            'local_shopping_cart',
            'main',
            '5002',
            account_settings::MODE_EXPRESS,
            'acct_1',
            2500,
            'EUR',
            300,
            false
        );
        $payments->change_status($id, payment_repository::STATUS_SUCCEEDED);
        $ask = function (int $accountid, int $identifier): \local_shopping_cart\hook\purchase_cancellable {
            $hook = new \local_shopping_cart\hook\purchase_cancellable($accountid, $identifier);
            \core\di::get(\core\hook\manager::class)->dispatch($hook);
            return $hook;
        };

        $this->assertFalse($ask(7, 5002)->is_blocked());

        $payments->change_status($id, payment_repository::STATUS_DISPUTED);
        $this->assertTrue($ask(7, 5002)->is_blocked());
        $this->assertTrue($ask(0, 5002)->is_blocked(), 'without known account');
        $this->assertSame(get_string('error_canceldisputed', 'local_stripeconnect'), $ask(7, 5002)->get_message());
        $this->assertFalse($ask(8, 5002)->is_blocked(), 'other payment account');
        $this->assertFalse($ask(7, 5003)->is_blocked(), 'other purchase');
    }

    /**
     * Payment accounts without Stripe keys leave the refund unanswered, so the cart has it paid back outside.
     */
    public function test_gateway_refund_unanswered_without_stripe(): void {
        $this->resetAfterTest();
        $account = \core_payment\helper::save_payment_account((object)['name' => 'Cash', 'idnumber' => '']);

        $hook = new gateway_refund((int)$account->get('id'), 'local_shopping_cart', 'main', 5001, 2000, 'EUR', 'cancellation', 'k');
        \core\di::get(\core\hook\manager::class)->dispatch($hook);

        $this->assertFalse($hook->is_answered());
    }
}
