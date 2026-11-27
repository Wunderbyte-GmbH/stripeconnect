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

/**
 * Stores the Stripe webhook endpoints of local_stripeconnect: one platform and one Connect endpoint per mode.
 *
 * @package    local_stripeconnect
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class webhook_repository {
    /** @var string Endpoint for events of the platform account (checkouts, refunds, disputes). */
    public const ENDPOINT_PLATFORM = 'platform';
    /** @var string Endpoint for events of connected accounts (account updates, payouts). */
    public const ENDPOINT_CONNECT = 'connect';

    /** @var string Table name. */
    private const TABLE = 'local_stripeconnect_webhook';

    /**
     * Returns the stored endpoint.
     *
     * @param string $endpoint ENDPOINT_PLATFORM or ENDPOINT_CONNECT.
     * @param bool $livemode Live or test mode.
     * @return stdClass|null
     */
    public function find(string $endpoint, bool $livemode): ?stdClass {
        global $DB;
        self::validate_endpoint($endpoint);
        return $DB->get_record(self::TABLE, ['endpoint' => $endpoint, 'livemode' => $livemode ? 1 : 0]) ?: null;
    }

    /**
     * Stores an endpoint, replacing an existing one of the same type and mode.
     *
     * @param string $endpoint ENDPOINT_PLATFORM or ENDPOINT_CONNECT.
     * @param bool $livemode Live or test mode.
     * @param string $endpointid Stripe webhook endpoint id (we_...).
     * @param string $secret Signing secret (whsec_...).
     * @param int $paymentaccountid Payment account whose keys registered the endpoint.
     */
    public function save(string $endpoint, bool $livemode, string $endpointid, string $secret, int $paymentaccountid): void {
        global $DB;
        $existing = $this->find($endpoint, $livemode);
        $now = time();
        $record = (object)[
            'endpoint' => $endpoint,
            'livemode' => $livemode ? 1 : 0,
            'endpointid' => $endpointid,
            'secret' => $secret,
            'paymentaccountid' => $paymentaccountid,
            'timemodified' => $now,
        ];
        if ($existing) {
            $record->id = $existing->id;
            $DB->update_record(self::TABLE, $record);
        } else {
            $record->timecreated = $now;
            $DB->insert_record(self::TABLE, $record);
        }
    }

    /**
     * Removes a stored endpoint.
     *
     * @param string $endpoint ENDPOINT_PLATFORM or ENDPOINT_CONNECT.
     * @param bool $livemode Live or test mode.
     */
    public function delete(string $endpoint, bool $livemode): void {
        global $DB;
        self::validate_endpoint($endpoint);
        $DB->delete_records(self::TABLE, ['endpoint' => $endpoint, 'livemode' => $livemode ? 1 : 0]);
    }

    /**
     * Refuses unknown endpoint types.
     *
     * @param string $endpoint
     * @throws \coding_exception
     */
    private static function validate_endpoint(string $endpoint): void {
        if (!in_array($endpoint, [self::ENDPOINT_PLATFORM, self::ENDPOINT_CONNECT], true)) {
            throw new \coding_exception("Unknown webhook endpoint '{$endpoint}'.");
        }
    }
}
