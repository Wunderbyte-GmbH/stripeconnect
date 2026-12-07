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
 * Tests for the Stripe client provider.
 *
 * @package    local_stripeconnect
 * @category   test
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

declare(strict_types=1);

namespace local_stripeconnect\local;

use paygw_stripe\stripe_helper;
use PHPUnit\Framework\Attributes\CoversClass;
use Stripe\StripeClient;

/**
 * Tests for client_provider.
 */
#[CoversClass(client_provider::class)]
final class client_provider_test extends \advanced_testcase {
    /**
     * Resets the database after each test.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
    }

    /**
     * The client uses the secret key of the payment account and paygw_stripe's API version.
     */
    public function test_get_client_uses_account_secret_key_and_api_version(): void {
        $paymentaccountid = $this->create_payment_account(['apikey' => 'pk_test_one', 'secretkey' => 'sk_test_one']);

        $client = (new client_provider())->get_client($paymentaccountid);

        $this->assertInstanceOf(StripeClient::class, $client);
        $this->assertSame('sk_test_one', $client->getApiKey());
        $this->assertSame(stripe_helper::$apiversion, $client->getStripeVersion());
    }

    /**
     * Each payment account gets a client with its own keys.
     */
    public function test_get_client_uses_keys_of_the_given_account(): void {
        $first = $this->create_payment_account(['apikey' => 'pk_test_first', 'secretkey' => 'sk_test_first']);
        $second = $this->create_payment_account(['apikey' => 'pk_test_second', 'secretkey' => 'sk_test_second']);
        $provider = new client_provider();

        $this->assertSame('sk_test_first', $provider->get_client($first)->getApiKey());
        $this->assertSame('sk_test_second', $provider->get_client($second)->getApiKey());
    }

    /**
     * An Express account gets a client with the keys of the payment account that holds it.
     */
    public function test_get_client_for_expressaccount(): void {
        $paymentaccountid = $this->create_payment_account(['apikey' => 'pk_test_one', 'secretkey' => 'sk_test_one']);
        account_settings::load($paymentaccountid)->set_expressaccount('acct_1Provider');

        $client = (new client_provider())->get_client_for_expressaccount('acct_1Provider');

        $this->assertSame('sk_test_one', $client->getApiKey());
    }

    /**
     * An Express account no payment account holds is refused.
     */
    public function test_get_client_for_unknown_expressaccount(): void {
        $this->expectException(\moodle_exception::class);
        $this->expectExceptionMessage(get_string('error_unknownexpressaccount', 'local_stripeconnect', 'acct_1Unknown'));

        (new client_provider())->get_client_for_expressaccount('acct_1Unknown');
    }

    /**
     * A payment account without Stripe gateway cannot provide a client.
     */
    public function test_get_client_rejects_account_without_stripe_gateway(): void {
        /** @var \core_payment_generator $generator */
        $generator = $this->getDataGenerator()->get_plugin_generator('core_payment');
        $paymentaccountid = (int)$generator->create_payment_account(['gateways' => 'paypal'])->get('id');

        $this->expect_no_stripe_gateway($paymentaccountid);
        (new client_provider())->get_client($paymentaccountid);
    }

    /**
     * A switched-off Stripe gateway still provides a client: refunds, payouts of held money and onboarding need it.
     */
    public function test_get_client_works_with_disabled_stripe_gateway(): void {
        $paymentaccountid = $this->create_payment_account(['apikey' => 'pk_test_x', 'secretkey' => 'sk_test_x'], false);

        $this->assertInstanceOf(\Stripe\StripeClient::class, (new client_provider())->get_client($paymentaccountid));
    }

    /**
     * A Stripe gateway without secret key cannot provide a client.
     */
    public function test_get_client_rejects_missing_secret_key(): void {
        $paymentaccountid = $this->create_payment_account(['apikey' => 'pk_test_x', 'secretkey' => '']);

        $this->expect_no_stripe_gateway($paymentaccountid);
        (new client_provider())->get_client($paymentaccountid);
    }

    /**
     * Live mode is derived from the secret key.
     */
    public function test_is_livemode_reads_secret_key(): void {
        $test = $this->create_payment_account(['apikey' => 'pk_test_x', 'secretkey' => 'sk_test_x']);
        $live = $this->create_payment_account(['apikey' => 'pk_live_x', 'secretkey' => 'sk_live_x']);
        $restrictedlive = $this->create_payment_account(['apikey' => 'pk_live_y', 'secretkey' => 'rk_live_y']);
        $provider = new client_provider();

        $this->assertFalse($provider->is_livemode($test));
        $this->assertTrue($provider->is_livemode($live));
        $this->assertTrue($provider->is_livemode($restrictedlive));
    }

    /**
     * Creates a payment account with a Stripe gateway and the given configuration.
     *
     * @param array $config Gateway configuration (apikey, secretkey)
     * @param bool $enabled Whether the Stripe gateway is enabled
     * @return int Payment account id
     */
    private function create_payment_account(array $config, bool $enabled = true): int {
        /** @var \core_payment_generator $generator */
        $generator = $this->getDataGenerator()->get_plugin_generator('core_payment');
        $account = $generator->create_payment_account();
        \core_payment\helper::save_payment_gateway((object)[
            'accountid' => $account->get('id'),
            'gateway' => 'stripe',
            'enabled' => $enabled ? 1 : 0,
            'config' => json_encode($config),
        ]);
        return (int)$account->get('id');
    }

    /**
     * Expects the exception for a payment account without usable Stripe gateway.
     *
     * @param int $paymentaccountid
     */
    private function expect_no_stripe_gateway(int $paymentaccountid): void {
        $this->expectException(\moodle_exception::class);
        $this->expectExceptionMessage(get_string('error_nostripegateway', 'local_stripeconnect', $paymentaccountid));
    }
}
