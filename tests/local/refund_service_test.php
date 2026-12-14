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
 * Tests for refunding paygw_stripe payments.
 *
 * @package    local_stripeconnect
 * @category   test
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

declare(strict_types=1);

namespace local_stripeconnect\local;

use local_stripeconnect\hook\refund_application_fee;
use local_stripeconnect\tests\fake_stripe_http_client;
use paygw_stripe\stripe_helper;
use PHPUnit\Framework\Attributes\CoversClass;
use Stripe\StripeClient;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/local/stripeconnect/tests/fixtures/fake_stripe_http_client.php');

/**
 * Tests for refund_service and refund_result.
 */
#[CoversClass(refund_service::class)]
#[CoversClass(refund_result::class)]
final class refund_service_test extends \advanced_testcase {
    /** @var string Stripe path for creating refunds. */
    private const REFUNDS = '/v1/refunds';

    /** @var string Stripe path for refunds of the application fee fee_1. */
    private const FEEREFUNDS = '/v1/application_fees/fee_1/refunds';

    /** @var string Stripe path for searching PaymentIntents. */
    private const SEARCH = '/v1/payment_intents/search';

    /** @var fake_stripe_http_client Fake Stripe transport. */
    private fake_stripe_http_client $http;

    /** @var payment_repository Payment rows. */
    private payment_repository $payments;

    /** @var refund_repository Refund rows. */
    private refund_repository $refunds;

    /**
     * Installs the fake Stripe transport.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->http = new fake_stripe_http_client();
        $this->http->install();
        $this->payments = new payment_repository();
        $this->refunds = new refund_repository();
    }

    /**
     * Restores the Stripe transport.
     */
    protected function tearDown(): void {
        $this->http->uninstall();
        parent::tearDown();
    }

    /**
     * An express refund pulls the provider share back without the fee, then returns the answered fee part separately.
     */
    public function test_express_full_refund_with_application_fee(): void {
        $paymentid = $this->paid_express_payment();
        $asked = [];
        $this->redirectHook(refund_application_fee::class, static function (refund_application_fee $hook) use (&$asked): void {
            $asked[] = [$hook->paymentaccountid, $hook->identifier, $hook->refundamount, $hook->feerefunded];
            $hook->set_amount(600);
        });
        $this->http->respond('POST', self::REFUNDS, $this->refund('re_1', 10000, 'succeeded', 10000, 0));
        $this->http->respond('POST', self::FEEREFUNDS, $this->fee_refund('fr_1', 600));

        $result = $this->service()->refund(7, 'local_shopping_cart', 'main', '1234', 10000, 'Option cancelled', 'key-1');

        $this->assertSame([[7, '1234', 10000, 0]], $asked);
        $this->assertSame(refund_result::STATUS_SUCCEEDED, $result->status);
        $this->assertSame('re_1', $result->refundid);
        $this->assertSame(10000, $result->amount);
        $this->assertSame(10000, $result->reversedamount);
        $this->assertSame(600, $result->applicationfeerefunded);
        $this->assertSame(0, $result->applicationfeepending);
        $this->assertNull($result->error);

        $request = $this->http->requests_to('POST', self::REFUNDS)[0];
        $this->assertSame('ch_1', $request['params']['charge']);
        $this->assertSame(10000, $request['params']['amount']);
        $this->assertSame('requested_by_customer', $request['params']['reason']);
        $this->assertSame('true', $request['params']['reverse_transfer']);
        $this->assertSame('false', $request['params']['refund_application_fee']);
        $this->assertSame('Option cancelled', $request['params']['metadata']['reason']);
        $this->assertSame((string)$paymentid, $request['params']['metadata']['stripeconnect_paymentid']);
        $this->assertContains('Idempotency-Key: key-1', $request['headers']);

        $row = $this->refunds->find_by_refundid('re_1');
        $feerequest = $this->http->requests_to('POST', self::FEEREFUNDS)[0];
        $this->assertSame(600, $feerequest['params']['amount']);
        $this->assertSame((string)$row->id, $feerequest['params']['metadata']['stripeconnect_refundid']);
        $this->assertContains('Idempotency-Key: key-1-fee-0', $feerequest['headers']);

        $this->assertSame($paymentid, (int)$row->paymentid);
        $this->assertSame(10000, (int)$row->reversedamount);
        $this->assertSame(600, (int)$row->applicationfeerefunded);
        $this->assertSame('fee_1', $row->applicationfeeid);
        $this->assertSame('fr_1', $row->feerefundid);
        $this->assertSame(refund_repository::FEE_SUCCEEDED, $row->feestatus);
        $this->assertSame('key-1', $row->idempotencykey);
        $this->assertSame(refund_repository::STATUS_SUCCEEDED, $row->status);
    }

