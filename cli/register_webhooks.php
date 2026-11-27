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
 * Registers the Stripe webhook endpoints of local_stripeconnect.
 *
 * @package    local_stripeconnect
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

require(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/clilib.php');

[$options, $unrecognized] = cli_get_params(
    ['paymentaccountid' => null, 'help' => false],
    ['h' => 'help']
);

if ($unrecognized) {
    cli_error(get_string('cliunknowoption', 'admin', implode(PHP_EOL . '  ', $unrecognized)));
}

if ($options['help'] || empty($options['paymentaccountid'])) {
    cli_writeln(get_string('cli_registerwebhooks_help', 'local_stripeconnect'));
    exit($options['help'] ? 0 : 1);
}

$registrar = \core\di::get(\local_stripeconnect\local\webhook_registrar::class);
$results = $registrar->register((int)$options['paymentaccountid']);

foreach ($results as $endpoint => $result) {
    cli_writeln(get_string('cli_registerwebhooks_result', 'local_stripeconnect', (object)[
        'endpoint' => $endpoint,
        'result' => $result,
    ]));
}
exit(0);
