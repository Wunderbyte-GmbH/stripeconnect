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
 * Read-only overview of the Connect settings of all payment accounts, for support.
 *
 * @package    local_stripeconnect
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class account_overview {
    /**
     * Returns one row per core payment account, sorted by name.
     *
     * Payment accounts without stored settings show as platform (plain paygw_stripe behaviour).
     *
     * @return stdClass[] Rows with paymentaccountid, name, enabled, archived, mode, expressaccount,
     *         standardaccount and timemodified (null if nothing is stored).
     */
    public static function rows(): array {
        global $DB;

        $sql = "SELECT pa.id, pa.name, pa.enabled, pa.archived,
                       sa.mode, sa.expressaccount, sa.standardaccount, sa.timemodified
                  FROM {payment_accounts} pa
             LEFT JOIN {local_stripeconnect_account} sa ON sa.paymentaccountid = pa.id
              ORDER BY pa.name, pa.id";

        $rows = [];
        foreach ($DB->get_records_sql($sql) as $record) {
            $rows[] = (object)[
                'paymentaccountid' => (int)$record->id,
                'name' => (string)$record->name,
                'enabled' => !empty($record->enabled),
                'archived' => !empty($record->archived),
                'mode' => $record->mode ?? account_settings::MODE_PLATFORM,
                'expressaccount' => empty($record->expressaccount) ? null : (string)$record->expressaccount,
                'standardaccount' => empty($record->standardaccount) ? null : (string)$record->standardaccount,
                'timemodified' => empty($record->timemodified) ? null : (int)$record->timemodified,
            ];
        }
        return $rows;
    }
}
