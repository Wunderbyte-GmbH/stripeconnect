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

use stdClass;

/**
 * Result of refund_service::refund(); amounts in cents.
 *
 * @package    local_stripeconnect
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class refund_result {
    /** @var string Refund completed. */
    public const STATUS_SUCCEEDED = 'succeeded';
    /** @var string Refund accepted, final status follows via webhook. */
    public const STATUS_PENDING = 'pending';
    /** @var string Refund not possible or refused by Stripe (see error). */
    public const STATUS_FAILED = 'failed';
    /** @var string Payment is disputed; no refund was made. */
    public const STATUS_DISPUTED = 'disputed';
    /** @var string No paid Stripe payment found for the payable. */
    public const STATUS_NOTFOUND = 'notfound';

    /**
     * Constructor.
     *
     * @param string $status STATUS_...
     * @param string|null $refundid Stripe refund id, if a refund was created.
     * @param int $amount Refunded amount.
     * @param int $reversedamount Amount pulled back from the connected account.
     * @param int $applicationfeerefunded Application fee returned to the connected account for this refund.
     * @param string|null $error Stripe error message for failed refunds.
     * @param int $applicationfeepending Application fee still to be refunded by the retry task.
     */
    public function __construct(
        /** @var string STATUS_... */
        public readonly string $status,
        /** @var string|null Stripe refund id. */
        public readonly ?string $refundid = null,
        /** @var int Refunded amount. */
        public readonly int $amount = 0,
        /** @var int Amount pulled back from the connected account. */
        public readonly int $reversedamount = 0,
        /** @var int Application fee refunded with this refund. */
        public readonly int $applicationfeerefunded = 0,
        /** @var string|null Stripe error message. */
        public readonly ?string $error = null,
        /** @var int Application fee still to be refunded by the retry task. */
        public readonly int $applicationfeepending = 0
    ) {
    }

    /**
     * Builds the result of a stored refund.
     *
     * @param stdClass $record Row of local_stripeconnect_refund.
     * @return self
     */
    public static function from_record(stdClass $record): self {
        return new self(
            $record->status,
            $record->refundid,
            (int)$record->amount,
            (int)$record->reversedamount,
            (int)$record->applicationfeerefunded,
            $record->failurereason,
            ($record->feestatus ?? refund_repository::FEE_NONE) === refund_repository::FEE_PENDING ? (int)$record->feeamount : 0
        );
    }
}
