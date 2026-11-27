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
 * Tests for the stored Stripe refunds.
 *
 * @package    local_stripeconnect
 * @category   test
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

declare(strict_types=1);

namespace local_stripeconnect\local;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Tests for refund_repository.
 */
#[CoversClass(refund_repository::class)]
final class refund_repository_test extends \advanced_testcase {
    /**
     * Resets the database after each test.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
    }

    /**
     * A refund is stored with the amounts Stripe computed and found by idempotency key and refund id.
     */
    public function test_create_and_find(): void {
        $repository = new refund_repository();

        $id = $this->create_refund($repository);

        $record = $repository->find_by_idempotencykey('cart-1234-refund-1');
        $this->assertSame($id, (int)$record->id);
        $this->assertSame(7, (int)$record->paymentaccountid);
        $this->assertSame(42, (int)$record->paymentid);
        $this->assertSame('local_shopping_cart', $record->component);
        $this->assertSame('main', $record->paymentarea);
        $this->assertSame('1234', $record->itemid);
        $this->assertSame('ch_1', $record->chargeid);
        $this->assertSame('re_1', $record->refundid);
        $this->assertSame(4000, (int)$record->amount);
        $this->assertSame('EUR', $record->currency);
        $this->assertSame(3700, (int)$record->reversedamount);
        $this->assertSame(300, (int)$record->applicationfeerefunded);
        $this->assertSame('Cancelled by customer', $record->reason);
        $this->assertSame(refund_repository::STATUS_SUCCEEDED, $record->status);
        $this->assertNull($record->failurereason);
        $this->assertSame(0, (int)$record->livemode);
        $this->assertGreaterThan(0, (int)$record->timecreated);
        $this->assertSame($id, (int)$repository->find_by_refundid('re_1')->id);
        $this->assertNull($repository->find_by_refundid('re_unknown'));
        $this->assertNull($repository->find_by_idempotencykey('unknown'));
    }

    /**
     * Platform payments have no payment row; long reasons are cut to the field length.
     */
    public function test_create_without_payment_row_and_long_reason(): void {
        $repository = new refund_repository();

        $this->create_refund($repository, ['paymentid' => null, 'reason' => str_repeat('ä', 300), 'currency' => 'eur']);

        $record = $repository->find_by_refundid('re_1');
        $this->assertNull($record->paymentid);
        $this->assertSame(255, \core_text::strlen($record->reason));
        $this->assertSame('EUR', $record->currency);
    }

    /**
     * Invalid values are refused.
     *
     * @param array $override Invalid values.
     */
    #[DataProvider('invalid_values_provider')]
    public function test_create_rejects_invalid_values(array $override): void {
        $this->expectException(\coding_exception::class);
        $this->create_refund(new refund_repository(), $override);
    }

    /**
     * Invalid values for create().
     *
     * @return array
     */
    public static function invalid_values_provider(): array {
        return [
            'zero amount' => [['amount' => 0]],
            'negative reversal' => [['reversedamount' => -1]],
            'negative fee refund' => [['applicationfeerefunded' => -1]],
            'unknown status' => [['status' => 'refunded']],
            'empty idempotency key' => [['idempotencykey' => '']],
            'invalid currency' => [['currency' => 'EURO']],
        ];
    }

    /**
     * The webhook updates the status of a pending refund; the same status again changes nothing.
     */
    public function test_update_status(): void {
        $repository = new refund_repository();
        $id = $this->create_refund($repository, ['status' => refund_repository::STATUS_PENDING]);

        $this->assertTrue($repository->update_status($id, refund_repository::STATUS_FAILED, 'insufficient_funds'));
        $this->assertFalse($repository->update_status($id, refund_repository::STATUS_FAILED, 'insufficient_funds'));

        $record = $repository->find_by_refundid('re_1');
        $this->assertSame(refund_repository::STATUS_FAILED, $record->status);
        $this->assertSame('insufficient_funds', $record->failurereason);
    }

    /**
     * Unknown statuses are refused.
     */
    public function test_update_status_rejects_unknown_status(): void {
        $repository = new refund_repository();
        $id = $this->create_refund($repository);

        $this->expectException(\coding_exception::class);
        $repository->update_status($id, 'canceled', null);
    }

    /**
     * The application fee already refunded for a charge is the sum over its refunds.
     */
    public function test_applicationfee_refunded_for_charge(): void {
        $repository = new refund_repository();
        $this->create_refund($repository);
        $this->create_refund($repository, ['refundid' => 're_2', 'idempotencykey' => 'key-2', 'applicationfeerefunded' => 149]);
        $this->create_refund($repository, [
            'refundid' => 're_3',
            'idempotencykey' => 'key-3',
            'chargeid' => 'ch_other',
            'applicationfeerefunded' => 500,
        ]);

        $this->assertSame(449, $repository->applicationfee_refunded_for_charge('ch_1'));
        $this->assertSame(0, $repository->applicationfee_refunded_for_charge('ch_none'));
    }

    /**
     * Creates a refund with valid defaults.
     *
     * @param refund_repository $repository
     * @param array $override Values to replace the defaults.
     * @return int Refund row id
     */
    private function create_refund(refund_repository $repository, array $override = []): int {
        $values = array_merge([
            'paymentaccountid' => 7,
            'paymentid' => 42,
            'component' => 'local_shopping_cart',
            'paymentarea' => 'main',
            'itemid' => '1234',
            'chargeid' => 'ch_1',
            'refundid' => 're_1',
            'amount' => 4000,
            'currency' => 'EUR',
            'reversedamount' => 3700,
            'applicationfeerefunded' => 300,
            'reason' => 'Cancelled by customer',
            'status' => refund_repository::STATUS_SUCCEEDED,
            'idempotencykey' => 'cart-1234-refund-1',
            'livemode' => false,
        ], $override);
        return $repository->create(...$values);
    }
}
