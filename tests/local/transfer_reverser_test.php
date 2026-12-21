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
 * Tests for reversing transfers to connected accounts.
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
 * Tests for transfer_reverser and reversal_result.
 */
#[CoversClass(transfer_reverser::class)]
#[CoversClass(reversal_result::class)]
final class transfer_reverser_test extends \advanced_testcase {
    /** @var string Stripe path for reversals of the transfer. */
    private const REVERSALS = '/v1/transfers/tr_1/reversals';

    /** @var fake_stripe_http_client Fake Stripe transport. */
    private fake_stripe_http_client $http;

    /**
     * Installs the fake Stripe transport.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->http = new fake_stripe_http_client();
        $this->http->install();
    }

    /**
     * Restores the Stripe transport.
     */
    protected function tearDown(): void {
        $this->http->uninstall();
        parent::tearDown();
    }

    /**
     * A reversal pulls the amount back from the connected account with the caller's idempotency key.
     */
    public function test_reverse_transfer(): void {
        $this->http->respond('POST', self::REVERSALS, [
            'id' => 'trr_1',
            'object' => 'transfer_reversal',
            'amount' => 2500,
            'currency' => 'eur',
            'transfer' => 'tr_1',
        ]);

        $result = $this->reverser()->reverse_transfer(7, 'tr_1', 2500, 'dispute-du_1');

        $this->assertSame(reversal_result::STATUS_OK, $result->status);
        $this->assertSame('trr_1', $result->reversalid);
        $this->assertSame(2500, $result->amount);
        $this->assertNull($result->error);
        $this->assertNull($result->errorcode);
        $request = $this->http->requests_to('POST', self::REVERSALS)[0];
        $this->assertSame(2500, $request['params']['amount']);
        $this->assertContains('Idempotency-Key: dispute-du_1', $request['headers']);
    }

    /**
     * A refused reversal (e.g. too little balance) is reported with Stripe's code, so the caller can record a debt.
     */
    public function test_refused_reversal_is_reported(): void {
        $this->http->respond('POST', self::REVERSALS, \Stripe\Exception\InvalidRequestException::factory(
            'Insufficient funds in the connected account.',
            400,
            null,
            null,
            null,
            'balance_insufficient'
        ));

        $result = $this->reverser()->reverse_transfer(7, 'tr_1', 2500, 'debt-1');

        $this->assertSame(reversal_result::STATUS_FAILED, $result->status);
        $this->assertNull($result->reversalid);
        $this->assertSame(0, $result->amount);
        $this->assertSame('balance_insufficient', $result->errorcode);
        $this->assertFalse($result->uncertain, 'a clear no');
        $this->assertStringContainsString('Insufficient funds', $result->error);
    }

    /**
     * Network errors are reported as failed without code.
     */
    public function test_connection_error_is_reported(): void {
        $this->http->respond('POST', self::REVERSALS, new \Stripe\Exception\ApiConnectionException('Simulated network failure'));

        $result = $this->reverser()->reverse_transfer(7, 'tr_1', 2500, 'debt-1');

        $this->assertSame(reversal_result::STATUS_FAILED, $result->status);
        $this->assertNull($result->errorcode);
        $this->assertTrue($result->uncertain, 'Stripe may have made it');
    }

    /**
     * The amount pulled back so far is read from Stripe; without answer it is unknown.
     */
    public function test_reversed_amount(): void {
        $this->http->respond('GET', '/v1/transfers/tr_1', [
            'id' => 'tr_1', 'object' => 'transfer', 'amount' => 2500, 'amount_reversed' => 700,
        ]);
        $this->assertSame(700, $this->reverser()->reversed_amount(7, 'tr_1'));

        $this->http->respond('GET', '/v1/transfers/tr_1', new \Stripe\Exception\ApiConnectionException('Down'));
        $this->assertNull($this->reverser()->reversed_amount(7, 'tr_1'));
    }

