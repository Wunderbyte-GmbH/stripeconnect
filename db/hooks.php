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
 * Hook callbacks of local_stripeconnect.
 *
 * @package    local_stripeconnect
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$callbacks = [
    [
        'hook' => \paygw_stripe\hook\checkout_session_params::class,
        'callback' => [\local_stripeconnect\local\hook_callbacks::class, 'checkout_session_params'],
    ],
    [
        // Only dispatched where local_shopping_cart is installed (#2637).
        'hook' => 'local_shopping_cart\\hook\\gateway_refund',
        'callback' => [\local_stripeconnect\local\hook_callbacks::class, 'gateway_refund'],
    ],
    [
        // Only dispatched where local_shopping_cart is installed (#2651).
        'hook' => 'local_shopping_cart\\hook\\purchase_cancellable',
        'callback' => [\local_stripeconnect\local\hook_callbacks::class, 'purchase_cancellable'],
    ],
];