    /**
     * Without a hook answer the platform keeps the whole fee; no fee refund is made.
     */
    public function test_express_partial_refund_keeps_application_fee(): void {
        $this->paid_express_payment();
        $this->http->respond('POST', self::REFUNDS, $this->refund('re_1', 4000, 'succeeded', 4000, 0));

        $result = $this->service()->refund(7, 'local_shopping_cart', 'main', '1234', 4000, 'Partial', 'key-1');

        $this->assertSame(refund_result::STATUS_SUCCEEDED, $result->status);
        $this->assertSame(0, $result->applicationfeerefunded);
        $request = $this->http->requests_to('POST', self::REFUNDS)[0];
        $this->assertSame('false', $request['params']['refund_application_fee']);
        $this->assertSame('true', $request['params']['reverse_transfer']);
        $this->assertSame([], $this->http->requests_to('POST', self::FEEREFUNDS));
        $this->assertSame(refund_repository::FEE_NONE, $this->refunds->find_by_refundid('re_1')->feestatus);
    }

    /**
     * A second refund is told the fee claimed before, and never returns more than is left of the fee.
     */
    public function test_second_refund_capped_at_fee_left(): void {
        $this->paid_express_payment();
        $asked = [];
        $this->redirectHook(refund_application_fee::class, static function (refund_application_fee $hook) use (&$asked): void {
            $asked[] = $hook->feerefunded;
            $hook->set_amount(500);
        });
        $this->http->respond_sequence('POST', self::REFUNDS, [
            $this->refund('re_1', 4000, 'succeeded', 4000, 0),
            $this->refund('re_2', 4000, 'succeeded', 4000, 500),
        ]);
        $this->http->respond_sequence('POST', self::FEEREFUNDS, [$this->fee_refund('fr_1', 500), $this->fee_refund('fr_2', 249)]);

        $this->service()->refund(7, 'local_shopping_cart', 'main', '1234', 4000, 'First', 'key-1');
        $second = $this->service()->refund(7, 'local_shopping_cart', 'main', '1234', 4000, 'Second', 'key-2');

        $this->assertSame([0, 500], $asked);
        $this->assertSame(249, $this->http->requests_to('POST', self::FEEREFUNDS)[1]['params']['amount']);
        $this->assertSame(249, $second->applicationfeerefunded);
    }

