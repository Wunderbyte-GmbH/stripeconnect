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
 * English language strings for local_stripeconnect.
 *
 * @package    local_stripeconnect
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$string['error_checkoutunavailable'] = 'Payment for this offer is currently not possible. Please try again later or contact the provider.';
$string['error_connectedaccountunavailable'] = 'The Stripe account {$a} could not be checked. Please try again later.';
$string['error_expressaccountalreadyset'] = 'The Stripe Express account of payment account {$a} is already set. It can only be replaced with an explicit confirmation.';
$string['error_expressaccountinuse'] = 'The Stripe account {$a} is already assigned to another payment account.';
$string['error_invalidaccountid'] = 'Invalid Stripe account id: {$a}';
$string['error_invalidmode'] = 'Invalid Stripe Connect mode: {$a}';
$string['error_invalidpaymentaccount'] = 'Payment account {$a} does not exist.';
$string['error_nostripegateway'] = 'Payment account {$a} has no configured Stripe gateway.';
$string['event_checkoutrefused'] = 'Stripe Connect checkout refused';
$string['mode_express'] = 'Stripe Connect Express';
$string['mode_platform'] = 'Platform account (no Stripe Connect)';
$string['mode_standard'] = 'Stripe Connect Standard (own Stripe account)';
$string['pluginname'] = 'Stripe Connect';
$string['privacy:metadata'] = 'The Stripe Connect plugin stores Stripe account ids of payment accounts and technical payment references (amounts, Stripe ids), but no personal data.';
