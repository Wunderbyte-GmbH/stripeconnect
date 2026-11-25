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
 * Tests for reading connected accounts from Stripe.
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
 * Tests for connected_account_reader and connected_account.
 */
#[CoversClass(connected_account_reader::class)]
#[CoversClass(connected_account::class)]
final class connected_account_reader_test extends \advanced_testcase {
    /** @var fake_stripe_http_client Fake Stripe transport. */
    private fake_stripe_http_client $http;

    /** @var connected_account_reader Reader under test. */
    private connected_account_reader $reader;

    /**
     * Installs the fake Stripe transport and a client provider for payment account 7.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->http = new fake_stripe_http_client();
        $this->http->install();

        $clients = $this->createMock(client_provider::class);
        $clients->method('get_client')->with(7)->willReturn(new StripeClient([
            'api_key' => 'sk_test_fake',
            'stripe_version' => stripe_helper::$apiversion,
        ]));
        $this->reader = new connected_account_reader($clients);
    }

    /**
     * Restores the Stripe transport.
     */
    protected function tearDown(): void {
        $this->http->uninstall();
        parent::tearDown();
    }

    /**
     * An account with active transfers capability is ready; its display name is returned.
     */
    public function test_read_active_account(): void {
        $this->http->respond('GET', '/v2/core/accounts/acct_1Provider', $this->account('active', 'Yoga Anna'));

        $account = $this->reader->read(7, 'acct_1Provider');

        $this->assertSame('acct_1Provider', $account->id);
        $this->assertTrue($account->transfersactive);
        $this->assertSame('Yoga Anna', $account->displayname);

        $request = $this->http->requests[0];
        $this->assertSame('GET', $request['method']);
        $this->assertSame(['configuration.recipient'], $request['params']['include']);
    }

    /**
     * Any transfers status other than active means the account cannot receive the money.
     */
    public function test_read_inactive_account(): void {
        foreach (['pending', 'restricted', 'unsupported'] as $status) {
            $this->http->respond('GET', '/v2/core/accounts/acct_1Provider', $this->account($status, 'Yoga Anna'));

            $this->assertFalse($this->reader->read(7, 'acct_1Provider')->transfersactive, $status);
        }
    }

    /**
     * An account without recipient configuration or display name is not ready and has no name.
     */
    public function test_read_account_without_recipient_configuration(): void {
        $this->http->respond('GET', '/v2/core/accounts/acct_1Provider', [
            'id' => 'acct_1Provider',
            'object' => 'v2.core.account',
            'configuration' => null,
            'display_name' => null,
        ]);

        $account = $this->reader->read(7, 'acct_1Provider');

        $this->assertFalse($account->transfersactive);
        $this->assertNull($account->displayname);
    }

    /**
     * Stripe errors do not leak; a moodle_exception names the account.
     */
    public function test_read_maps_stripe_errors(): void {
        $this->http->respond(
            'GET',
            '/v2/core/accounts/acct_1Provider',
            new \Stripe\Exception\ApiConnectionException('Simulated network failure')
        );

        try {
            $this->reader->read(7, 'acct_1Provider');
            $this->fail('A Stripe error must be mapped to a moodle_exception.');
        } catch (\moodle_exception $e) {
            $this->assertSame('error_connectedaccountunavailable', $e->errorcode);
            $this->assertStringContainsString('acct_1Provider', $e->getMessage());
        }
    }

    /**
     * Builds a v2 account response with recipient configuration.
     *
     * @param string $transfersstatus Status of the stripe_transfers capability.
     * @param string|null $displayname Display name of the account.
     * @return array
     */
    private function account(string $transfersstatus, ?string $displayname): array {
        return [
            'id' => 'acct_1Provider',
            'object' => 'v2.core.account',
            'display_name' => $displayname,
            'configuration' => [
                'recipient' => [
                    'applied' => true,
                    'capabilities' => [
                        'stripe_balance' => [
                            'stripe_transfers' => ['status' => $transfersstatus, 'status_details' => []],
                        ],
                    ],
                ],
            ],
        ];
    }
}
