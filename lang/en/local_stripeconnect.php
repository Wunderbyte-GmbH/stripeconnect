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

$string['accountsoverview'] = 'Stripe Connect accounts';
$string['accountsoverview_desc'] = 'Stripe Connect settings of every payment account, for support. Read only: providers change them through their onboarding.';
$string['cli_listensecret_invalid'] = 'The secret must start with whsec_ (shown by "stripe listen").';
$string['cli_listensecret_saved'] = 'Signing secret of "stripe listen" stored for the platform and the Connect endpoint (test mode).';
$string['cli_registerwebhooks_help'] = 'Registers the Stripe webhook endpoints of local_stripeconnect (one for platform events, one for Connect events) with the Stripe keys of a payment account. Safe to run repeatedly.

Options:
--paymentaccountid=ID  Payment account whose Stripe gateway keys are used (required)
--listensecret=WHSEC   Test mode on a dev site without public URL: store the signing secret of "stripe listen"
                       for both endpoints instead of registering them at Stripe
-h, --help             Print this help

Example:
$ php local/stripeconnect/cli/register_webhooks.php --paymentaccountid=3';
$string['cli_registerwebhooks_result'] = '{$a->endpoint}: {$a->result}';
$string['col_expressaccount'] = 'Express account';
$string['col_mode'] = 'Mode';
$string['col_paymentaccount'] = 'Payment account';
$string['col_standardaccount'] = 'Own Stripe account';
$string['col_state'] = 'State';
$string['col_timemodified'] = 'Last change';
$string['error_canceldisputed'] = 'This payment is being disputed at the bank. It can be cancelled and refunded once the dispute is closed. If the platform loses the dispute, the bank pays the customer back.';
$string['error_checkoutunavailable'] = 'Payment for this offer is currently not possible. Please try again later or contact the provider.';
$string['error_connectedaccountunavailable'] = 'The Stripe account {$a} could not be checked. Please try again later.';
$string['error_expressaccountalreadyset'] = 'The Stripe Express account of payment account {$a} is already set. It can only be replaced with an explicit confirmation.';
$string['error_expressaccountinuse'] = 'The Stripe account {$a} is already assigned to another payment account.';
$string['error_invalidaccountid'] = 'Invalid Stripe account id: {$a}';
$string['error_invalidmode'] = 'Invalid Stripe Connect mode: {$a}';
$string['error_invalidpaymentaccount'] = 'Payment account {$a} does not exist.';
$string['error_nostripegateway'] = 'Payment account {$a} has no configured Stripe gateway.';
$string['error_stripeapi'] = 'The request to Stripe failed. Please try again later.';
$string['error_unknownexpressaccount'] = 'The Stripe account {$a} does not belong to any payment account.';
$string['error_webhookoutoforder'] = 'The Stripe event {$a} arrived before the payment was completed. Stripe will deliver it again.';
$string['error_webhookregistration'] = 'The Stripe webhook endpoint "{$a}" could not be registered.';
$string['event_chargerefunded'] = 'Stripe charge refunded';
$string['event_checkoutrefused'] = 'Stripe Connect checkout refused';
$string['event_connectedaccountupdated'] = 'Stripe connected account updated';
$string['event_disputeclosed'] = 'Stripe dispute closed';
$string['event_disputecreated'] = 'Stripe dispute opened';
$string['event_payoutfailed'] = 'Stripe payout failed';
$string['event_payoutpaid'] = 'Stripe payout paid';
$string['event_refundupdated'] = 'Stripe refund updated';
$string['mode_express'] = 'Stripe Connect Express';
$string['mode_platform'] = 'Platform account (no Stripe Connect)';
$string['mode_standard'] = 'Stripe Connect Standard (own Stripe account)';
$string['noaccounts'] = 'There are no payment accounts.';
$string['pluginname'] = 'Stripe Connect';
$string['privacy:metadata:local_stripeconnect_event'] = 'Received Stripe webhook events. The raw event can contain personal data of the paying person. It is not linked to a Moodle user and is cleared after 30 days.';
$string['privacy:metadata:local_stripeconnect_event:payload'] = 'Raw Stripe event; can contain name, email address and billing address of the paying person.';
$string['privacy:metadata:local_stripeconnect_event:timecreated'] = 'Time the event was received.';
$string['state_archived'] = 'Archived';
$string['state_disabled'] = 'Disabled';
$string['state_enabled'] = 'Enabled';
$string['stripeconnect:viewaccounts'] = 'View the Stripe Connect settings of payment accounts';
$string['task_cleareventpayloads'] = 'Clear Stripe webhook payloads older than 30 days';
$string['task_retryfeerefunds'] = 'Retry failed application fee refunds';
