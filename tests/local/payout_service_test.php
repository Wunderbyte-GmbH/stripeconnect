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
 * Tests for balances and payouts of Express accounts.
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
 * Tests for payout_service, balance and payout.
 */
#[CoversClass(payout_service::class)]
#[CoversClass(balance::class)]
#[CoversClass(payout::class)]
final class payout_service_test extends \advanced_testcase {
    /** @var fake_stripe_http_client Fake Stripe transport. */
    private fake_stripe_http_client $http;

    /** @var int Payment account of the provider. */
    private int $paymentaccountid;

    /**
     * Installs the fake Stripe transport and stores the provider's Express account.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->http = new fake_stripe_http_client();
        $this->http->install();
        /** @var \core_payment_generator $generator */
        $generator = $this->getDataGenerator()->get_plugin_generator('core_payment');
        $this->paymentaccountid = (int)$generator->create_payment_account(['gateways' => 'stripe'])->get('id');
        account_settings::load($this->paymentaccountid)->set_expressaccount('acct_1Provider');
    }

    /**
     * Restores the Stripe transport.
     */
    protected function tearDown(): void {
        $this->http->uninstall();
        parent::tearDown();
    }

    /**
     * The balance of the connected account is read with its account header; only EUR counts.
     */
    public function test_get_balance(): void {
        $this->http->respond('GET', '/v1/balance', [
            'object' => 'balance',
            'available' => [['amount' => 9251, 'currency' => 'eur'], ['amount' => 500, 'currency' => 'usd']],
            'pending' => [['amount' => 4000, 'currency' => 'eur']],
        ]);

        $balance = $this->service()->get_balance('acct_1Provider');

        $this->assertSame(9251, $balance->available);
        $this->assertSame(4000, $balance->pending);
        $this->assertSame('EUR', $balance->currency);
        $this->assertContains('Stripe-Account: acct_1Provider', $this->http->requests_to('GET', '/v1/balance')[0]['headers']);
    }

    /**
     * Read errors become a moodle_exception.
     */
    public function test_get_balance_maps_errors(): void {
        $this->http->respond('GET', '/v1/balance', new \Stripe\Exception\ApiConnectionException('Simulated network failure'));

        $this->expectException(\moodle_exception::class);
        $this->service()->get_balance('acct_1Provider');
    }

    /**
     * A payout is created on the connected account with idempotency key and the payout row id as metadata.
     */
    public function test_create_payout(): void {
        $this->http->respond('POST', '/v1/payouts', ['id' => 'po_1', 'object' => 'payout', 'amount' => 9251]);

        $metadata = [payout_service::METADATA_PAYOUTROWID => 12];

        $result = $this->service()->create_payout('acct_1Provider', 9251, 'payout-12', $metadata);

        $this->assertSame(api_result::STATUS_OK, $result->status);
        $this->assertSame('po_1', $result->id);
        $request = $this->http->requests_to('POST', '/v1/payouts')[0];
        $this->assertSame(9251, $request['params']['amount']);
        $this->assertSame('eur', $request['params']['currency']);
        $this->assertSame(['payoutrowid' => '12'], $request['params']['metadata']);
        $this->assertContains('Stripe-Account: acct_1Provider', $request['headers']);
        $this->assertContains('Idempotency-Key: payout-12', $request['headers']);
    }

    /**
     * Refused payouts (too little balance, payouts not enabled) are reported with Stripe's code.
     *
     * @param string $code Stripe error code.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('refused_payout_codes')]
    public function test_refused_payout(string $code): void {
        $this->http->respond('POST', '/v1/payouts', \Stripe\Exception\InvalidRequestException::factory(
            'Payout refused.',
            400,
            null,
            null,
            null,
            $code
        ));

        $result = $this->service()->create_payout('acct_1Provider', 9251, 'payout-12', []);

        $this->assertSame(api_result::STATUS_FAILED, $result->status);
        $this->assertSame($code, $result->errorcode);
        $this->assertNull($result->id);
    }

    /**
     * Stripe codes of refused payouts.
     *
     * @return array
     */
    public static function refused_payout_codes(): array {
        return [
            'too little balance' => ['balance_insufficient'],
            'payouts not enabled' => ['payouts_not_allowed'],
            'account restricted' => ['account_invalid'],
        ];
    }

    /**
     * Invalid arguments are refused before calling Stripe.
     */
    public function test_create_payout_refuses_invalid_arguments(): void {
        foreach ([[0, 'key'], [100, '']] as [$amount, $key]) {
            try {
                $this->service()->create_payout('acct_1Provider', $amount, $key, []);
                $this->fail('Invalid arguments must be refused.');
            } catch (\coding_exception $e) {
                $this->assertSame([], $this->http->requests);
            }
        }
    }

    /**
     * Payouts are listed since a time, including automatic ones, with the payout row id from the metadata.
     */
    public function test_get_payouts(): void {
        $this->http->respond('GET', '/v1/payouts', [
            'object' => 'list',
            'url' => '/v1/payouts',
            'has_more' => false,
            'data' => [
                [
                    'id' => 'po_2',
                    'object' => 'payout',
                    'amount' => 1000,
                    'currency' => 'eur',
                    'status' => 'failed',
                    'arrival_date' => 1795100000,
                    'automatic' => true,
                    'metadata' => [],
                    'failure_code' => 'account_closed',
                ],
                [
                    'id' => 'po_1',
                    'object' => 'payout',
                    'amount' => 9251,
                    'currency' => 'eur',
                    'status' => 'paid',
                    'arrival_date' => 1795000000,
                    'automatic' => false,
                    'metadata' => ['payoutrowid' => '12'],
                    'failure_code' => null,
                ],
            ],
        ]);

        $payouts = $this->service()->get_payouts('acct_1Provider', 1794000000);

        $this->assertCount(2, $payouts);
        $this->assertSame('po_2', $payouts[0]->id);
        $this->assertTrue($payouts[0]->automatic);
        $this->assertNull($payouts[0]->payoutrowid);
        $this->assertSame('account_closed', $payouts[0]->failurecode);
        $this->assertSame('failed', $payouts[0]->status);
        $this->assertSame('po_1', $payouts[1]->id);
        $this->assertSame(9251, $payouts[1]->amount);
        $this->assertSame('EUR', $payouts[1]->currency);
        $this->assertSame(1795000000, $payouts[1]->arrivaldate);
        $this->assertFalse($payouts[1]->automatic);
        $this->assertSame('12', $payouts[1]->payoutrowid);
        $this->assertNull($payouts[1]->failurecode);
        $request = $this->http->requests_to('GET', '/v1/payouts')[0];
        $this->assertSame(['gte' => 1794000000], $request['params']['created']);
        $this->assertContains('Stripe-Account: acct_1Provider', $request['headers']);
    }

    /**
     * Accounts no payment account holds are refused.
     */
    public function test_unknown_account_is_refused(): void {
        try {
            $this->service()->get_balance('acct_1Unknown');
            $this->fail('An unknown account must be refused.');
        } catch (\moodle_exception $e) {
            $this->assertSame('error_unknownexpressaccount', $e->errorcode);
            $this->assertSame([], $this->http->requests);
        }
    }

    /**
     * Builds the service with a client provider that returns a test client for the payment account.
     *
     * @return payout_service
     */
    private function service(): payout_service {
        $client = new StripeClient(['api_key' => 'sk_test_fake', 'stripe_version' => stripe_helper::$apiversion]);
        $clients = $this->getMockBuilder(client_provider::class)->onlyMethods(['get_client'])->getMock();
        $clients->method('get_client')->with($this->paymentaccountid)->willReturn($client);
        return new payout_service($clients);
    }
}