    /**
     * A missing transfer id is read from the charge once and stored; without answer or transfer it stays unknown.
     */
    public function test_transferid(): void {
        global $DB;
        $this->resetAfterTest();
        $id = $DB->insert_record('local_stripeconnect_payment', (object)[
            'paymentaccountid' => 7, 'component' => 'local_shopping_cart', 'paymentarea' => 'main', 'itemid' => '1',
            'chargeid' => 'ch_1', 'mode' => 'express', 'connectedaccount' => 'acct_1', 'livemode' => 0, 'amount' => 2500,
            'currency' => 'EUR', 'status' => 'succeeded', 'timecreated' => time(), 'timemodified' => time(),
        ]);
        $row = fn(): \stdClass => $DB->get_record('local_stripeconnect_payment', ['id' => $id]);

        $this->http->respond('GET', '/v1/charges/ch_1', new \Stripe\Exception\ApiConnectionException('Down'));
        $this->assertNull($this->reverser()->transferid($row()));
        $this->http->respond('GET', '/v1/charges/ch_1', ['id' => 'ch_1', 'object' => 'charge', 'transfer' => null]);
        $this->assertNull($this->reverser()->transferid($row()));
        $this->http->respond('GET', '/v1/charges/ch_1', [
            'id' => 'ch_1', 'object' => 'charge', 'transfer' => 'tr_1', 'application_fee' => 'fee_1',
        ]);
        $this->assertSame('tr_1', $this->reverser()->transferid($row()));
        $this->assertSame(['tr_1', 'fee_1'], [$row()->transferid, $row()->applicationfeeid]);

        $asked = count($this->http->requests_to('GET', '/v1/charges/ch_1'));
        $this->assertSame('tr_1', $this->reverser()->transferid($row()));
        $this->assertCount($asked, $this->http->requests_to('GET', '/v1/charges/ch_1'));
    }

    /**
     * Money goes from the platform to the connected account; a refusal is reported, a lost answer as uncertain (#2651).
     */
    public function test_retransfer(): void {
        $this->http->respond('POST', '/v1/transfers', ['id' => 'tr_back', 'object' => 'transfer', 'amount' => 9459]);

        $result = $this->reverser()->retransfer(7, 'acct_1', 9459, 'dispute-1-return-0', ['disputeid' => 'du_1']);

        $this->assertSame(reversal_result::STATUS_OK, $result->status);
        $this->assertSame('tr_back', $result->reversalid);
        $request = $this->http->requests_to('POST', '/v1/transfers')[0];
        $this->assertSame('acct_1', $request['params']['destination']);
        $this->assertSame('eur', $request['params']['currency']);
        $this->assertSame('du_1', $request['params']['metadata']['disputeid']);
        $this->assertContains('Idempotency-Key: dispute-1-return-0', $request['headers']);

        $this->http->respond('POST', '/v1/transfers', \Stripe\Exception\InvalidRequestException::factory(
            'Insufficient funds',
            400,
            null,
            null,
            null,
            'balance_insufficient'
        ));
        $refused = $this->reverser()->retransfer(7, 'acct_1', 9459, 'dispute-1-return-1');
        $this->assertSame('balance_insufficient', $refused->errorcode);
        $this->assertFalse($refused->uncertain);

        $this->http->respond('POST', '/v1/transfers', new \Stripe\Exception\ApiConnectionException('Down'));
        $this->assertTrue($this->reverser()->retransfer(7, 'acct_1', 9459, 'dispute-1-return-1')->uncertain);

        $this->expectException(\coding_exception::class);
        $this->reverser()->retransfer(7, 'ch_1', 9459, 'key');
    }

    /**
     * What a transfer still holds; without answer it is unknown.
     */
    public function test_transfer_left(): void {
        $this->http->respond('GET', '/v1/transfers/tr_1', [
            'id' => 'tr_1', 'object' => 'transfer', 'amount' => 10000, 'amount_reversed' => 3000,
        ]);
        $this->assertSame(7000, $this->reverser()->transfer_left(7, 'tr_1'));

        $this->http->respond('GET', '/v1/transfers/tr_1', new \Stripe\Exception\ApiConnectionException('Down'));
        $this->assertNull($this->reverser()->transfer_left(7, 'tr_1'));
    }

    /**
     * Invalid arguments are refused before calling Stripe.
     *
     * @param string $transferid
     * @param int $amount
     * @param string $idempotencykey
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('invalid_arguments_provider')]
    public function test_invalid_arguments_are_refused(string $transferid, int $amount, string $idempotencykey): void {
        try {
            $this->reverser()->reverse_transfer(7, $transferid, $amount, $idempotencykey);
            $this->fail('Invalid arguments must be refused.');
        } catch (\coding_exception $e) {
            $this->assertSame([], $this->http->requests);
        }
    }

    /**
     * Invalid arguments.
     *
     * @return array
     */
    public static function invalid_arguments_provider(): array {
        return [
            'zero amount' => ['tr_1', 0, 'key'],
            'empty key' => ['tr_1', 100, ''],
            'not a transfer' => ['ch_1', 100, 'key'],
        ];
    }

    /**
     * Builds the reverser with a client provider for payment account 7.
     *
     * @return transfer_reverser
     */
    private function reverser(): transfer_reverser {
        $clients = $this->createMock(client_provider::class);
        $clients->method('get_client')->with(7)->willReturn(new StripeClient([
            'api_key' => 'sk_test_fake',
            'stripe_version' => stripe_helper::$apiversion,
        ]));
        return new transfer_reverser($clients, new payment_repository());
    }
}
