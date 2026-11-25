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

use moodle_exception;
use stdClass;

/**
 * Stripe Connect settings of one core payment account.
 *
 * Payment accounts without a stored row behave as platform accounts (plain paygw_stripe behaviour).
 *
 * @package    local_stripeconnect
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class account_settings {
    /** @var string Regular charge on the platform account, no Stripe Connect. */
    public const MODE_PLATFORM = 'platform';

    /** @var string Destination charges to a Stripe Express connected account. */
    public const MODE_EXPRESS = 'express';

    /** @var string Direct charges on the provider's own Stripe account (after the MVP). */
    public const MODE_STANDARD = 'standard';

    /** @var string Database table. */
    private const TABLE = 'local_stripeconnect_account';

    /** @var string Format of a Stripe connected account id. */
    private const ACCOUNT_ID_PATTERN = '/^acct_[A-Za-z0-9]+$/';

    /**
     * Constructor.
     *
     * @param stdClass $record Database record or unsaved default record (id 0).
     */
    private function __construct(
        /** @var stdClass Database record or unsaved default record. */
        private stdClass $record
    ) {
    }

    /**
     * Loads the settings of a payment account; returns platform defaults if nothing is stored.
     *
     * @param int $paymentaccountid
     * @return self
     */
    public static function load(int $paymentaccountid): self {
        global $DB;
        $record = $DB->get_record(self::TABLE, ['paymentaccountid' => $paymentaccountid]);
        if (!$record) {
            $record = (object)[
                'id' => 0,
                'paymentaccountid' => $paymentaccountid,
                'mode' => self::MODE_PLATFORM,
                'expressaccount' => null,
                'standardaccount' => null,
            ];
        }
        return new self($record);
    }

    /**
     * Finds the settings that hold a given Express account (used to route Connect webhooks).
     *
     * @param string $accountid Stripe connected account id
     * @return self|null
     */
    public static function find_by_expressaccount(string $accountid): ?self {
        global $DB;
        $record = $DB->get_record(self::TABLE, ['expressaccount' => $accountid]);
        return $record ? new self($record) : null;
    }

    /**
     * Returns the payment account id.
     *
     * @return int
     */
    public function get_paymentaccountid(): int {
        return (int)$this->record->paymentaccountid;
    }

    /**
     * Returns the Connect mode.
     *
     * @return string One of the MODE_* constants
     */
    public function get_mode(): string {
        return (string)$this->record->mode;
    }

    /**
     * Whether the payment account charges as Stripe Connect Express.
     *
     * @return bool
     */
    public function is_express(): bool {
        return $this->get_mode() === self::MODE_EXPRESS;
    }

    /**
     * Returns the Stripe Express account id, if set.
     *
     * @return string|null
     */
    public function get_expressaccount(): ?string {
        return empty($this->record->expressaccount) ? null : (string)$this->record->expressaccount;
    }

    /**
     * Returns the Stripe Standard account id, if set.
     *
     * @return string|null
     */
    public function get_standardaccount(): ?string {
        return empty($this->record->standardaccount) ? null : (string)$this->record->standardaccount;
    }

    /**
     * Sets and stores the Connect mode. The connected accounts are kept.
     *
     * @param string $mode One of the MODE_* constants
     * @throws moodle_exception On an unknown mode or a missing payment account
     */
    public function set_mode(string $mode): void {
        if (!in_array($mode, [self::MODE_PLATFORM, self::MODE_EXPRESS, self::MODE_STANDARD], true)) {
            throw new moodle_exception('error_invalidmode', 'local_stripeconnect', '', $mode);
        }
        $this->record->mode = $mode;
        $this->save();
    }

    /**
     * Sets and stores the Stripe Express account.
     *
     * An existing, different account is only replaced with $confirmreplace = true, because unpaid provider money
     * may still be held in it. One Stripe account can never belong to two payment accounts.
     *
     * @param string $accountid Stripe connected account id (acct_...)
     * @param bool $confirmreplace Explicit confirmation to replace an existing account
     * @throws moodle_exception On an invalid id, a missing confirmation, an account of another payment account
     *         or a missing payment account
     */
    public function set_expressaccount(string $accountid, bool $confirmreplace = false): void {
        if (!preg_match(self::ACCOUNT_ID_PATTERN, $accountid)) {
            throw new moodle_exception('error_invalidaccountid', 'local_stripeconnect', '', $accountid);
        }

        $current = $this->get_expressaccount();
        if ($current === $accountid) {
            return;
        }
        if ($current !== null && !$confirmreplace) {
            throw new moodle_exception(
                'error_expressaccountalreadyset',
                'local_stripeconnect',
                '',
                $this->get_paymentaccountid()
            );
        }

        $other = self::find_by_expressaccount($accountid);
        if ($other !== null && $other->get_paymentaccountid() !== $this->get_paymentaccountid()) {
            throw new moodle_exception('error_expressaccountinuse', 'local_stripeconnect', '', $accountid);
        }

        $this->record->expressaccount = $accountid;
        $this->save();
    }

    /**
     * Inserts or updates the record.
     *
     * @throws moodle_exception If the payment account does not exist
     */
    private function save(): void {
        global $DB;

        $paymentaccountid = $this->get_paymentaccountid();
        if (!$DB->record_exists('payment_accounts', ['id' => $paymentaccountid])) {
            throw new moodle_exception('error_invalidpaymentaccount', 'local_stripeconnect', '', $paymentaccountid);
        }

        $now = time();
        $this->record->timemodified = $now;

        if (empty($this->record->id)) {
            $this->record->timecreated = $now;
            unset($this->record->id);
            $this->record->id = $DB->insert_record(self::TABLE, $this->record);
        } else {
            $DB->update_record(self::TABLE, $this->record);
        }
    }
}
