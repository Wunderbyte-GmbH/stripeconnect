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
 * Tests for the Stripe Connect payment rows.
 *
 * @package    local_stripeconnect
 * @category   test
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

declare(strict_types=1);

namespace local_stripeconnect\local;

use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Tests for payment_repository.
 */
#[CoversClass(payment_repository::class)]
final class payment_repository_test extends \advanced_testcase {
    /**
     * Resets the database after each test.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
    }

    /**
     * An open payment row stores the checkout context; Stripe ids stay empty until the webhook.
     */
    public function test_create_open_stores_checkout_context(): void {
        $paymentaccountid = $this->create_payment_account();
        $repository = new payment_repository();

        $id = $repository->create_open(
            paymentaccountid: $paymentaccountid,
            component: 'local_shopping_cart',
            paymentarea: 'main',
            itemid: '1234',
            mode: account_settings::MODE_EXPRESS,
            connectedaccount: 'acct_1Provider',
            amount: 10000,
            currency: 'EUR',
            applicationfeeamount: 749,
            livemode: false
        );

        $record = $repository->get($id);
        $this->assertNotNull($record);
        $this->assertSame($paymentaccountid, (int)$record->paymentaccountid);
        $this->assertSame('local_shopping_cart', $record->component);
        $this->assertSame('main', $record->paymentarea);
        $this->assertSame('1234', $record->itemid);
        $this->assertSame(account_settings::MODE_EXPRESS, $record->mode);
        $this->assertSame('acct_1Provider', $record->connectedaccount);
        $this->assertSame(10000, (int)$record->amount);
        $this->assertSame('EUR', $record->currency);
        $this->assertSame(749, (int)$record->applicationfeeamount);
        $this->assertSame(0, (int)$record->livemode);
        $this->assertSame(payment_repository::STATUS_OPEN, $record->status);
        $this->assertNull($record->paymentid);
        $this->assertNull($record->checkoutsessionid);
        $this->assertNull($record->paymentintentid);
        $this->assertNull($record->chargeid);
        $this->assertNull($record->transferid);
        $this->assertNull($record->applicationfeeid);
        $this->assertGreaterThan(0, (int)$record->timecreated);
        $this->assertGreaterThan(0, (int)$record->timemodified);
    }

    /**
     * The live flag is stored as 1.
     */
    public function test_create_open_stores_livemode(): void {
        $repository = new payment_repository();

        $id = $this->create_open_payment($repository, ['livemode' => true]);

        $this->assertSame(1, (int)$repository->get($id)->livemode);
    }

    /**
     * The currency is stored in upper case, as ISO code.
     */
    public function test_create_open_normalises_currency(): void {
        $repository = new payment_repository();

        $id = $this->create_open_payment($repository, ['currency' => 'eur']);

        $this->assertSame('EUR', $repository->get($id)->currency);
    }

    /**
     * Each checkout attempt gets its own row, even for the same cart.
     */
    public function test_create_open_creates_one_row_per_attempt(): void {
        global $DB;
        $repository = new payment_repository();

        $first = $this->create_open_payment($repository);
        $second = $this->create_open_payment($repository);

        $this->assertNotSame($first, $second);
        $this->assertSame(2, $DB->count_records('local_stripeconnect_payment', ['itemid' => '1234']));
    }

    /**
     * An unknown id returns null.
     */
    public function test_get_unknown_returns_null(): void {
        $this->assertNull((new payment_repository())->get(987654));
    }

    /**
     * Invalid amounts, fees, currencies and accounts are refused before anything is written.
     *
     * @param array $override Invalid values.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('invalid_values_provider')]
    public function test_create_open_rejects_invalid_values(array $override): void {
        global $DB;
        $repository = new payment_repository();

        try {
            $this->create_open_payment($repository, $override);
            $this->fail('Invalid values must be refused.');
        } catch (\coding_exception $e) {
            $this->assertSame(0, $DB->count_records('local_stripeconnect_payment'));
        }
    }

    /**
     * Invalid values for create_open().
     *
     * @return array
     */
    public static function invalid_values_provider(): array {
        return [
            'negative amount' => [['amount' => -1]],
            'negative fee' => [['applicationfeeamount' => -1]],
            'fee above amount' => [['amount' => 100, 'applicationfeeamount' => 101]],
            'currency too long' => [['currency' => 'EURO']],
            'currency with digits' => [['currency' => 'EU1']],
            'not a Stripe account' => [['connectedaccount' => 'cus_123']],
        ];
    }

    /**
     * Creates an open payment with valid defaults.
     *
     * @param payment_repository $repository
     * @param array $override Values to replace the defaults.
     * @return int Payment row id
     */
    private function create_open_payment(payment_repository $repository, array $override = []): int {
        $values = array_merge([
            'paymentaccountid' => 7,
            'component' => 'local_shopping_cart',
            'paymentarea' => 'main',
            'itemid' => '1234',
            'mode' => account_settings::MODE_EXPRESS,
            'connectedaccount' => 'acct_1Provider',
            'amount' => 10000,
            'currency' => 'EUR',
            'applicationfeeamount' => 749,
            'livemode' => false,
        ], $override);
        return $repository->create_open(...$values);
    }

    /**
     * Creates a core payment account with the Stripe gateway.
     *
     * @return int Payment account id
     */
    private function create_payment_account(): int {
        /** @var \core_payment_generator $generator */
        $generator = $this->getDataGenerator()->get_plugin_generator('core_payment');
        return (int)$generator->create_payment_account(['gateways' => 'stripe'])->get('id');
    }
}
