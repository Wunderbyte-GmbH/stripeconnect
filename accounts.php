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
 * Read-only overview of the Stripe Connect settings of all payment accounts.
 *
 * @package    local_stripeconnect
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use local_stripeconnect\local\account_overview;

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');

admin_externalpage_setup('local_stripeconnect_accounts');

$rows = account_overview::rows();

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('accountsoverview', 'local_stripeconnect'));
echo html_writer::tag('p', get_string('accountsoverview_desc', 'local_stripeconnect'));

if (!$rows) {
    echo $OUTPUT->notification(get_string('noaccounts', 'local_stripeconnect'), 'info');
    echo $OUTPUT->footer();
    die();
}

$table = new html_table();
$table->head = [
    get_string('col_paymentaccount', 'local_stripeconnect'),
    get_string('col_state', 'local_stripeconnect'),
    get_string('col_mode', 'local_stripeconnect'),
    get_string('col_expressaccount', 'local_stripeconnect'),
    get_string('col_standardaccount', 'local_stripeconnect'),
    get_string('col_timemodified', 'local_stripeconnect'),
];
foreach ($rows as $row) {
    if ($row->archived) {
        $state = get_string('state_archived', 'local_stripeconnect');
    } else if (!$row->enabled) {
        $state = get_string('state_disabled', 'local_stripeconnect');
    } else {
        $state = get_string('state_enabled', 'local_stripeconnect');
    }
    $table->data[] = [
        format_string($row->name) . ' (' . $row->paymentaccountid . ')',
        $state,
        get_string('mode_' . $row->mode, 'local_stripeconnect'),
        s($row->expressaccount ?? '-'),
        s($row->standardaccount ?? '-'),
        $row->timemodified ? userdate($row->timemodified) : '-',
    ];
}
echo html_writer::table($table);

echo $OUTPUT->footer();