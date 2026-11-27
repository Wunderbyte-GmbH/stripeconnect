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

namespace local_stripeconnect\local;

use stdClass;
use Stripe\Event;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/payment/gateway/stripe/.extlib/stripe-php/init.php');

/**
 * Stores received Stripe webhook events so that every event is processed only once.
 *
 * Stripe delivers events at least once. Finished events (processed, ignored) are skipped,
 * interrupted or failed events are processed again on the next delivery.
 *
 * @package    local_stripeconnect
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class event_store {
    /** @var string Stored, processing not finished. */
    public const STATUS_RECEIVED = 'received';
    /** @var string Processed successfully. */
    public const STATUS_PROCESSED = 'processed';
    /** @var string Not relevant for local_stripeconnect (e.g. unknown connected account). */
    public const STATUS_IGNORED = 'ignored';
    /** @var string Processing failed, Stripe will retry. */
    public const STATUS_FAILED = 'failed';

    /** @var string Table name. */
    private const TABLE = 'local_stripeconnect_event';

    /**
     * Stores an event before processing.
     *
     * @param Event $event Verified Stripe event.
     * @param string $endpoint webhook_repository::ENDPOINT_PLATFORM or ENDPOINT_CONNECT.
     * @param string $payload Raw request body.
     * @return int|null Id of the row to process, or null if the event was already finished.
     */
    public function begin(Event $event, string $endpoint, string $payload): ?int {
        global $DB;
        if (!in_array($endpoint, [webhook_repository::ENDPOINT_PLATFORM, webhook_repository::ENDPOINT_CONNECT], true)) {
            throw new \coding_exception("Unknown webhook endpoint '{$endpoint}'.");
        }

        $existing = $DB->get_record(self::TABLE, ['eventid' => $event->id]);
        if (!$existing) {
            try {
                return (int)$DB->insert_record(self::TABLE, (object)[
                    'eventid' => $event->id,
                    'type' => $event->type,
                    'endpoint' => $endpoint,
                    'account' => $event->account ?? null,
                    'objectid' => $event->data->object->id ?? null,
                    'livemode' => $event->livemode ? 1 : 0,
                    'status' => self::STATUS_RECEIVED,
                    'payload' => $payload,
                    'timecreated' => time(),
                ]);
            } catch (\dml_write_exception $e) {
                // A parallel delivery of the same event stored it first.
                $existing = $DB->get_record(self::TABLE, ['eventid' => $event->id], '*', MUST_EXIST);
            }
        }

        if (in_array($existing->status, [self::STATUS_PROCESSED, self::STATUS_IGNORED], true)) {
            return null;
        }
        $DB->update_record(self::TABLE, (object)[
            'id' => $existing->id,
            'status' => self::STATUS_RECEIVED,
            'payload' => $payload,
            'timeprocessed' => null,
        ]);
        return (int)$existing->id;
    }

    /**
     * Sets the final status of an event.
     *
     * @param int $id Row id returned by begin().
     * @param string $status STATUS_PROCESSED, STATUS_IGNORED or STATUS_FAILED.
     */
    public function finish(int $id, string $status): void {
        global $DB;
        if (!in_array($status, [self::STATUS_PROCESSED, self::STATUS_IGNORED, self::STATUS_FAILED], true)) {
            throw new \coding_exception("Invalid final event status '{$status}'.");
        }
        $DB->update_record(self::TABLE, (object)['id' => $id, 'status' => $status, 'timeprocessed' => time()]);
    }

    /**
     * Returns a stored event.
     *
     * @param int $id
     * @return stdClass|null
     */
    public function get(int $id): ?stdClass {
        global $DB;
        return $DB->get_record(self::TABLE, ['id' => $id]) ?: null;
    }

    /**
     * Removes the payload (customer data) of events received before the given time.
     *
     * The rows stay, so late redeliveries are still recognised.
     *
     * @param int $before Unix timestamp.
     * @return int Number of cleared payloads.
     */
    public function clear_payloads_before(int $before): int {
        global $DB;
        $select = 'timecreated < :before AND payload IS NOT NULL';
        $params = ['before' => $before];
        $count = $DB->count_records_select(self::TABLE, $select, $params);
        $DB->set_field_select(self::TABLE, 'payload', null, $select, $params);
        return $count;
    }
}
