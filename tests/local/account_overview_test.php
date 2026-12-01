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
 * Tests for the admin overview of the Connect settings per payment account.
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
 * Tests for account_overview.
 */
#[CoversClass(account_overview::class)]
final class account_overview_test extends \advanced_testcase {
    /**
     * Resets the database after each test.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
    }

    /**
     * Every payment account is listed; accounts without stored settings show as platform.
     */
    public function test_rows_list_every_payment_account(): void {
        $express = $this->create_payment_account('Yoga Anna');
        $platform = $this->create_payment_account('Platform');
        account_settings::load($express)->set_mode(account_settings::MODE_EXPRESS);
        account_settings::load($express)->set_expressaccount('acct_123');

        $rows = $this->rows_by_id();

        $this->assertCount(2, $rows);
        $this->assertSame('Yoga Anna', $rows[$express]->name);
        $this->assertSame(account_settings::MODE_EXPRESS, $rows[$express]->mode);
        $this->assertSame('acct_123', $rows[$express]->expressaccount);
        $this->assertGreaterThan(0, $rows[$express]->timemodified);

        $this->assertSame('Platform', $rows[$platform]->name);
        $this->assertSame(account_settings::MODE_PLATFORM, $rows[$platform]->mode);
        $this->assertNull($rows[$platform]->expressaccount);
        $this->assertNull($rows[$platform]->standardaccount);
        $this->assertNull($rows[$platform]->timemodified);
    }

    /**
     * Disabled and archived payment accounts are listed with their state, so support sees where held money is.
     */
    public function test_rows_show_disabled_and_archived_accounts(): void {
        $disabled = $this->create_payment_account('Disabled', ['enabled' => 0]);
        $archived = $this->create_payment_account('Archived', ['archived' => 1]);

        $rows = $this->rows_by_id();

        $this->assertFalse($rows[$disabled]->enabled);
        $this->assertFalse($rows[$disabled]->archived);
        $this->assertTrue($rows[$archived]->archived);
    }

    /**
     * Rows are sorted by payment account name.
     */
    public function test_rows_sorted_by_name(): void {
        $this->create_payment_account('Zumba Zoe');
        $this->create_payment_account('Ayurveda Ali');

        $names = array_map(static fn(\stdClass $row): string => $row->name, account_overview::rows());

        $this->assertSame(['Ayurveda Ali', 'Zumba Zoe'], $names);
    }

    /**
     * Without payment accounts there are no rows.
     */
    public function test_rows_empty(): void {
        $this->assertSame([], account_overview::rows());
    }

    /**
     * Returns the overview rows keyed by payment account id.
     *
     * @return \stdClass[]
     */
    private function rows_by_id(): array {
        $rows = [];
        foreach (account_overview::rows() as $row) {
            $rows[$row->paymentaccountid] = $row;
        }
        return $rows;
    }

    /**
     * Creates a payment account.
     *
     * @param string $name
     * @param array $data Further account values.
     * @return int Payment account id.
     */
    private function create_payment_account(string $name, array $data = []): int {
        /** @var \core_payment_generator $generator */
        $generator = $this->getDataGenerator()->get_plugin_generator('core_payment');
        return (int)$generator->create_payment_account(['name' => $name] + $data)->get('id');
    }
}