    /**
     * A failed fee refund keeps the customer refund; the fee stays pending and the task retries it with a new key.
     */
    public function test_failed_fee_refund_is_retried(): void {
        $this->paid_express_payment();
        $this->redirectHook(refund_application_fee::class, static fn(refund_application_fee $hook) => $hook->set_amount(600));
        $this->http->respond('POST', self::REFUNDS, $this->refund('re_1', 10000, 'succeeded', 10000, 0));
        $this->http->respond('POST', self::FEEREFUNDS, \Stripe\Exception\InvalidRequestException::factory(
            'Insufficient funds in the platform balance.',
            400,
            null,
            null,
            null,
            'balance_insufficient'
        ));

        $result = $this->service()->refund(7, 'local_shopping_cart', 'main', '1234', 10000, 'Cancelled', 'key-1');

        $this->assertSame(refund_result::STATUS_SUCCEEDED, $result->status);
        $this->assertSame(0, $result->applicationfeerefunded);
        $this->assertSame(600, $result->applicationfeepending);
        $row = $this->refunds->find_by_refundid('re_1');
        $this->assertSame(refund_repository::FEE_PENDING, $row->feestatus);
        $this->assertSame(1, (int)$row->feeattempts);
        $this->assertStringContainsString('balance_insufficient', $row->feeerror);

        $this->http->respond('GET', self::FEEREFUNDS, $this->fee_refund_list([]));
        $this->http->respond('POST', self::FEEREFUNDS, $this->fee_refund('fr_1', 600));
        $this->assertSame(0, $this->service()->retry_pending_fees());

        $requests = $this->http->requests_to('POST', self::FEEREFUNDS);
        $this->assertCount(2, $requests);
        $this->assertContains('Idempotency-Key: key-1-fee-1', $requests[1]['headers']);
        $row = $this->refunds->find_by_refundid('re_1');
        $this->assertSame(refund_repository::FEE_SUCCEEDED, $row->feestatus);
        $this->assertSame(600, (int)$row->applicationfeerefunded);
        $this->assertSame(600, refund_result::from_record($row)->applicationfeerefunded);
    }

    /**
     * A fee refund whose answer got lost is found at Stripe by its metadata and not made twice.
     */
    public function test_retry_finds_lost_fee_refund(): void {
        $this->paid_express_payment();
        $this->redirectHook(refund_application_fee::class, static fn(refund_application_fee $hook) => $hook->set_amount(600));
        $this->http->respond('POST', self::REFUNDS, $this->refund('re_1', 10000, 'succeeded', 10000, 0));
        $this->http->respond('POST', self::FEEREFUNDS, new \Stripe\Exception\ApiConnectionException('Simulated network failure'));
        $this->service()->refund(7, 'local_shopping_cart', 'main', '1234', 10000, 'Cancelled', 'key-1');
        $row = $this->refunds->find_by_refundid('re_1');
        $lost = array_merge($this->fee_refund('fr_lost', 600), ['metadata' => ['stripeconnect_refundid' => (string)$row->id]]);
        $this->http->respond('GET', self::FEEREFUNDS, $this->fee_refund_list([$lost]));

        $this->assertSame(0, $this->service()->retry_pending_fees());

        $this->assertCount(1, $this->http->requests_to('POST', self::FEEREFUNDS));
        $row = $this->refunds->find_by_refundid('re_1');
        $this->assertSame('fr_lost', $row->feerefundid);
        $this->assertSame(refund_repository::FEE_SUCCEEDED, $row->feestatus);
    }

    /**
     * A failed customer refund returns no fee.
     */
    public function test_failed_refund_returns_no_fee(): void {
        $this->paid_express_payment();
        $this->redirectHook(refund_application_fee::class, static fn(refund_application_fee $hook) => $hook->set_amount(600));
        $this->http->respond('POST', self::REFUNDS, $this->refund('re_1', 10000, 'failed', 0, 0));

        $result = $this->service()->refund(7, 'local_shopping_cart', 'main', '1234', 10000, 'Cancelled', 'key-1');

        $this->assertSame(refund_result::STATUS_FAILED, $result->status);
        $this->assertSame([], $this->http->requests_to('POST', self::FEEREFUNDS));
    }

    /**
     * A refund Stripe has not completed yet is reported and stored as pending.
     */
    public function test_pending_refund(): void {
        $this->paid_express_payment();
        $this->http->respond('POST', self::REFUNDS, $this->refund('re_1', 4000, 'pending', 4000, 0));

        $result = $this->service()->refund(7, 'local_shopping_cart', 'main', '1234', 4000, 'Partial', 'key-1');

        $this->assertSame(refund_result::STATUS_PENDING, $result->status);
        $this->assertSame(refund_repository::STATUS_PENDING, $this->refunds->find_by_refundid('re_1')->status);
    }

