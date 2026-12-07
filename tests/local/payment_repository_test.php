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
     * The webhook stores the Stripe ids of the checkout on the row.
     */
    public function test_record_stripe_ids_stores_ids(): void {
        $repository = new payment_repository();
        $id = $this->create_open_payment($repository);

        $repository->record_stripe_ids($id, [
            'checkoutsessionid' => 'cs_test_1',
            'paymentintentid' => 'pi_1',
            'chargeid' => 'ch_1',
            'transferid' => 'tr_1',
            'applicationfeeid' => 'fee_1',
        ]);

        $record = $repository->get($id);
        $this->assertSame('cs_test_1', $record->checkoutsessionid);
        $this->assertSame('pi_1', $record->paymentintentid);
        $this->assertSame('ch_1', $record->chargeid);
        $this->assertSame('tr_1', $record->transferid);
        $this->assertSame('fee_1', $record->applicationfeeid);
        $this->assertSame(payment_repository::STATUS_OPEN, $record->status);
    }

    /**
     * Ids arrive step by step (async payments) and repeatedly (redelivered events): null keeps, equal is accepted.
     */
    public function test_record_stripe_ids_adds_ids_step_by_step(): void {
        $repository = new payment_repository();
        $id = $this->create_open_payment($repository);

        $repository->record_stripe_ids($id, ['checkoutsessionid' => 'cs_test_1', 'paymentintentid' => 'pi_1']);
        $repository->record_stripe_ids($id, [
            'checkoutsessionid' => 'cs_test_1',
            'paymentintentid' => null,
            'chargeid' => 'ch_1',
        ]);

        $record = $repository->get($id);
        $this->assertSame('cs_test_1', $record->checkoutsessionid);
        $this->assertSame('pi_1', $record->paymentintentid);
        $this->assertSame('ch_1', $record->chargeid);
        $this->assertNull($record->transferid);
    }

    /**
     * A row belongs to one checkout: a different id for an already stored field is refused and nothing is written.
     */
    public function test_record_stripe_ids_refuses_conflicting_id(): void {
        $repository = new payment_repository();
        $id = $this->create_open_payment($repository);
        $repository->record_stripe_ids($id, ['checkoutsessionid' => 'cs_test_1']);

        try {
            $repository->record_stripe_ids($id, ['chargeid' => 'ch_1', 'checkoutsessionid' => 'cs_test_other']);
            $this->fail('A conflicting Stripe id must be refused.');
        } catch (\coding_exception $e) {
            $record = $repository->get($id);
            $this->assertSame('cs_test_1', $record->checkoutsessionid);
            $this->assertNull($record->chargeid);
        }
    }

    /**
     * A Checkout Session belongs to exactly one payment row.
     */
    public function test_record_stripe_ids_refuses_session_of_other_row(): void {
        $repository = new payment_repository();
        $first = $this->create_open_payment($repository);
        $second = $this->create_open_payment($repository);
        $repository->record_stripe_ids($first, ['checkoutsessionid' => 'cs_test_1']);

        try {
            $repository->record_stripe_ids($second, ['checkoutsessionid' => 'cs_test_1']);
            $this->fail('A session stored on another row must be refused.');
        } catch (\coding_exception $e) {
            $this->assertNull($repository->get($second)->checkoutsessionid);
        }
    }

    /**
     * Only Stripe id fields can be written this way.
     */
    public function test_record_stripe_ids_refuses_other_fields(): void {
        $repository = new payment_repository();
        $id = $this->create_open_payment($repository);

        $this->expectException(\coding_exception::class);
        $repository->record_stripe_ids($id, ['amount' => 1]);
    }

    /**
     * Charge, refund and dispute events reference the PaymentIntent.
     */
    public function test_find_by_paymentintent(): void {
        $repository = new payment_repository();
        $id = $this->create_open_payment($repository);
        $this->create_open_payment($repository);
        $repository->record_stripe_ids($id, ['paymentintentid' => 'pi_1']);

        $this->assertSame($id, (int)$repository->find_by_paymentintent('pi_1')->id);
        $this->assertNull($repository->find_by_paymentintent('pi_unknown'));
    }

    /**
     * Allowed status changes are written in order.
     *
     * @param string[] $path Statuses set one after the other, starting from open.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('allowed_status_paths')]
    public function test_change_status_follows_allowed_path(array $path): void {
        $repository = new payment_repository();
        $id = $this->create_open_payment($repository);

        foreach ($path as $status) {
            $this->assertTrue($repository->change_status($id, $status), "Change to {$status} must be allowed.");
            $this->assertSame($status, $repository->get($id)->status);
        }
    }

    /**
     * Allowed status paths.
     *
     * @return array
     */
    public static function allowed_status_paths(): array {
        return [
            'paid' => [[payment_repository::STATUS_SUCCEEDED]],
            'async payment failed' => [[payment_repository::STATUS_FAILED]],
            'session expired' => [[payment_repository::STATUS_EXPIRED]],
            'refunded in two steps' => [[
                payment_repository::STATUS_SUCCEEDED,
                payment_repository::STATUS_PARTIALLY_REFUNDED,
                payment_repository::STATUS_PARTIALLY_REFUNDED,
                payment_repository::STATUS_REFUNDED,
            ]],
            'dispute won' => [[
                payment_repository::STATUS_SUCCEEDED,
                payment_repository::STATUS_DISPUTED,
                payment_repository::STATUS_SUCCEEDED,
            ]],
            'dispute after partial refund' => [[
                payment_repository::STATUS_SUCCEEDED,
                payment_repository::STATUS_PARTIALLY_REFUNDED,
                payment_repository::STATUS_DISPUTED,
                payment_repository::STATUS_PARTIALLY_REFUNDED,
            ]],
        ];
    }

    /**
     * A redelivered event sets the same status again: accepted without change.
     */
    public function test_change_status_to_same_status_is_accepted(): void {
        $repository = new payment_repository();
        $id = $this->create_open_payment($repository);
        $repository->change_status($id, payment_repository::STATUS_SUCCEEDED);

        $this->assertTrue($repository->change_status($id, payment_repository::STATUS_SUCCEEDED));
        $this->assertSame(payment_repository::STATUS_SUCCEEDED, $repository->get($id)->status);
    }

    /**
     * Changes that do not fit the payment's life cycle (e.g. late or out-of-order events) are refused.
     *
     * @param string[] $before Statuses set before, starting from open.
     * @param string $refused Status that must be refused.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('refused_status_changes')]
    public function test_change_status_refuses_invalid_change(array $before, string $refused): void {
        $repository = new payment_repository();
        $id = $this->create_open_payment($repository);
        foreach ($before as $status) {
            $repository->change_status($id, $status);
        }
        $current = $repository->get($id)->status;

        $this->assertFalse($repository->change_status($id, $refused));
        $this->assertSame($current, $repository->get($id)->status);
    }

    /**
     * Refused status changes.
     *
     * @return array
     */
    public static function refused_status_changes(): array {
        $succeeded = [payment_repository::STATUS_SUCCEEDED];
        return [
            'refund before payment' => [[], payment_repository::STATUS_REFUNDED],
            'dispute before payment' => [[], payment_repository::STATUS_DISPUTED],
            'expired session paid' => [[payment_repository::STATUS_EXPIRED], payment_repository::STATUS_SUCCEEDED],
            'failed payment paid' => [[payment_repository::STATUS_FAILED], payment_repository::STATUS_SUCCEEDED],
            'paid session expires' => [$succeeded, payment_repository::STATUS_EXPIRED],
            'paid payment fails' => [$succeeded, payment_repository::STATUS_FAILED],
            'paid payment reopened' => [$succeeded, payment_repository::STATUS_OPEN],
            'refunded payment paid again' => [
                [payment_repository::STATUS_SUCCEEDED, payment_repository::STATUS_REFUNDED],
                payment_repository::STATUS_SUCCEEDED,
            ],
        ];
    }

    /**
     * Refunds look up the paid checkout of a payable; open, failed and expired attempts do not count.
     */
    public function test_find_paid_returns_latest_paid_attempt(): void {
        $repository = new payment_repository();
        $expired = $this->create_open_payment($repository);
        $repository->change_status($expired, payment_repository::STATUS_EXPIRED);
        $paid = $this->create_open_payment($repository);
        $repository->change_status($paid, payment_repository::STATUS_SUCCEEDED);
        $this->create_open_payment($repository);

        $this->assertSame($paid, (int)$repository->find_paid('local_shopping_cart', 'main', '1234')->id);
        $this->assertNull($repository->find_paid('local_shopping_cart', 'main', '9999'));
        $this->assertNull($repository->find_paid('local_shopping_cart', 'other', '1234'));
    }

    /**
     * Delivery looks up the latest checkout that was not given up, also while it is still open.
     */
    public function test_find_latest_checkout_skips_failed_and_expired(): void {
        $repository = new payment_repository();
        $open = $this->create_open_payment($repository);
        $this->assertSame($open, (int)$repository->find_latest_checkout('local_shopping_cart', 'main', '1234')->id);

        $repository->change_status($open, payment_repository::STATUS_EXPIRED);
        $this->assertNull($repository->find_latest_checkout('local_shopping_cart', 'main', '1234'));

        $paid = $this->create_open_payment($repository);
        $repository->change_status($paid, payment_repository::STATUS_SUCCEEDED);
        $failed = $this->create_open_payment($repository);
        $repository->change_status($failed, payment_repository::STATUS_FAILED);
        $this->assertSame($paid, (int)$repository->find_latest_checkout('local_shopping_cart', 'main', '1234')->id);
    }

    /**
     * Refunded and disputed payments are still found, so the caller gets a clear answer.
     *
     * @param string[] $path Statuses set after open.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('paid_status_paths')]
    public function test_find_paid_includes_refunded_and_disputed(array $path): void {
        $repository = new payment_repository();
        $id = $this->create_open_payment($repository);
        foreach ($path as $status) {
            $repository->change_status($id, $status);
        }

        $this->assertSame($id, (int)$repository->find_paid('local_shopping_cart', 'main', '1234')->id);
    }

    /**
     * Statuses of paid payments.
     *
     * @return array
     */
    public static function paid_status_paths(): array {
        return [
            'partially refunded' => [[payment_repository::STATUS_SUCCEEDED, payment_repository::STATUS_PARTIALLY_REFUNDED]],
            'refunded' => [[payment_repository::STATUS_SUCCEEDED, payment_repository::STATUS_REFUNDED]],
            'disputed' => [[payment_repository::STATUS_SUCCEEDED, payment_repository::STATUS_DISPUTED]],
        ];
    }

    /**
     * Unknown statuses are a programming error.
     */
    public function test_change_status_rejects_unknown_status(): void {
        $repository = new payment_repository();
        $id = $this->create_open_payment($repository);

        $this->expectException(\coding_exception::class);
        $repository->change_status($id, 'paid');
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
