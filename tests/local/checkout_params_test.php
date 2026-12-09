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
 * Tests for the Stripe Connect parameters of a Checkout Session.
 *
 * @package    local_stripeconnect
 * @category   test
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

declare(strict_types=1);

namespace local_stripeconnect\local;

use local_stripeconnect\event\checkout_refused;
use local_stripeconnect\hook\application_fee;
use local_stripeconnect\hook\excluded_payment_methods;
use paygw_stripe\hook\checkout_session_params;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Tests for checkout_params.
 */
#[CoversClass(checkout_params::class)]
#[CoversClass(checkout_refused::class)]
final class checkout_params_test extends \advanced_testcase {
    /** @var int Payment account of the provider. */
    private int $paymentaccountid;

    /**
     * Creates a payment account with the Stripe gateway.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        /** @var \core_payment_generator $generator */
        $generator = $this->getDataGenerator()->get_plugin_generator('core_payment');
        $this->paymentaccountid = (int)$generator->create_payment_account(['gateways' => 'stripe'])->get('id');
    }

    /**
     * Without Connect settings (mode platform) nothing changes and Stripe is not asked.
     */
    public function test_platform_mode_changes_nothing(): void {
        global $DB;
        $reader = $this->createMock(connected_account_reader::class);
        $reader->expects($this->never())->method('read');
        $hook = $this->hook();

        $this->checkout($reader)->apply($hook);

        $this->assertSame($this->base_params(), $hook->get_params());
        $this->assertSame(0, $DB->count_records('local_stripeconnect_payment'));
    }

    /**
     * In mode express the session becomes a destination charge with application fee, descriptor suffix and metadata.
     */
    public function test_express_mode_adds_destination_charge(): void {
        global $DB;
        $this->set_express('acct_1Provider');
        $this->redirectHook(application_fee::class, static fn(application_fee $hook) => $hook->set_fee(749));
        $this->redirectHook(
            excluded_payment_methods::class,
            static fn(excluded_payment_methods $hook) => $hook->exclude('paypal')
        );
        $hook = $this->hook();

        $this->checkout($this->reader(true, 'Yoga Anna'))->apply($hook);

        $params = $hook->get_params();
        $record = $DB->get_record('local_stripeconnect_payment', [], '*', MUST_EXIST);
        $intent = $params['payment_intent_data'];
        $this->assertSame(['destination' => 'acct_1Provider'], $intent['transfer_data']);
        $this->assertSame(749, $intent['application_fee_amount']);
        $this->assertSame('Yoga Anna', $intent['statement_descriptor_suffix']);
        $this->assertArrayNotHasKey('on_behalf_of', $intent);
        $this->assertSame(['paypal'], $params['excluded_payment_method_types']);

        // Existing metadata is kept; the payment row id and payment account are added in both places.
        foreach ([$params['metadata'], $intent['metadata']] as $metadata) {
            $this->assertSame('1234', $metadata['itemid']);
            $this->assertSame((string)$record->id, $metadata['stripeconnect_paymentid']);
            $this->assertSame((string)$this->paymentaccountid, $metadata['paymentaccountid']);
        }

        // Unrelated parameters stay as they were.
        $this->assertSame('payment', $params['mode']);
        $this->assertSame('pmc_123', $params['payment_method_configuration']);

        $this->assertSame($this->paymentaccountid, (int)$record->paymentaccountid);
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
    }

    /**
     * A fee of zero is valid; no application_fee_amount is sent then.
     */
    public function test_express_mode_with_zero_fee(): void {
        global $DB;
        $this->set_express('acct_1Provider');
        $this->redirectHook(application_fee::class, static fn(application_fee $hook) => $hook->set_fee(0));
        $hook = $this->hook();

        $this->checkout($this->reader(true, 'Yoga Anna'))->apply($hook);

        $intent = $hook->get_params()['payment_intent_data'];
        $this->assertSame(['destination' => 'acct_1Provider'], $intent['transfer_data']);
        $this->assertArrayNotHasKey('application_fee_amount', $intent);
        $this->assertSame(0, (int)$DB->get_field('local_stripeconnect_payment', 'applicationfeeamount', []));
    }

    /**
     * Amounts are converted to cents without float errors.
     */
    public function test_express_mode_converts_amount_to_cents(): void {
        global $DB;
        $this->set_express('acct_1Provider');
        $this->redirectHook(application_fee::class, static fn(application_fee $hook) => $hook->set_fee(100));

        $this->checkout($this->reader(true, 'Yoga Anna'))->apply($this->hook(19.99));

        $this->assertSame(1999, (int)$DB->get_field('local_stripeconnect_payment', 'amount', []));
    }

    /**
     * Excluded payment methods are merged with already excluded ones, without duplicates.
     */
    public function test_express_mode_merges_excluded_payment_methods(): void {
        $this->set_express('acct_1Provider');
        $this->redirectHook(application_fee::class, static fn(application_fee $hook) => $hook->set_fee(749));
        $this->redirectHook(excluded_payment_methods::class, static function (excluded_payment_methods $hook): void {
            $hook->exclude('paypal');
            $hook->exclude('klarna');
        });
        $params = $this->base_params();
        $params['excluded_payment_method_types'] = ['klarna', 'alipay'];
        $hook = $this->hook(100.0, $params);

        $this->checkout($this->reader(true, 'Yoga Anna'))->apply($hook);

        $this->assertSame(['klarna', 'alipay', 'paypal'], $hook->get_params()['excluded_payment_method_types']);
    }

    /**
     * Promotion codes and discounts are switched off, because the fee and the payment row keep the full price (#2905).
     */
    public function test_express_mode_switches_off_promotion_codes(): void {
        $this->set_express('acct_1Provider');
        $this->redirectHook(application_fee::class, static fn(application_fee $hook) => $hook->set_fee(749));
        $params = $this->base_params();
        $params['allow_promotion_codes'] = true;
        $params['discounts'] = [['coupon' => 'SUMMER']];
        $hook = $this->hook(100.0, $params);

        $this->checkout($this->reader(true, 'Yoga Anna'))->apply($hook);

        $this->assertFalse($hook->get_params()['allow_promotion_codes']);
        $this->assertArrayNotHasKey('discounts', $hook->get_params());
    }

    /**
     * Without exclusions no excluded_payment_method_types parameter is sent.
     */
    public function test_express_mode_without_exclusions(): void {
        $this->set_express('acct_1Provider');
        $this->redirectHook(application_fee::class, static fn(application_fee $hook) => $hook->set_fee(749));
        $this->redirectHook(excluded_payment_methods::class, static fn(excluded_payment_methods $hook) => null);
        $hook = $this->hook();

        $this->checkout($this->reader(true, 'Yoga Anna'))->apply($hook);

        $this->assertArrayNotHasKey('excluded_payment_method_types', $hook->get_params());
    }

    /**
     * The live flag of the payment account's key is stored.
     */
    public function test_express_mode_stores_livemode(): void {
        global $DB;
        $this->set_express('acct_1Provider');
        $this->redirectHook(application_fee::class, static fn(application_fee $hook) => $hook->set_fee(749));

        $this->checkout($this->reader(true, 'Yoga Anna'), true)->apply($this->hook());

        $this->assertSame(1, (int)$DB->get_field('local_stripeconnect_payment', 'livemode', []));
    }

    /**
     * The display name is shortened to Stripe's allowed characters and length.
     *
     * @param string|null $displayname Display name of the connected account.
     * @param string|null $expected Expected suffix, null if none is sent.
     */
    #[DataProvider('descriptor_provider')]
    public function test_express_mode_descriptor_suffix(?string $displayname, ?string $expected): void {
        $this->set_express('acct_1Provider');
        $this->redirectHook(application_fee::class, static fn(application_fee $hook) => $hook->set_fee(749));
        $hook = $this->hook();

        $this->checkout($this->reader(true, $displayname))->apply($hook);

        $intent = $hook->get_params()['payment_intent_data'];
        if ($expected === null) {
            $this->assertArrayNotHasKey('statement_descriptor_suffix', $intent);
        } else {
            $this->assertSame($expected, $intent['statement_descriptor_suffix']);
        }
    }

    /**
     * Display names and the expected descriptor suffix.
     *
     * @return array
     */
    public static function descriptor_provider(): array {
        return [
            'short name' => ['Yoga Anna', 'Yoga Anna'],
            'long name is cut, trailing space removed' => ['Yoga & Pilates Studio', 'Yoga & Pi'],
            'umlauts are transliterated' => ['Über Yoga', 'Uber Yoga'],
            'forbidden characters are removed' => ['<Anna\'s> "Yoga"*', 'Annas Yog'],
            'no letters left' => ['12345', null],
            'only forbidden characters' => ['<*>', null],
            'no display name' => [null, null],
        ];
    }

    /**
     * Without an answer from the application_fee hook the checkout is refused (fail closed).
     */
    public function test_express_mode_without_fee_is_refused(): void {
        $this->set_express('acct_1Provider');
        $this->redirectHook(application_fee::class, static fn(application_fee $hook) => null);
        $reader = $this->createMock(connected_account_reader::class);
        $reader->expects($this->never())->method('read');

        $this->assert_refused($reader, checkout_params::REASON_NOAPPLICATIONFEE);
    }

    /**
     * A callback can refuse the checkout (e.g. the seller may not sell); the refusal wins over a fee.
     */
    public function test_express_mode_refused_by_callback(): void {
        $this->set_express('acct_1Provider');
        $this->redirectHook(application_fee::class, static function (application_fee $hook): void {
            $hook->set_fee(749);
            $hook->refuse('provider cannot sell: notactive');
        });
        $reader = $this->createMock(connected_account_reader::class);
        $reader->expects($this->never())->method('read');

        $this->assert_refused($reader, checkout_params::REASON_REFUSEDBYCALLBACK);
    }

    /**
     * An Express account without active transfers capability cannot receive the money.
     */
    public function test_express_mode_with_inactive_transfers_is_refused(): void {
        $this->set_express('acct_1Provider');
        $this->redirectHook(application_fee::class, static fn(application_fee $hook) => $hook->set_fee(749));

        $this->assert_refused($this->reader(false, 'Yoga Anna'), checkout_params::REASON_TRANSFERSINACTIVE);
    }

    /**
     * If Stripe cannot be asked about the account, the checkout is refused.
     */
    public function test_express_mode_with_unreachable_account_is_refused(): void {
        $this->set_express('acct_1Provider');
        $this->redirectHook(application_fee::class, static fn(application_fee $hook) => $hook->set_fee(749));
        $reader = $this->createMock(connected_account_reader::class);
        $reader->method('read')->willThrowException(
            new \moodle_exception('error_connectedaccountunavailable', 'local_stripeconnect', '', 'acct_1Provider')
        );

        $this->assert_refused($reader, checkout_params::REASON_ACCOUNTUNAVAILABLE);
    }

    /**
     * Mode express without a stored Express account is refused.
     */
    public function test_express_mode_without_express_account_is_refused(): void {
        account_settings::load($this->paymentaccountid)->set_mode(account_settings::MODE_EXPRESS);
        $reader = $this->createMock(connected_account_reader::class);
        $reader->expects($this->never())->method('read');

        $this->assert_refused($reader, checkout_params::REASON_NOEXPRESSACCOUNT);
    }

    /**
     * Applies the checkout, expects the neutral customer error, an admin event, and no payment row.
     *
     * @param connected_account_reader $reader
     * @param string $reason Expected refusal reason.
     */
    private function assert_refused(connected_account_reader $reader, string $reason): void {
        global $DB;
        $sink = $this->redirectEvents();
        $hook = $this->hook();

        try {
            $this->checkout($reader)->apply($hook);
            $this->fail('The checkout must be refused.');
        } catch (\moodle_exception $e) {
            $this->assertSame('error_checkoutunavailable', $e->errorcode);
            $this->assertStringContainsString($reason, (string)$e->debuginfo);
        }

        $events = array_values(array_filter($sink->get_events(), static fn($event) => $event instanceof checkout_refused));
        $sink->close();
        $this->assertCount(1, $events);
        $this->assertSame($reason, $events[0]->other['reason']);
        $this->assertSame($this->paymentaccountid, (int)$events[0]->other['paymentaccountid']);
        $this->assertSame('1234', $events[0]->other['itemid']);
        $this->assertStringContainsString($reason, $events[0]->get_description());

        $this->assertSame(0, $DB->count_records('local_stripeconnect_payment'));
        $this->assertSame($this->base_params(), $hook->get_params());
    }

    /**
     * Stores mode express with an Express account.
     *
     * @param string $accountid
     */
    private function set_express(string $accountid): void {
        $settings = account_settings::load($this->paymentaccountid);
        $settings->set_expressaccount($accountid);
        $settings->set_mode(account_settings::MODE_EXPRESS);
    }

    /**
     * Builds the class under test.
     *
     * @param connected_account_reader $reader
     * @param bool $livemode Whether the payment account uses a live key.
     * @return checkout_params
     */
    private function checkout(connected_account_reader $reader, bool $livemode = false): checkout_params {
        $clients = $this->createMock(client_provider::class);
        $clients->method('is_livemode')->willReturn($livemode);
        return new checkout_params($reader, new payment_repository(), $clients);
    }

    /**
     * Builds a reader that returns the given account state.
     *
     * @param bool $transfersactive
     * @param string|null $displayname
     * @return connected_account_reader
     */
    private function reader(bool $transfersactive, ?string $displayname): connected_account_reader {
        $reader = $this->createMock(connected_account_reader::class);
        $reader->method('read')->willReturn(new connected_account('acct_1Provider', $transfersactive, $displayname));
        return $reader;
    }

    /**
     * Builds the paygw_stripe hook for a cart checkout.
     *
     * @param float $amount
     * @param array|null $params Session parameters, default base_params().
     * @return checkout_session_params
     */
    private function hook(float $amount = 100.0, ?array $params = null): checkout_session_params {
        return new checkout_session_params(
            $this->paymentaccountid,
            'local_shopping_cart',
            'main',
            '1234',
            $amount,
            'EUR',
            $params ?? $this->base_params()
        );
    }

    /**
     * Session parameters as paygw_stripe builds them (shortened).
     *
     * @return array
     */
    private function base_params(): array {
        return [
            'mode' => 'payment',
            'payment_method_configuration' => 'pmc_123',
            'metadata' => ['component' => 'local_shopping_cart', 'paymentarea' => 'main', 'itemid' => '1234'],
            'payment_intent_data' => [
                'metadata' => ['component' => 'local_shopping_cart', 'paymentarea' => 'main', 'itemid' => '1234'],
            ],
        ];
    }
}