    /**
     * The same idempotency key returns the stored result without asking Stripe again.
     */
    public function test_repeated_call_returns_stored_result(): void {
        $this->paid_express_payment();
        $this->http->respond('POST', self::REFUNDS, $this->refund('re_1', 4000, 'succeeded', 4000, 0));
        $this->service()->refund(7, 'local_shopping_cart', 'main', '1234', 4000, 'Partial', 'key-1');

        $again = $this->service()->refund(7, 'local_shopping_cart', 'main', '1234', 4000, 'Partial', 'key-1');

        $this->assertSame(refund_result::STATUS_SUCCEEDED, $again->status);
        $this->assertSame('re_1', $again->refundid);
        $this->assertSame(4000, $again->reversedamount);
        $this->assertCount(1, $this->http->requests_to('POST', self::REFUNDS));
    }

    /**
     * A disputed payment is not refunded; Stripe is not called.
     */
    public function test_disputed_express_payment_is_refused(): void {
        $paymentid = $this->paid_express_payment();
        $this->payments->change_status($paymentid, payment_repository::STATUS_DISPUTED);

        $result = $this->service()->refund(7, 'local_shopping_cart', 'main', '1234', 4000, 'Partial', 'key-1');

        $this->assertSame(refund_result::STATUS_DISPUTED, $result->status);
        $this->assertNull($result->refundid);
        $this->assertSame([], $this->http->requests);
    }

    /**
     * Stripe errors are reported as status; a dispute Stripe knows about is reported as disputed.
     */
    public function test_stripe_errors_are_mapped(): void {
        $this->paid_express_payment();
        $invalid = \Stripe\Exception\InvalidRequestException::class;
        $this->http->respond_sequence('POST', self::REFUNDS, [
            $invalid::factory('Charge ch_1 has been disputed.', 400, null, null, null, 'charge_disputed'),
            $invalid::factory('Refund amount is greater than charge amount.', 400),
        ]);

        $disputed = $this->service()->refund(7, 'local_shopping_cart', 'main', '1234', 4000, 'Partial', 'key-1');
        $failed = $this->service()->refund(7, 'local_shopping_cart', 'main', '1234', 99999, 'Too much', 'key-2');

        $this->assertSame(refund_result::STATUS_DISPUTED, $disputed->status);
        $this->assertSame(refund_result::STATUS_FAILED, $failed->status);
        $this->assertStringContainsString('greater than charge amount', $failed->error);
        $this->assertNull($this->refunds->find_by_idempotencykey('key-1'));
        $this->assertNull($this->refunds->find_by_idempotencykey('key-2'));
    }

    /**
     * Payments of platform mode have no payment row; the PaymentIntent is found by its metadata.
     */
    public function test_platform_payment_is_found_by_metadata(): void {
        $this->http->respond('GET', self::SEARCH, $this->search_result([$this->paymentintent('pi_9', 'ch_9', false)]));
        $this->http->respond('POST', self::REFUNDS, $this->refund('re_9', 2500, 'succeeded', null, null, 'ch_9'));

        $result = $this->service()->refund(7, 'local_shopping_cart', 'main', '5678', 2500, 'Cancelled', 'key-9');

        $this->assertSame(refund_result::STATUS_SUCCEEDED, $result->status);
        $this->assertSame(0, $result->reversedamount);
        $this->assertSame(0, $result->applicationfeerefunded);

        $search = $this->http->requests_to('GET', self::SEARCH)[0]['params'];
        $this->assertSame(
            "metadata['component']:'local_shopping_cart' AND metadata['paymentarea']:'main' AND metadata['itemid']:'5678'" .
                " AND status:'succeeded'",
            $search['query']
        );
        $request = $this->http->requests_to('POST', self::REFUNDS)[0]['params'];
        $this->assertSame('ch_9', $request['charge']);
        $this->assertArrayNotHasKey('reverse_transfer', $request);
        $this->assertArrayNotHasKey('refund_application_fee', $request);

        $row = $this->refunds->find_by_refundid('re_9');
        $this->assertNull($row->paymentid);
        $this->assertSame('5678', $row->itemid);
        $this->assertSame('ch_9', $row->chargeid);
    }

