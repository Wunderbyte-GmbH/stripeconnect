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
 * Upgrade steps for local_stripeconnect.
 *
 * @package    local_stripeconnect
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Upgrades local_stripeconnect.
 *
 * @param int $oldversion Version installed before the upgrade.
 * @return bool
 */
function xmldb_local_stripeconnect_upgrade($oldversion) {
    global $DB;
    $dbman = $DB->get_manager();

    if ($oldversion < 2026112500) {
        // Define table local_stripeconnect_payment to be created.
        $table = new xmldb_table('local_stripeconnect_payment');

        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field('paymentaccountid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('component', XMLDB_TYPE_CHAR, '100', null, XMLDB_NOTNULL, null, null);
        $table->add_field('paymentarea', XMLDB_TYPE_CHAR, '50', null, XMLDB_NOTNULL, null, null);
        $table->add_field('itemid', XMLDB_TYPE_CHAR, '100', null, XMLDB_NOTNULL, null, null);
        $table->add_field('paymentid', XMLDB_TYPE_INTEGER, '10', null, null, null, null);
        $table->add_field('checkoutsessionid', XMLDB_TYPE_CHAR, '255', null, null, null, null);
        $table->add_field('paymentintentid', XMLDB_TYPE_CHAR, '255', null, null, null, null);
        $table->add_field('chargeid', XMLDB_TYPE_CHAR, '255', null, null, null, null);
        $table->add_field('transferid', XMLDB_TYPE_CHAR, '255', null, null, null, null);
        $table->add_field('applicationfeeid', XMLDB_TYPE_CHAR, '255', null, null, null, null);
        $table->add_field('applicationfeeamount', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('mode', XMLDB_TYPE_CHAR, '20', null, XMLDB_NOTNULL, null, null);
        $table->add_field('connectedaccount', XMLDB_TYPE_CHAR, '255', null, XMLDB_NOTNULL, null, null);
        $table->add_field('livemode', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('amount', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('currency', XMLDB_TYPE_CHAR, '3', null, XMLDB_NOTNULL, null, null);
        $table->add_field('status', XMLDB_TYPE_CHAR, '20', null, XMLDB_NOTNULL, null, 'open');
        $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');

        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('paymentaccountid', XMLDB_KEY_FOREIGN, ['paymentaccountid'], 'payment_accounts', ['id']);
        $table->add_key('paymentid', XMLDB_KEY_FOREIGN, ['paymentid'], 'payments', ['id']);

        $table->add_index('checkoutsessionid', XMLDB_INDEX_NOTUNIQUE, ['checkoutsessionid']);
        $table->add_index('paymentintentid', XMLDB_INDEX_NOTUNIQUE, ['paymentintentid']);
        $table->add_index('componentareaitem', XMLDB_INDEX_NOTUNIQUE, ['component', 'paymentarea', 'itemid']);

        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        upgrade_plugin_savepoint(true, 2026112500, 'local', 'stripeconnect');
    }
    if ($oldversion < 2026112501) {
        // Define table local_stripeconnect_webhook to be created.
        $table = new xmldb_table('local_stripeconnect_webhook');

        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field('endpoint', XMLDB_TYPE_CHAR, '20', null, XMLDB_NOTNULL, null, null);
        $table->add_field('livemode', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('endpointid', XMLDB_TYPE_CHAR, '255', null, XMLDB_NOTNULL, null, null);
        $table->add_field('secret', XMLDB_TYPE_CHAR, '255', null, XMLDB_NOTNULL, null, null);
        $table->add_field('paymentaccountid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');

        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('paymentaccountid', XMLDB_KEY_FOREIGN, ['paymentaccountid'], 'payment_accounts', ['id']);

        $table->add_index('endpointlivemode', XMLDB_INDEX_UNIQUE, ['endpoint', 'livemode']);
        $table->add_index('endpointid', XMLDB_INDEX_UNIQUE, ['endpointid']);

        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        // Define table local_stripeconnect_event to be created.
        $table = new xmldb_table('local_stripeconnect_event');

        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field('eventid', XMLDB_TYPE_CHAR, '255', null, XMLDB_NOTNULL, null, null);
        $table->add_field('type', XMLDB_TYPE_CHAR, '100', null, XMLDB_NOTNULL, null, null);
        $table->add_field('endpoint', XMLDB_TYPE_CHAR, '20', null, XMLDB_NOTNULL, null, null);
        $table->add_field('account', XMLDB_TYPE_CHAR, '255', null, null, null, null);
        $table->add_field('objectid', XMLDB_TYPE_CHAR, '255', null, null, null, null);
        $table->add_field('livemode', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('status', XMLDB_TYPE_CHAR, '20', null, XMLDB_NOTNULL, null, 'received');
        $table->add_field('payload', XMLDB_TYPE_TEXT, null, null, null, null, null);
        $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timeprocessed', XMLDB_TYPE_INTEGER, '10', null, null, null, null);

        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);

        $table->add_index('eventid', XMLDB_INDEX_UNIQUE, ['eventid']);
        $table->add_index('timecreated', XMLDB_INDEX_NOTUNIQUE, ['timecreated']);

        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        upgrade_plugin_savepoint(true, 2026112501, 'local', 'stripeconnect');
    }
    if ($oldversion < 2026112701) {
        // Define table local_stripeconnect_refund to be created.
        $table = new xmldb_table('local_stripeconnect_refund');

        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field('paymentaccountid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('paymentid', XMLDB_TYPE_INTEGER, '10', null, null, null, null);
        $table->add_field('component', XMLDB_TYPE_CHAR, '100', null, XMLDB_NOTNULL, null, null);
        $table->add_field('paymentarea', XMLDB_TYPE_CHAR, '50', null, XMLDB_NOTNULL, null, null);
        $table->add_field('itemid', XMLDB_TYPE_CHAR, '100', null, XMLDB_NOTNULL, null, null);
        $table->add_field('chargeid', XMLDB_TYPE_CHAR, '255', null, XMLDB_NOTNULL, null, null);
        $table->add_field('refundid', XMLDB_TYPE_CHAR, '255', null, XMLDB_NOTNULL, null, null);
        $table->add_field('amount', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('currency', XMLDB_TYPE_CHAR, '3', null, XMLDB_NOTNULL, null, null);
        $table->add_field('reversedamount', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('applicationfeerefunded', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('reason', XMLDB_TYPE_CHAR, '255', null, null, null, null);
        $table->add_field('status', XMLDB_TYPE_CHAR, '20', null, XMLDB_NOTNULL, null, null);
        $table->add_field('failurereason', XMLDB_TYPE_CHAR, '255', null, null, null, null);
        $table->add_field('idempotencykey', XMLDB_TYPE_CHAR, '255', null, XMLDB_NOTNULL, null, null);
        $table->add_field('livemode', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');

        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('paymentaccountid', XMLDB_KEY_FOREIGN, ['paymentaccountid'], 'payment_accounts', ['id']);
        $table->add_key('paymentid', XMLDB_KEY_FOREIGN, ['paymentid'], 'local_stripeconnect_payment', ['id']);

        $table->add_index('refundid', XMLDB_INDEX_UNIQUE, ['refundid']);
        $table->add_index('idempotencykey', XMLDB_INDEX_UNIQUE, ['idempotencykey']);
        $table->add_index('chargeid', XMLDB_INDEX_NOTUNIQUE, ['chargeid']);

        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        upgrade_plugin_savepoint(true, 2026112701, 'local', 'stripeconnect');
    }

    if ($oldversion < 2026120900) {
        // Application fee refunded separately, as an amount (#2631 after the plan decisions #2661).
        $table = new xmldb_table('local_stripeconnect_refund');
        $fields = [
            new xmldb_field('applicationfeeid', XMLDB_TYPE_CHAR, '255', null, null, null, null, 'applicationfeerefunded'),
            new xmldb_field('feeamount', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'applicationfeeid'),
            new xmldb_field('feerefundid', XMLDB_TYPE_CHAR, '255', null, null, null, null, 'feeamount'),
            new xmldb_field('feestatus', XMLDB_TYPE_CHAR, '20', null, XMLDB_NOTNULL, null, 'none', 'feerefundid'),
            new xmldb_field('feeattempts', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'feestatus'),
            new xmldb_field('feeerror', XMLDB_TYPE_CHAR, '255', null, null, null, null, 'feeattempts'),
        ];
        foreach ($fields as $field) {
            if (!$dbman->field_exists($table, $field)) {
                $dbman->add_field($table, $field);
            }
        }
        $index = new xmldb_index('feestatus', XMLDB_INDEX_NOTUNIQUE, ['feestatus']);
        if (!$dbman->index_exists($table, $index)) {
            $dbman->add_index($table, $index);
        }

        upgrade_plugin_savepoint(true, 2026120900, 'local', 'stripeconnect');
    }

    return true;
}
