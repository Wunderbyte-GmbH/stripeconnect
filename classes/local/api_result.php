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

/**
 * Result of a write call to Stripe (account, link or payout creation).
 *
 * @package    local_stripeconnect
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class api_result {
    /** @var string Stripe accepted the call. */
    public const STATUS_OK = 'ok';
    /** @var string Not done (see errorcode and error). */
    public const STATUS_FAILED = 'failed';

    /** @var string Error code: the payment account already has an Express account. */
    public const ERROR_ALREADYSET = 'alreadyset';

    /**
     * Constructor.
     *
     * @param string $status STATUS_OK or STATUS_FAILED.
     * @param string|null $id Id of the created Stripe object (acct_, po_...).
     * @param string|null $url URL of a created link.
     * @param string|null $error Error message.
     * @param string|null $errorcode Stripe error code or ERROR_... constant.
     */
    public function __construct(
        /** @var string STATUS_OK or STATUS_FAILED. */
        public readonly string $status,
        /** @var string|null Id of the created Stripe object. */
        public readonly ?string $id = null,
        /** @var string|null URL of a created link. */
        public readonly ?string $url = null,
        /** @var string|null Error message. */
        public readonly ?string $error = null,
        /** @var string|null Stripe error code or ERROR_... constant. */
        public readonly ?string $errorcode = null
    ) {
    }

    /**
     * Builds a failed result from a Stripe error.
     *
     * @param \Stripe\Exception\ApiErrorException $e
     * @param string|null $id Id of an object that was created before the error.
     * @return self
     */
    public static function from_exception(\Stripe\Exception\ApiErrorException $e, ?string $id = null): self {
        return new self(self::STATUS_FAILED, $id, null, $e->getMessage(), $e->getStripeCode());
    }
}