    /**
     * The webhook of a paid express checkout got lost: the payment row is completed from Stripe before the refund, so
     * the provider's share is pulled back and the fee part returned (#2650).
     */
    public function test_lost_webhook_is_made_up_before_refund(): void {
        $paymentid = $this->open_express_payment();
        $this->redirectHook(refund_application_fee::class, static fn(refund_application_fee $hook) => $hook->set_amount(600));
        $this->http->respond('GET', self::SEARCH, $this->search_result([$this->express_paymentintent($paymentid)]));
        $this->http->respond('POST', self::REFUNDS, $this->refund('re_1', 10000, 'succeeded', 10000, 0));
        $this->http->respond('POST', self::FEEREFUNDS, $this->fee_refund('fr_1', 600));

        $result = $this->service()->refund(7, 'local_shopping_cart', 'main', '1234', 10000, 'Cancelled', 'key-1');

        $this->assertSame(refund_result::STATUS_SUCCEEDED, $result->status);
        $this->assertSame([10000, 600], [$result->reversedamount, $result->applicationfeerefunded]);
        $request = $this->http->requests_to('POST', self::REFUNDS)[0]['params'];
        $this->assertSame(['ch_1', 'true'], [$request['charge'], $request['reverse_transfer']]);
        $row = $this->payments->get($paymentid);
        $this->assertSame(payment_repository::STATUS_SUCCEEDED, $row->status);
        $this->assertSame(
            ['pi_1', 'ch_1', 'tr_1', 'fee_1'],
            [$row->paymentintentid, $row->chargeid, $row->transferid, $row->applicationfeeid]
        );
        $this->assertSame($paymentid, (int)$this->refunds->find_by_refundid('re_1')->paymentid);
    }

    /**
     * An express payment without a fitting payment row is never refunded plainly: the provider would keep the money.
     */
    public function test_express_payment_without_row_is_not_refunded(): void {
        $paymentid = $this->open_express_payment();
        $foreign = $this->express_paymentintent($paymentid);
        $foreign['metadata'] = ['stripeconnect_paymentid' => '999999'];
        $nometadata = $this->express_paymentintent($paymentid);
        $nometadata['metadata'] = [];
        $this->http->respond_sequence('GET', self::SEARCH, [$this->search_result([$foreign]), $this->search_result([$nometadata])]);

        foreach (['key-1', 'key-2'] as $key) {
            $result = $this->service()->refund(7, 'local_shopping_cart', 'main', '1234', 10000, 'Cancelled', $key);
            $this->assertSame(refund_result::STATUS_FAILED, $result->status);
        }

        $this->assertSame([], $this->http->requests_to('POST', self::REFUNDS));
        $this->assertSame(payment_repository::STATUS_OPEN, $this->payments->get($paymentid)->status);
    }

    /**
     * A lost webhook does not hide a dispute.
     */
    public function test_lost_webhook_of_disputed_payment(): void {
        $paymentid = $this->open_express_payment();
        $this->http->respond('GET', self::SEARCH, $this->search_result([$this->express_paymentintent($paymentid, true)]));

        $result = $this->service()->refund(7, 'local_shopping_cart', 'main', '1234', 10000, 'Cancelled', 'key-1');

        $this->assertSame(refund_result::STATUS_DISPUTED, $result->status);
        $this->assertSame(payment_repository::STATUS_DISPUTED, $this->payments->get($paymentid)->status);
        $this->assertSame([], $this->http->requests_to('POST', self::REFUNDS));
    }

    /**
     * Stripe does not find a payment of a recent open checkout yet: failed, so the caller retries; of an old one:
     * never paid online.
     */
    public function test_open_checkout_without_payment(): void {
        global $DB;
        $paymentid = $this->open_express_payment();
        $this->http->respond('GET', self::SEARCH, $this->search_result([]));

        $recent = $this->service()->refund(7, 'local_shopping_cart', 'main', '1234', 10000, 'Cancelled', 'key-1');
        $DB->set_field('local_stripeconnect_payment', 'timecreated', time() - 2 * DAYSECS, ['id' => $paymentid]);
        $old = $this->service()->refund(7, 'local_shopping_cart', 'main', '1234', 10000, 'Cancelled', 'key-1');

        $this->assertSame(refund_result::STATUS_FAILED, $recent->status);
        $this->assertSame(refund_result::STATUS_NOTFOUND, $old->status);
        $this->assertSame([], $this->http->requests_to('POST', self::REFUNDS));
    }

