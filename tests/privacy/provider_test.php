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
 * Tests for the privacy provider of local_stripeconnect.
 *
 * @package    local_stripeconnect
 * @category   test
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

declare(strict_types=1);

namespace local_stripeconnect\privacy;

use core_privacy\local\metadata\collection;
use core_privacy\local\metadata\types\database_table;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;
use local_stripeconnect\local\event_store;
use local_stripeconnect\local\webhook_repository;
use PHPUnit\Framework\Attributes\CoversClass;
use Stripe\Event;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/payment/gateway/stripe/.extlib/stripe-php/init.php');

/**
 * Tests for provider.
 */
#[CoversClass(provider::class)]
final class provider_test extends \core_privacy\tests\provider_testcase {
    /**
     * The webhook payloads are declared with their fields.
     */
    public function test_get_metadata_declares_event_payloads(): void {
        $collection = provider::get_metadata(new collection('local_stripeconnect'));

        $tables = array_filter($collection->get_collection(), static fn($item) => $item instanceof database_table);
        $this->assertCount(1, $tables);
        $table = reset($tables);
        $this->assertSame('local_stripeconnect_event', $table->get_name());
        $this->assertSame(['payload', 'timecreated'], array_keys($table->get_privacy_fields()));
        $this->assertNotEmpty(get_string($table->get_summary(), 'local_stripeconnect'));
        foreach ($table->get_privacy_fields() as $identifier) {
            $this->assertNotEmpty(get_string($identifier, 'local_stripeconnect'));
        }
    }

    /**
     * The plugin passes Moodle's privacy compliance check.
     */
    public function test_component_is_compliant(): void {
        $this->assertTrue((new \core_privacy\manager())->component_is_compliant('local_stripeconnect'));
    }

    /**
     * Payloads are not linked to a Moodle user: no contexts, users, export or deletion; payloads stay until the task.
     */
    public function test_payloads_are_not_linked_to_users(): void {
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user(['email' => 'customer@example.com']);
        $store = new event_store();
        $id = $store->begin($this->event(), webhook_repository::ENDPOINT_PLATFORM, '{"customer_email":"customer@example.com"}');
        $system = \context_system::instance();

        $this->assertSame([], provider::get_contexts_for_userid((int)$user->id)->get_contextids());

        $userlist = new userlist($system, 'local_stripeconnect');
        provider::get_users_in_context($userlist);
        $this->assertSame([], $userlist->get_userids());

        provider::export_user_data(new approved_contextlist($user, 'local_stripeconnect', [$system->id]));
        $this->assertFalse(writer::with_context($system)->has_any_data());

        provider::delete_data_for_user(new approved_contextlist($user, 'local_stripeconnect', [$system->id]));
        provider::delete_data_for_users(new approved_userlist($system, 'local_stripeconnect', [(int)$user->id]));
        provider::delete_data_for_all_users_in_context($system);
        $this->assertNotNull($store->get($id)->payload);
    }

    /**
     * Builds a checkout event.
     *
     * @return Event
     */
    private function event(): Event {
        return Event::constructFrom([
            'id' => 'evt_1',
            'object' => 'event',
            'type' => 'checkout.session.completed',
            'livemode' => false,
            'data' => ['object' => ['id' => 'cs_test_1', 'object' => 'checkout.session']],
        ]);
    }
}
