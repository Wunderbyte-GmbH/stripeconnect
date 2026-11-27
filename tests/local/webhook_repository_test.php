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
 * Tests for the registered Stripe webhook endpoints.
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
 * Tests for webhook_repository.
 */
#[CoversClass(webhook_repository::class)]
final class webhook_repository_test extends \advanced_testcase {
    /**
     * Resets the database after each test.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
    }

    /**
     * Nothing is found before an endpoint was saved.
     */
    public function test_find_without_endpoint_returns_null(): void {
        $repository = new webhook_repository();

        $this->assertNull($repository->find(webhook_repository::ENDPOINT_PLATFORM, false));
        $this->assertNull($repository->find(webhook_repository::ENDPOINT_CONNECT, true));
    }

    /**
     * A saved endpoint is found by type and mode, test and live are kept apart.
     */
    public function test_save_and_find_per_endpoint_and_mode(): void {
        $repository = new webhook_repository();

        $repository->save(webhook_repository::ENDPOINT_PLATFORM, false, 'we_1Test', 'whsec_test', 7);
        $repository->save(webhook_repository::ENDPOINT_PLATFORM, true, 'we_1Live', 'whsec_live', 7);
        $repository->save(webhook_repository::ENDPOINT_CONNECT, false, 'we_1Connect', 'whsec_connect', 7);

        $test = $repository->find(webhook_repository::ENDPOINT_PLATFORM, false);
        $this->assertSame('we_1Test', $test->endpointid);
        $this->assertSame('whsec_test', $test->secret);
        $this->assertSame(7, (int)$test->paymentaccountid);
        $this->assertSame(0, (int)$test->livemode);
        $this->assertGreaterThan(0, (int)$test->timecreated);

        $this->assertSame('we_1Live', $repository->find(webhook_repository::ENDPOINT_PLATFORM, true)->endpointid);
        $this->assertSame('we_1Connect', $repository->find(webhook_repository::ENDPOINT_CONNECT, false)->endpointid);
        $this->assertNull($repository->find(webhook_repository::ENDPOINT_CONNECT, true));
    }

    /**
     * Saving again for the same endpoint and mode replaces the row instead of adding one.
     */
    public function test_save_replaces_existing_endpoint(): void {
        global $DB;
        $repository = new webhook_repository();

        $repository->save(webhook_repository::ENDPOINT_PLATFORM, false, 'we_1Old', 'whsec_old', 7);
        $repository->save(webhook_repository::ENDPOINT_PLATFORM, false, 'we_1New', 'whsec_new', 8);

        $this->assertSame(1, $DB->count_records('local_stripeconnect_webhook'));
        $record = $repository->find(webhook_repository::ENDPOINT_PLATFORM, false);
        $this->assertSame('we_1New', $record->endpointid);
        $this->assertSame('whsec_new', $record->secret);
        $this->assertSame(8, (int)$record->paymentaccountid);
    }

    /**
     * Unknown endpoint types are refused.
     */
    public function test_rejects_unknown_endpoint(): void {
        $this->expectException(\coding_exception::class);
        (new webhook_repository())->save('payments', false, 'we_1Test', 'whsec_test', 7);
    }

    /**
     * Deleting removes only the given endpoint and mode.
     */
    public function test_delete(): void {
        $repository = new webhook_repository();
        $repository->save(webhook_repository::ENDPOINT_PLATFORM, false, 'we_1Test', 'whsec_test', 7);
        $repository->save(webhook_repository::ENDPOINT_CONNECT, false, 'we_1Connect', 'whsec_connect', 7);

        $repository->delete(webhook_repository::ENDPOINT_PLATFORM, false);

        $this->assertNull($repository->find(webhook_repository::ENDPOINT_PLATFORM, false));
        $this->assertNotNull($repository->find(webhook_repository::ENDPOINT_CONNECT, false));
    }
}