    /**
     * Values in the search query are escaped.
     */
    public function test_platform_search_escapes_values(): void {
        $this->http->respond('GET', self::SEARCH, $this->search_result([]));

        $this->service()->refund(7, 'local_shopping_cart', 'main', "12'34", 2500, 'Cancelled', 'key-9');

        $query = $this->http->requests_to('GET', self::SEARCH)[0]['params']['query'];
        $this->assertStringContainsString("metadata['itemid']:'12\\'34'", $query);
    }

    /**
     * Without a payment the caller gets a clear status.
     */
    public function test_unknown_payment(): void {
        $this->http->respond('GET', self::SEARCH, $this->search_result([]));

        $result = $this->service()->refund(7, 'local_shopping_cart', 'main', '5678', 2500, 'Cancelled', 'key-9');

        $this->assertSame(refund_result::STATUS_NOTFOUND, $result->status);
        $this->assertSame([], $this->http->requests_to('POST', self::REFUNDS));
    }

    /**
     * A disputed platform charge is not refunded.
     */
    public function test_disputed_platform_payment_is_refused(): void {
        $this->http->respond('GET', self::SEARCH, $this->search_result([$this->paymentintent('pi_9', 'ch_9', true)]));

        $result = $this->service()->refund(7, 'local_shopping_cart', 'main', '5678', 2500, 'Cancelled', 'key-9');

        $this->assertSame(refund_result::STATUS_DISPUTED, $result->status);
        $this->assertSame([], $this->http->requests_to('POST', self::REFUNDS));
    }

    /**
     * Network errors are reported as failed.
     */
    public function test_connection_error_is_reported_as_failed(): void {
        $this->http->respond('GET', self::SEARCH, new \Stripe\Exception\ApiConnectionException('Simulated network failure'));

        $result = $this->service()->refund(7, 'local_shopping_cart', 'main', '5678', 2500, 'Cancelled', 'key-9');

        $this->assertSame(refund_result::STATUS_FAILED, $result->status);
        $this->assertStringContainsString('Simulated network failure', $result->error);
    }

    /**
     * Amounts must be positive and an idempotency key is required.
     */
    public function test_invalid_arguments_are_refused(): void {
        try {
            $this->service()->refund(7, 'local_shopping_cart', 'main', '1234', 0, 'Nothing', 'key-1');
            $this->fail('A refund of 0 must be refused.');
        } catch (\coding_exception $e) {
            $this->assertStringContainsString('amount', $e->getMessage());
        }
        $this->expectException(\coding_exception::class);
        $this->service()->refund(7, 'local_shopping_cart', 'main', '1234', 100, 'No key', '');
    }

    /**
     * Creates a succeeded express payment of payment account 7 for cart 1234.
     *
     * @return int Payment row id
     */
    private function paid_express_payment(): int {
        $id = $this->open_express_payment();
        $this->payments->record_stripe_ids($id, [
            'checkoutsessionid' => 'cs_test_1',
            'paymentintentid' => 'pi_1',
            'chargeid' => 'ch_1',
            'transferid' => 'tr_1',
            'applicationfeeid' => 'fee_1',
        ]);
        $this->payments->change_status($id, payment_repository::STATUS_SUCCEEDED);
        return $id;
    }

    /**
     * Creates an express checkout of payment account 7 for cart 1234 that no webhook completed yet.
     *
     * @return int Payment row id
     */
    private function open_express_payment(): int {
        return $this->payments->create_open(
            7,
            'local_shopping_cart',
            'main',
            '1234',
            account_settings::MODE_EXPRESS,
            'acct_1Provider',
            10000,
            'EUR',
            749,
            false
        );
    }

