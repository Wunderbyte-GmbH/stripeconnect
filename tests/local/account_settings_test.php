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
 * Tests for the Stripe Connect settings per payment account.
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
 * Tests for account_settings.
 */
#[CoversClass(account_settings::class)]
final class account_settings_test extends \advanced_testcase {
    /**
     * Resets the database after each test.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
    }

    /**
     * A payment account without stored settings behaves as platform account; nothing is written.
     */
    public function test_load_without_row_returns_platform_defaults(): void {
        global $DB;
        $paymentaccountid = $this->create_payment_account();

        $settings = account_settings::load($paymentaccountid);

        $this->assertSame($paymentaccountid, $settings->get_paymentaccountid());
        $this->assertSame(account_settings::MODE_PLATFORM, $settings->get_mode());
        $this->assertFalse($settings->is_express());
        $this->assertNull($settings->get_expressaccount());
        $this->assertNull($settings->get_standardaccount());
        $this->assertFalse($DB->record_exists('local_stripeconnect_account', ['paymentaccountid' => $paymentaccountid]));
    }

    /**
     * Setting the mode persists it, with timestamps and without personal data.
     */
    public function test_set_mode_persists(): void {
        global $DB;
        $paymentaccountid = $this->create_payment_account();

        account_settings::load($paymentaccountid)->set_mode(account_settings::MODE_EXPRESS);

        $reloaded = account_settings::load($paymentaccountid);
        $this->assertSame(account_settings::MODE_EXPRESS, $reloaded->get_mode());
        $this->assertTrue($reloaded->is_express());
        $record = $DB->get_record('local_stripeconnect_account', ['paymentaccountid' => $paymentaccountid], '*', MUST_EXIST);
        $this->assertObjectNotHasProperty('usermodified', $record);
        $this->assertGreaterThan(0, (int)$record->timecreated);
        $this->assertGreaterThan(0, (int)$record->timemodified);
    }

    /**
     * Setting the mode twice keeps one row per payment account.
     */
    public function test_set_mode_twice_keeps_one_row(): void {
        global $DB;
        $paymentaccountid = $this->create_payment_account();

        account_settings::load($paymentaccountid)->set_mode(account_settings::MODE_EXPRESS);
        account_settings::load($paymentaccountid)->set_mode(account_settings::MODE_PLATFORM);

        $this->assertSame(1, $DB->count_records('local_stripeconnect_account', ['paymentaccountid' => $paymentaccountid]));
        $this->assertSame(account_settings::MODE_PLATFORM, account_settings::load($paymentaccountid)->get_mode());
    }

    /**
     * An unknown mode is refused.
     */
    public function test_set_mode_rejects_invalid_mode(): void {
        $paymentaccountid = $this->create_payment_account();

        $this->expectException(\moodle_exception::class);
        $this->expectExceptionMessage(get_string('error_invalidmode', 'local_stripeconnect', 'something'));
        account_settings::load($paymentaccountid)->set_mode('something');
    }

    /**
     * Settings can only be stored for an existing payment account.
     */
    public function test_set_mode_rejects_unknown_payment_account(): void {
        $this->expectException(\moodle_exception::class);
        $this->expectExceptionMessage(get_string('error_invalidpaymentaccount', 'local_stripeconnect', 987654));
        account_settings::load(987654)->set_mode(account_settings::MODE_EXPRESS);
    }

    /**
     * The Express account is stored and can be found again by its Stripe id.
     */
    public function test_set_expressaccount_persists_and_can_be_found(): void {
        $paymentaccountid = $this->create_payment_account();

        account_settings::load($paymentaccountid)->set_expressaccount('acct_1TestExpress');

        $this->assertSame('acct_1TestExpress', account_settings::load($paymentaccountid)->get_expressaccount());
        $found = account_settings::find_by_expressaccount('acct_1TestExpress');
        $this->assertNotNull($found);
        $this->assertSame($paymentaccountid, $found->get_paymentaccountid());
        $this->assertNull(account_settings::find_by_expressaccount('acct_1Unknown'));
    }

    /**
     * Ids that do not look like Stripe account ids are refused.
     */
    public function test_set_expressaccount_rejects_invalid_id(): void {
        $paymentaccountid = $this->create_payment_account();

        $this->expectException(\moodle_exception::class);
        $this->expectExceptionMessage(get_string('error_invalidaccountid', 'local_stripeconnect', 'cus_123'));
        account_settings::load($paymentaccountid)->set_expressaccount('cus_123');
    }

    /**
     * An existing Express account is only replaced with explicit confirmation; the same id again is fine.
     */
    public function test_set_expressaccount_replacement_needs_confirmation(): void {
        $paymentaccountid = $this->create_payment_account();
        account_settings::load($paymentaccountid)->set_expressaccount('acct_1First');

        // Same id again: no error, nothing changes.
        account_settings::load($paymentaccountid)->set_expressaccount('acct_1First');
        $this->assertSame('acct_1First', account_settings::load($paymentaccountid)->get_expressaccount());

        // Different id without confirmation: refused, old id kept.
        try {
            account_settings::load($paymentaccountid)->set_expressaccount('acct_1Second');
            $this->fail('Replacing the Express account without confirmation must be refused.');
        } catch (\moodle_exception $e) {
            $this->assertSame('error_expressaccountalreadyset', $e->errorcode);
        }
        $this->assertSame('acct_1First', account_settings::load($paymentaccountid)->get_expressaccount());

        // Different id with confirmation: replaced.
        account_settings::load($paymentaccountid)->set_expressaccount('acct_1Second', true);
        $this->assertSame('acct_1Second', account_settings::load($paymentaccountid)->get_expressaccount());
    }

    /**
     * One Stripe account can never be assigned to two payment accounts.
     */
    public function test_set_expressaccount_rejects_account_of_other_payment_account(): void {
        $first = $this->create_payment_account();
        $second = $this->create_payment_account();
        account_settings::load($first)->set_expressaccount('acct_1Shared');

        try {
            account_settings::load($second)->set_expressaccount('acct_1Shared', true);
            $this->fail('Assigning a Stripe account of another payment account must be refused.');
        } catch (\moodle_exception $e) {
            $this->assertSame('error_expressaccountinuse', $e->errorcode);
        }
        $this->assertNull(account_settings::load($second)->get_expressaccount());
    }

    /**
     * Changing the mode never removes the Express account.
     */
    public function test_set_mode_keeps_expressaccount(): void {
        $paymentaccountid = $this->create_payment_account();
        $settings = account_settings::load($paymentaccountid);
        $settings->set_expressaccount('acct_1Kept');
        $settings->set_mode(account_settings::MODE_EXPRESS);

        account_settings::load($paymentaccountid)->set_mode(account_settings::MODE_PLATFORM);

        $this->assertSame('acct_1Kept', account_settings::load($paymentaccountid)->get_expressaccount());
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
