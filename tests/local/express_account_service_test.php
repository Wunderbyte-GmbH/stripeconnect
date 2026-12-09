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
 * Tests for creating and reading Express accounts.
 *
 * @package    local_stripeconnect
 * @category   test
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

declare(strict_types=1);

namespace local_stripeconnect\local;

use local_stripeconnect\tests\fake_stripe_http_client;
use paygw_stripe\stripe_helper;
use PHPUnit\Framework\Attributes\CoversClass;
use Stripe\StripeClient;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/local/stripeconnect/tests/fixtures/fake_stripe_http_client.php');

/**
 * Tests for express_account_service, account_status and api_result.
 */
#[CoversClass(express_account_service::class)]
#[CoversClass(account_status::class)]
#[CoversClass(api_result::class)]
final class express_account_service_test extends \advanced_testcase {
    /** @var string Stripe path for creating accounts. */
    private const ACCOUNTS = '/v2/core/accounts';

    /** @var string Stripe path of the balance settings. */
    private const BALANCESETTINGS = '/v1/balance_settings';

    /** @var fake_stripe_http_client Fake Stripe transport. */
    private fake_stripe_http_client $http;

    /** @var int Payment account of the provider. */
    private int $paymentaccountid;

    /**
     * Installs the fake Stripe transport and creates the provider's payment account.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->http = new fake_stripe_http_client();
        $this->http->install();
        /** @var \core_payment_generator $generator */
        $generator = $this->getDataGenerator()->get_plugin_generator('core_payment');
        $this->paymentaccountid = (int)$generator->create_payment_account(['gateways' => 'stripe'])->get('id');
    }

    /**
     * Restores the Stripe transport.
     */
    protected function tearDown(): void {
        $this->http->uninstall();
        parent::tearDown();
    }

    /**
     * A new account is created as Express recipient with platform responsibilities, manual payouts and stored.
     */
    public function test_create_express_account(): void {
        $this->http->respond('POST', self::ACCOUNTS, ['id' => 'acct_1New', 'object' => 'v2.core.account']);
        $this->http->respond('POST', self::BALANCESETTINGS, ['object' => 'balance_settings']);

        $result = $this->service()->create_express_account(
            $this->paymentaccountid,
            'at',
            'anna@example.com',
            'individual',
            ['displayname' => 'Yoga Anna', 'givenname' => 'Anna', 'surname' => 'Muster'],
            'provider-5-account'
        );

        $this->assertSame(api_result::STATUS_OK, $result->status);
        $this->assertSame('acct_1New', $result->id);
        $settings = account_settings::load($this->paymentaccountid);
        $this->assertSame('acct_1New', $settings->get_expressaccount());
        $this->assertTrue($settings->is_express());

        $create = $this->http->requests_to('POST', self::ACCOUNTS)[0];
        $params = $create['params'];
        $this->assertSame('express', $params['dashboard']);
        $this->assertSame('anna@example.com', $params['contact_email']);
        $this->assertSame('Yoga Anna', $params['display_name']);
        $this->assertSame('at', $params['identity']['country']);
        $this->assertSame('individual', $params['identity']['entity_type']);
        $this->assertSame('Anna', $params['identity']['individual']['given_name']);
        $this->assertSame('Muster', $params['identity']['individual']['surname']);
        $this->assertEquals(
            true,
            $params['configuration']['recipient']['capabilities']['stripe_balance']['stripe_transfers']['requested']
        );
        $this->assertSame(
            ['fees_collector' => 'application', 'losses_collector' => 'application'],
            $params['defaults']['responsibilities']
        );
        $this->assertSame('eur', $params['defaults']['currency']);
        $this->assertSame((string)$this->paymentaccountid, $params['metadata']['paymentaccountid']);
        $this->assertContains('Idempotency-Key: provider-5-account', $create['headers']);

        $balance = $this->http->requests_to('POST', self::BALANCESETTINGS)[0];
        $this->assertSame('manual', $balance['params']['payments']['payouts']['schedule']['interval']);
        $this->assertSame('true', $balance['params']['payments']['debit_negative_balances']);
        $this->assertContains('Stripe-Account: acct_1New', $balance['headers']);
    }

    /**
     * Companies get their legal name prefilled.
     */
    public function test_create_company_account(): void {
        $this->http->respond('POST', self::ACCOUNTS, ['id' => 'acct_1New', 'object' => 'v2.core.account']);
        $this->http->respond('POST', self::BALANCESETTINGS, ['object' => 'balance_settings']);

        $this->service()->create_express_account(
            $this->paymentaccountid,
            'DE',
            'office@example.com',
            'company',
            ['legalname' => 'Yoga GmbH'],
            'key'
        );

        $params = $this->http->requests_to('POST', self::ACCOUNTS)[0]['params'];
        $this->assertSame('company', $params['identity']['entity_type']);
        $this->assertSame('Yoga GmbH', $params['identity']['business_details']['registered_name']);
        $this->assertArrayNotHasKey('individual', $params['identity']);
        $this->assertArrayNotHasKey('display_name', $params);
    }

    /**
     * A payment account that already has an Express account gets no second one.
     */
    public function test_create_refused_if_account_exists(): void {
        account_settings::load($this->paymentaccountid)->set_expressaccount('acct_1Existing');

        $result = $this->service()->create_express_account($this->paymentaccountid, 'AT', 'a@example.com', 'individual', [], 'key');

        $this->assertSame(api_result::STATUS_FAILED, $result->status);
        $this->assertSame(api_result::ERROR_ALREADYSET, $result->errorcode);
        $this->assertSame('acct_1Existing', $result->id);
        $this->assertSame([], $this->http->requests);
    }

    /**
     * If Stripe refuses the account, nothing is stored.
     */
    public function test_create_maps_stripe_errors(): void {
        $this->http->respond('POST', self::ACCOUNTS, \Stripe\Exception\InvalidRequestException::factory(
            'Country is not supported.',
            400,
            null,
            null,
            null,
            'country_unsupported'
        ));

        $result = $this->service()->create_express_account($this->paymentaccountid, 'XX', 'a@example.com', 'individual', [], 'key');

        $this->assertSame(api_result::STATUS_FAILED, $result->status);
        $this->assertSame('country_unsupported', $result->errorcode);
        $this->assertNull(account_settings::load($this->paymentaccountid)->get_expressaccount());
    }

    /**
     * If the payout schedule cannot be set, the account is kept (no second account on retry) and can be fixed later.
     */
    public function test_failed_payout_schedule_keeps_account(): void {
        $this->http->respond('POST', self::ACCOUNTS, ['id' => 'acct_1New', 'object' => 'v2.core.account']);
        $this->http->respond_sequence('POST', self::BALANCESETTINGS, [
            new \Stripe\Exception\ApiConnectionException('Simulated network failure'),
            ['object' => 'balance_settings'],
        ]);

        $result = $this->service()->create_express_account($this->paymentaccountid, 'AT', 'a@example.com', 'individual', [], 'key');

        $this->assertSame(api_result::STATUS_FAILED, $result->status);
        $this->assertSame('acct_1New', $result->id);
        $this->assertSame('acct_1New', account_settings::load($this->paymentaccountid)->get_expressaccount());

        $this->assertSame(api_result::STATUS_OK, $this->service()->set_manual_payouts('acct_1New')->status);
    }

    /**
     * Invalid arguments are refused before calling Stripe.
     *
     * @param string $country
     * @param string $businesstype
     * @param string $idempotencykey
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('invalid_create_arguments')]
    public function test_create_refuses_invalid_arguments(string $country, string $businesstype, string $idempotencykey): void {
        try {
            $this->service()->create_express_account(
                $this->paymentaccountid,
                $country,
                'a@example.com',
                $businesstype,
                [],
                $idempotencykey
            );
            $this->fail('Invalid arguments must be refused.');
        } catch (\coding_exception $e) {
            $this->assertSame([], $this->http->requests);
        }
    }

    /**
     * Invalid arguments for create_express_account().
     *
     * @return array
     */
    public static function invalid_create_arguments(): array {
        return [
            'country too long' => ['AUT', 'individual', 'key'],
            'unknown business type' => ['AT', 'nonprofit', 'key'],
            'empty idempotency key' => ['AT', 'individual', ''],
        ];
    }

    /**
     * Onboarding and update links lead to the Stripe-hosted forms for the recipient configuration.
     */
    public function test_create_account_link(): void {
        $this->provider_account();
        $this->http->respond('POST', '/v2/core/account_links', [
            'object' => 'v2.core.account_link',
            'account' => 'acct_1Provider',
            'url' => 'https://connect.stripe.com/setup/e/acct_1Provider/abc',
            'expires_at' => '2026-11-27T12:00:00.000Z',
        ]);

        $result = $this->service()->create_account_link(
            'acct_1Provider',
            express_account_service::LINK_ONBOARDING,
            'https://example.com/return',
            'https://example.com/refresh'
        );

        $this->assertSame(api_result::STATUS_OK, $result->status);
        $this->assertSame('https://connect.stripe.com/setup/e/acct_1Provider/abc', $result->url);
        $params = $this->http->requests_to('POST', '/v2/core/account_links')[0]['params'];
        $this->assertSame('acct_1Provider', $params['account']);
        $this->assertSame('account_onboarding', $params['use_case']['type']);
        $this->assertSame(['recipient'], $params['use_case']['account_onboarding']['configurations']);
        $this->assertSame('https://example.com/return', $params['use_case']['account_onboarding']['return_url']);
        $this->assertSame('https://example.com/refresh', $params['use_case']['account_onboarding']['refresh_url']);

        $this->service()->create_account_link('acct_1Provider', express_account_service::LINK_UPDATE, 'https://r', 'https://f');
        $update = $this->http->requests_to('POST', '/v2/core/account_links')[1]['params'];
        $this->assertSame('account_update', $update['use_case']['type']);
        $this->assertArrayHasKey('account_update', $update['use_case']);
    }

    /**
     * Unknown link types are refused.
     */
    public function test_create_account_link_refuses_unknown_type(): void {
        $this->provider_account();
        $this->expectException(\coding_exception::class);
        $this->service()->create_account_link('acct_1Provider', 'payouts', 'https://r', 'https://f');
    }

    /**
     * The login link opens the Express dashboard.
     */
    public function test_create_login_link(): void {
        $this->provider_account();
        $this->http->respond('POST', '/v1/accounts/acct_1Provider/login_links', [
            'object' => 'login_link',
            'url' => 'https://connect.stripe.com/express/abc',
        ]);

        $result = $this->service()->create_login_link('acct_1Provider');

        $this->assertSame(api_result::STATUS_OK, $result->status);
        $this->assertSame('https://connect.stripe.com/express/abc', $result->url);
    }

    /**
     * A login link for a restricted account is refused by Stripe and reported.
     */
    public function test_create_login_link_maps_errors(): void {
        $this->provider_account();
        $this->http->respond('POST', '/v1/accounts/acct_1Provider/login_links', \Stripe\Exception\InvalidRequestException::factory(
            'The account has not completed onboarding.',
            400
        ));

        $result = $this->service()->create_login_link('acct_1Provider');

        $this->assertSame(api_result::STATUS_FAILED, $result->status);
        $this->assertStringContainsString('onboarding', $result->error);
    }

    /**
     * The status reports capabilities, payout schedule, open requirements and business data.
     */
    public function test_get_account_status(): void {
        $this->provider_account();
        $this->http->respond('GET', '/v2/core/accounts/acct_1Provider', [
            'id' => 'acct_1Provider',
            'object' => 'v2.core.account',
            'contact_email' => 'anna@example.com',
            'configuration' => ['recipient' => ['capabilities' => ['stripe_balance' => [
                'stripe_transfers' => ['status' => 'active', 'status_details' => []],
                'payouts' => ['status' => 'restricted', 'status_details' => []],
            ]]]],
            'requirements' => ['entries' => [
                ['description' => 'Bank account', 'minimum_deadline' => ['status' => 'currently_due']],
                ['description' => 'ID document', 'minimum_deadline' => ['status' => 'past_due']],
                ['description' => 'Later', 'minimum_deadline' => ['status' => 'eventually_due']],
            ]],
            'identity' => [
                'country' => 'at',
                'entity_type' => 'individual',
                'individual' => ['given_name' => 'Anna', 'surname' => 'Muster'],
            ],
        ]);
        $this->http->respond('GET', '/v1/accounts/acct_1Provider', [
            'id' => 'acct_1Provider',
            'object' => 'account',
            'capabilities' => ['transfers' => 'active'],
            'payouts_enabled' => false,
        ]);
        $this->http->respond('GET', self::BALANCESETTINGS, [
            'object' => 'balance_settings',
            'payments' => ['payouts' => ['schedule' => ['interval' => 'manual']]],
        ]);

        $status = $this->service()->get_account_status('acct_1Provider');

        $this->assertSame('acct_1Provider', $status->id);
        $this->assertTrue($status->transfersactive);
        $this->assertFalse($status->payoutsenabled);
        $this->assertTrue($status->payoutsmanual);
        $this->assertSame(['Bank account', 'ID document'], $status->requirementsdue);
        $this->assertSame([
            'country' => 'AT',
            'entitytype' => 'individual',
            'legalname' => null,
            'givenname' => 'Anna',
            'surname' => 'Muster',
            'email' => 'anna@example.com',
        ], $status->businessdata);
        $request = $this->http->requests_to('GET', '/v2/core/accounts/acct_1Provider')[0];
        $this->assertSame(['configuration.recipient', 'requirements', 'identity'], $request['params']['include']);
        $settings = $this->http->requests_to('GET', self::BALANCESETTINGS)[0];
        $this->assertContains('Stripe-Account: acct_1Provider', $settings['headers']);
    }

    /**
     * An account without details (new, nothing collected) reports nothing active.
     */
    public function test_get_account_status_of_new_account(): void {
        $this->provider_account();
        $this->http->respond('GET', '/v2/core/accounts/acct_1Provider', ['id' => 'acct_1Provider', 'object' => 'v2.core.account']);
        $this->http->respond('GET', '/v1/accounts/acct_1Provider', ['id' => 'acct_1Provider', 'object' => 'account']);
        $this->http->respond('GET', self::BALANCESETTINGS, ['object' => 'balance_settings']);

        $status = $this->service()->get_account_status('acct_1Provider');

        $this->assertFalse($status->transfersactive);
        $this->assertFalse($status->payoutsenabled);
        $this->assertFalse($status->payoutsmanual);
        $this->assertSame([], $status->requirementsdue);
        $this->assertNull($status->businessdata['country']);
    }

    /**
     * Transfers and payouts come from the same account object as account.updated, even if the v2 view still lags
     * behind (sandbox test #2905: a stale v2 read overwrote an active account).
     */
    public function test_get_account_status_reads_capabilities_like_the_webhook(): void {
        $this->provider_account();
        $this->http->respond('GET', '/v2/core/accounts/acct_1Provider', [
            'id' => 'acct_1Provider',
            'object' => 'v2.core.account',
            'configuration' => ['recipient' => ['capabilities' => ['stripe_balance' => [
                'stripe_transfers' => ['status' => 'pending', 'status_details' => []],
                'payouts' => ['status' => 'pending', 'status_details' => []],
            ]]]],
        ]);
        $this->http->respond('GET', '/v1/accounts/acct_1Provider', [
            'id' => 'acct_1Provider',
            'object' => 'account',
            'capabilities' => ['transfers' => 'active'],
            'payouts_enabled' => true,
        ]);
        $this->http->respond('GET', self::BALANCESETTINGS, ['object' => 'balance_settings']);

        $status = $this->service()->get_account_status('acct_1Provider');

        $this->assertTrue($status->transfersactive);
        $this->assertTrue($status->payoutsenabled);
    }

    /**
     * Read errors become a moodle_exception, no Stripe exception leaks.
     */
    public function test_get_account_status_maps_errors(): void {
        $this->provider_account();
        $this->http->respond(
            'GET',
            '/v2/core/accounts/acct_1Provider',
            new \Stripe\Exception\ApiConnectionException('Simulated network failure')
        );

        try {
            $this->service()->get_account_status('acct_1Provider');
            $this->fail('A Stripe error must be mapped.');
        } catch (\moodle_exception $e) {
            $this->assertSame('error_stripeapi', $e->errorcode);
            $this->assertStringContainsString('Simulated network failure', (string)$e->debuginfo);
        }
    }

    /**
     * Stores acct_1Provider as Express account of the payment account.
     */
    private function provider_account(): void {
        account_settings::load($this->paymentaccountid)->set_expressaccount('acct_1Provider');
    }

    /**
     * Builds the service with a client provider that returns test clients.
     *
     * @return express_account_service
     */
    private function service(): express_account_service {
        $client = new StripeClient(['api_key' => 'sk_test_fake', 'stripe_version' => stripe_helper::$apiversion]);
        $clients = $this->getMockBuilder(client_provider::class)->onlyMethods(['get_client'])->getMock();
        $clients->method('get_client')->with($this->paymentaccountid)->willReturn($client);
        return new express_account_service($clients);
    }
}