    /**
     * Builds the paid PaymentIntent of an express checkout, as Stripe's search returns it.
     *
     * @param int $paymentid Payment row id in the metadata.
     * @param bool $disputed Whether the charge is disputed.
     * @return array
     */
    private function express_paymentintent(int $paymentid, bool $disputed = false): array {
        $intent = $this->paymentintent('pi_1', 'ch_1', $disputed);
        $intent['metadata'] = ['stripeconnect_paymentid' => (string)$paymentid, 'paymentaccountid' => '7'];
        $intent['transfer_data'] = ['destination' => 'acct_1Provider'];
        $intent['latest_charge'] += ['transfer' => 'tr_1', 'application_fee' => 'fee_1'];
        return $intent;
    }

    /**
     * Builds the service with a client provider for payment account 7.
     *
     * @return refund_service
     */
    private function service(): refund_service {
        $clients = $this->createMock(client_provider::class);
        $clients->method('get_client')->with(7)->willReturn(new StripeClient([
            'api_key' => 'sk_test_fake',
            'stripe_version' => stripe_helper::$apiversion,
        ]));
        $clients->method('is_livemode')->with(7)->willReturn(false);
        return new refund_service($this->payments, $this->refunds, $clients);
    }

    /**
     * Builds a Stripe refund response.
     *
     * @param string $id Refund id.
     * @param int $amount Refunded amount.
     * @param string $status Refund status.
     * @param int|null $reversed Reversed transfer amount, null without transfer.
     * @param int|null $feerefunded Application fee refunded in total, null without application fee.
     * @param string $chargeid Charge id.
     * @return array
     */
    private function refund(
        string $id,
        int $amount,
        string $status,
        ?int $reversed,
        ?int $feerefunded,
        string $chargeid = 'ch_1'
    ): array {
        $charge = ['id' => $chargeid, 'object' => 'charge', 'application_fee' => null];
        if ($feerefunded !== null) {
            $charge['application_fee'] = [
                'id' => 'fee_1',
                'object' => 'application_fee',
                'amount' => 749,
                'amount_refunded' => $feerefunded,
            ];
        }
        return [
            'id' => $id,
            'object' => 'refund',
            'amount' => $amount,
            'currency' => 'eur',
            'status' => $status,
            'charge' => $charge,
            'transfer_reversal' => $reversed === null ? null : [
                'id' => 'trr_' . $id,
                'object' => 'transfer_reversal',
                'amount' => $reversed,
            ],
        ];
    }

    /**
     * Builds a Stripe application fee refund response.
     *
     * @param string $id Fee refund id.
     * @param int $amount Refunded fee.
     * @return array
     */
    private function fee_refund(string $id, int $amount): array {
        return ['id' => $id, 'object' => 'fee_refund', 'amount' => $amount, 'currency' => 'eur', 'fee' => 'fee_1',
            'metadata' => []];
    }

    /**
     * Builds the list of the fee refunds of fee_1.
     *
     * @param array[] $refunds Fee refunds.
     * @return array
     */
    private function fee_refund_list(array $refunds): array {
        return ['object' => 'list', 'data' => $refunds, 'has_more' => false, 'url' => self::FEEREFUNDS];
    }

    /**
     * Builds a PaymentIntent with its latest charge.
     *
     * @param string $id PaymentIntent id.
     * @param string $chargeid Charge id.
     * @param bool $disputed Whether the charge is disputed.
     * @return array
     */
    private function paymentintent(string $id, string $chargeid, bool $disputed): array {
        return [
            'id' => $id,
            'object' => 'payment_intent',
            'currency' => 'eur',
            'livemode' => false,
            'latest_charge' => ['id' => $chargeid, 'object' => 'charge', 'disputed' => $disputed],
        ];
    }

    /**
     * Builds a Stripe search result.
     *
     * @param array $data Found objects.
     * @return array
     */
    private function search_result(array $data): array {
        return ['object' => 'search_result', 'data' => $data, 'has_more' => false, 'url' => self::SEARCH];
    }
}
