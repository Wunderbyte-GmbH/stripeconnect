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

use Stripe\StripeObject;

/**
 * Reads ids from Stripe objects whose fields may be an id string or an expanded object.
 *
 * @package    local_stripeconnect
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class stripe_ids {
    /**
     * Id of an expandable Stripe field (id string or expanded object).
     *
     * @param mixed $value
     * @return string|null
     */
    public static function of($value): ?string {
        if ($value instanceof StripeObject) {
            return $value->id ?? null;
        }
        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * Ids of a charge, as payment_repository::record_stripe_ids() takes them.
     *
     * @param StripeObject $charge
     * @return array<string, string|null>
     */
    public static function of_charge(StripeObject $charge): array {
        return [
            'chargeid' => self::of($charge),
            'transferid' => self::of($charge->transfer ?? null),
            'applicationfeeid' => self::of($charge->application_fee ?? null),
        ];
    }
}
