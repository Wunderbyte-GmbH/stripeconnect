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
 * German language strings for local_stripeconnect.
 *
 * @package    local_stripeconnect
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$string['error_checkoutunavailable'] = 'Die Bezahlung dieses Angebots ist derzeit nicht möglich. Bitte versuchen Sie es später erneut oder wenden Sie sich an den Anbieter.';
$string['error_connectedaccountunavailable'] = 'Das Stripe-Konto {$a} konnte nicht geprüft werden. Bitte später erneut versuchen.';
$string['error_expressaccountalreadyset'] = 'Das Stripe-Express-Konto des Zahlungskontos {$a} ist bereits gesetzt. Es kann nur mit ausdrücklicher Bestätigung ersetzt werden.';
$string['error_expressaccountinuse'] = 'Das Stripe-Konto {$a} ist bereits einem anderen Zahlungskonto zugeordnet.';
$string['error_invalidaccountid'] = 'Ungültige Stripe-Konto-ID: {$a}';
$string['error_invalidmode'] = 'Ungültiger Stripe-Connect-Modus: {$a}';
$string['error_invalidpaymentaccount'] = 'Das Zahlungskonto {$a} existiert nicht.';
$string['error_nostripegateway'] = 'Das Zahlungskonto {$a} hat kein konfiguriertes Stripe-Gateway.';
$string['event_checkoutrefused'] = 'Stripe-Connect-Checkout abgelehnt';
$string['mode_express'] = 'Stripe Connect Express';
$string['mode_platform'] = 'Plattformkonto (ohne Stripe Connect)';
$string['mode_standard'] = 'Stripe Connect Standard (eigenes Stripe-Konto)';
$string['pluginname'] = 'Stripe Connect';
$string['privacy:metadata'] = 'Das Stripe-Connect-Plugin speichert Stripe-Konto-IDs von Zahlungskonten und technische Zahlungsreferenzen (Beträge, Stripe-IDs), aber keine personenbezogenen Daten.';
