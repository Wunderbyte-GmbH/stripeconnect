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

$string['accountsoverview'] = 'Stripe-Connect-Konten';
$string['accountsoverview_desc'] = 'Stripe-Connect-Einstellungen aller Zahlungskonten, für den Support. Nur lesend: Anbieter ändern sie über ihr Onboarding.';
$string['cli_listensecret_invalid'] = 'Das Secret muss mit whsec_ beginnen (zeigt „stripe listen“ an).';
$string['cli_listensecret_saved'] = 'Signatur-Secret von „stripe listen“ für den Plattform- und den Connect-Endpoint gespeichert (Testmodus).';
$string['cli_registerwebhooks_help'] = 'Registriert die Stripe-Webhook-Endpoints von local_stripeconnect (einen für Plattform-Events, einen für Connect-Events) mit den Stripe-Keys eines Zahlungskontos. Kann gefahrlos mehrfach ausgeführt werden.

Optionen:
--paymentaccountid=ID  Zahlungskonto, dessen Stripe-Gateway-Keys verwendet werden (Pflicht)
--listensecret=WHSEC   Testmodus auf einer Dev-Seite ohne öffentliche URL: Signatur-Secret von „stripe listen“
                       für beide Endpoints speichern, statt sie bei Stripe zu registrieren
-h, --help             Diese Hilfe anzeigen

Beispiel:
$ php local/stripeconnect/cli/register_webhooks.php --paymentaccountid=3';
$string['cli_registerwebhooks_result'] = '{$a->endpoint}: {$a->result}';
$string['col_expressaccount'] = 'Express-Konto';
$string['col_mode'] = 'Modus';
$string['col_paymentaccount'] = 'Zahlungskonto';
$string['col_standardaccount'] = 'Eigenes Stripe-Konto';
$string['col_state'] = 'Status';
$string['col_timemodified'] = 'Letzte Änderung';
$string['error_canceldisputed'] = 'Diese Zahlung wird gerade bei der Bank angefochten. Stornieren und Erstatten ist erst möglich, wenn die Anfechtung abgeschlossen ist. Verliert die Plattform die Anfechtung, bekommt der Kunde sein Geld von der Bank zurück.';
$string['error_checkoutunavailable'] = 'Die Bezahlung dieses Angebots ist derzeit nicht möglich. Bitte versuchen Sie es später erneut oder wenden Sie sich an den Anbieter.';
$string['error_connectedaccountunavailable'] = 'Das Stripe-Konto {$a} konnte nicht geprüft werden. Bitte später erneut versuchen.';
$string['error_expressaccountalreadyset'] = 'Das Stripe-Express-Konto des Zahlungskontos {$a} ist bereits gesetzt. Es kann nur mit ausdrücklicher Bestätigung ersetzt werden.';
$string['error_expressaccountinuse'] = 'Das Stripe-Konto {$a} ist bereits einem anderen Zahlungskonto zugeordnet.';
$string['error_invalidaccountid'] = 'Ungültige Stripe-Konto-ID: {$a}';
$string['error_invalidmode'] = 'Ungültiger Stripe-Connect-Modus: {$a}';
$string['error_invalidpaymentaccount'] = 'Das Zahlungskonto {$a} existiert nicht.';
$string['error_nostripegateway'] = 'Das Zahlungskonto {$a} hat kein konfiguriertes Stripe-Gateway.';
$string['error_stripeapi'] = 'Die Anfrage an Stripe ist fehlgeschlagen. Bitte später erneut versuchen.';
$string['error_unknownexpressaccount'] = 'Das Stripe-Konto {$a} gehört zu keinem Zahlungskonto.';
$string['error_webhookoutoforder'] = 'Das Stripe-Event {$a} kam vor dem Abschluss der Zahlung an. Stripe stellt es erneut zu.';
$string['error_webhookregistration'] = 'Der Stripe-Webhook-Endpoint "{$a}" konnte nicht registriert werden.';
$string['event_chargerefunded'] = 'Stripe-Zahlung erstattet';
$string['event_checkoutrefused'] = 'Stripe-Connect-Checkout abgelehnt';
$string['event_connectedaccountupdated'] = 'Verbundenes Stripe-Konto aktualisiert';
$string['event_disputeclosed'] = 'Stripe-Zahlungsanfechtung abgeschlossen';
$string['event_disputecreated'] = 'Stripe-Zahlungsanfechtung eröffnet';
$string['event_payoutfailed'] = 'Stripe-Auszahlung fehlgeschlagen';
$string['event_payoutpaid'] = 'Stripe-Auszahlung ausgezahlt';
$string['event_refundupdated'] = 'Stripe-Erstattung aktualisiert';
$string['mode_express'] = 'Stripe Connect Express';
$string['mode_platform'] = 'Plattformkonto (ohne Stripe Connect)';
$string['mode_standard'] = 'Stripe Connect Standard (eigenes Stripe-Konto)';
$string['noaccounts'] = 'Es gibt keine Zahlungskonten.';
$string['pluginname'] = 'Stripe Connect';
$string['privacy:metadata:local_stripeconnect_event'] = 'Empfangene Stripe-Webhook-Events. Das Roh-Event kann personenbezogene Daten der zahlenden Person enthalten. Es ist keinem Moodle-Konto zugeordnet und wird nach 30 Tagen geleert.';
$string['privacy:metadata:local_stripeconnect_event:payload'] = 'Roh-Event von Stripe; kann Name, E-Mail-Adresse und Rechnungsadresse der zahlenden Person enthalten.';
$string['privacy:metadata:local_stripeconnect_event:timecreated'] = 'Zeitpunkt, zu dem das Event empfangen wurde.';
$string['state_archived'] = 'Archiviert';
$string['state_disabled'] = 'Deaktiviert';
$string['state_enabled'] = 'Aktiv';
$string['stripeconnect:viewaccounts'] = 'Stripe-Connect-Einstellungen der Zahlungskonten ansehen';
$string['task_cleareventpayloads'] = 'Stripe-Webhook-Inhalte älter als 30 Tage löschen';
$string['task_retryfeerefunds'] = 'Fehlgeschlagene Rückerstattungen der Plattformgebühr wiederholen';
