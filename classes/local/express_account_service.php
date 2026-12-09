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
use Stripe\Exception\ApiErrorException;
use Stripe\StripeClient;
use Stripe\StripeObject;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/payment/gateway/stripe/.extlib/stripe-php/init.php');

/**
 * Creates and reads the Stripe Express accounts of providers (Accounts v2, recipient configuration).
 *
 * Accounts are created with the Express dashboard, the platform as fees and losses collector, the transfers
 * capability, a manual payout schedule and debit_negative_balances. The calls use the keys of the payment
 * account that holds (or will hold) the Express account.
 *
 * @package    local_stripeconnect
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class express_account_service {
    /** @var string Account link for the first onboarding. */
    public const LINK_ONBOARDING = 'onboarding';
    /** @var string Account link for updating information later. */
    public const LINK_UPDATE = 'update';

    /** @var string[] Business types Stripe knows. */
    private const BUSINESSTYPES = ['individual', 'company'];

    /** @var string[] Requirement deadlines that block now. */
    private const DUE_NOW = ['currently_due', 'past_due'];

    /**
     * Constructor.
     *
     * @param client_provider $clients Stripe clients per payment account.
     */
    public function __construct(
        /** @var client_provider Stripe clients per payment account. */
        private readonly client_provider $clients
    ) {
    }

    /**
     * Creates the Express account of a payment account and stores it (mode express).
     *
     * @param int $paymentaccountid Payment account of the provider.
     * @param string $country ISO country code of the provider, e.g. AT.
     * @param string $email Contact email of the provider.
     * @param string $businesstype individual or company.
     * @param array<string, string> $prefill Optional: displayname, givenname, surname (individual), legalname (company).
     * @param string $idempotencykey Key of the caller.
     * @return api_result Id of the account; failed with ERROR_ALREADYSET if the payment account has one.
     * @throws \coding_exception For invalid arguments.
     */
    public function create_express_account(
        int $paymentaccountid,
        string $country,
        string $email,
        string $businesstype,
        array $prefill,
        string $idempotencykey
    ): api_result {
        $country = strtoupper($country);
        if (!preg_match('/^[A-Z]{2}$/', $country)) {
            throw new \coding_exception("Invalid country '{$country}'.");
        }
        if (!in_array($businesstype, self::BUSINESSTYPES, true)) {
            throw new \coding_exception("Invalid business type '{$businesstype}'.");
        }
        if ($idempotencykey === '') {
            throw new \coding_exception('The idempotency key must not be empty.');
        }
        $settings = account_settings::load($paymentaccountid);
        $existing = $settings->get_expressaccount();
        if ($existing !== null) {
            return new api_result(api_result::STATUS_FAILED, $existing, errorcode: api_result::ERROR_ALREADYSET);
        }

        $identity = ['country' => strtolower($country), 'entity_type' => $businesstype];
        if ($businesstype === 'individual') {
            $individual = array_filter([
                'given_name' => $prefill['givenname'] ?? null,
                'surname' => $prefill['surname'] ?? null,
                'email' => $email,
            ]);
            $identity['individual'] = $individual;
        } else if (!empty($prefill['legalname'])) {
            $identity['business_details'] = ['registered_name' => $prefill['legalname']];
        }
        $params = [
            'contact_email' => $email,
            'dashboard' => 'express',
            'identity' => $identity,
            'configuration' => [
                'recipient' => ['capabilities' => ['stripe_balance' => ['stripe_transfers' => ['requested' => true]]]],
            ],
            'defaults' => [
                'currency' => 'eur',
                'responsibilities' => ['fees_collector' => 'application', 'losses_collector' => 'application'],
            ],
            'metadata' => ['paymentaccountid' => (string)$paymentaccountid],
        ];
        if (!empty($prefill['displayname'])) {
            $params['display_name'] = $prefill['displayname'];
        }

        try {
            $client = $this->clients->get_client($paymentaccountid);
            $account = $client->v2->core->accounts->create($params, ['idempotency_key' => $idempotencykey]);
        } catch (ApiErrorException $e) {
            return api_result::from_exception($e);
        }

        // Store first: a retry must not create a second account if the payout schedule fails below.
        $settings->set_expressaccount((string)$account->id);
        $settings->set_mode(account_settings::MODE_EXPRESS);
        $schedule = $this->apply_payout_settings($client, (string)$account->id);
        if ($schedule !== null) {
            return $schedule;
        }
        return new api_result(api_result::STATUS_OK, (string)$account->id);
    }

    /**
     * Sets the manual payout schedule and debit_negative_balances (again), e.g. if it failed at creation.
     *
     * @param string $account Express account (acct_...).
     * @return api_result
     */
    public function set_manual_payouts(string $account): api_result {
        return $this->apply_payout_settings($this->clients->get_client_for_expressaccount($account), $account)
            ?? new api_result(api_result::STATUS_OK, $account);
    }

    /**
     * Creates a link to the Stripe-hosted onboarding or update form.
     *
     * @param string $account Express account (acct_...).
     * @param string $type LINK_ONBOARDING or LINK_UPDATE.
     * @param string $returnurl Where Stripe sends the provider back.
     * @param string $refreshurl Where Stripe sends the provider if the link expired.
     * @return api_result URL of the link.
     */
    public function create_account_link(string $account, string $type, string $returnurl, string $refreshurl): api_result {
        $usecase = match ($type) {
            self::LINK_ONBOARDING => 'account_onboarding',
            self::LINK_UPDATE => 'account_update',
            default => throw new \coding_exception("Invalid account link type '{$type}'."),
        };
        try {
            $link = $this->clients->get_client_for_expressaccount($account)->v2->core->accountLinks->create([
                'account' => $account,
                'use_case' => [
                    'type' => $usecase,
                    $usecase => [
                        'configurations' => ['recipient'],
                        'return_url' => $returnurl,
                        'refresh_url' => $refreshurl,
                    ],
                ],
            ]);
        } catch (ApiErrorException $e) {
            return api_result::from_exception($e);
        }
        return new api_result(api_result::STATUS_OK, $account, (string)$link->url);
    }

    /**
     * Creates a login link to the Express dashboard.
     *
     * @param string $account Express account (acct_...).
     * @return api_result URL of the link.
     */
    public function create_login_link(string $account): api_result {
        try {
            $link = $this->clients->get_client_for_expressaccount($account)->accounts->createLoginLink($account);
        } catch (ApiErrorException $e) {
            return api_result::from_exception($e);
        }
        return new api_result(api_result::STATUS_OK, $account, (string)$link->url);
    }

    /**
     * Reads the status of an Express account.
     *
     * @param string $account Express account (acct_...).
     * @return account_status
     * @throws moodle_exception If Stripe cannot be reached or refuses the request.
     */
    public function get_account_status(string $account): account_status {
        $client = $this->clients->get_client_for_expressaccount($account);
        try {
            $stripeaccount = $client->v2->core->accounts->retrieve(
                $account,
                ['include' => ['configuration.recipient', 'requirements', 'identity']]
            );
            // Transfers and payouts from the same object as account.updated: the v2 view can lag behind it (#2905).
            $classic = $client->accounts->retrieve($account);
            $settings = $client->balanceSettings->retrieve(null, ['stripe_account' => $account]);
        } catch (ApiErrorException $e) {
            throw new moodle_exception('error_stripeapi', 'local_stripeconnect', '', null, $e->getMessage());
        }

        $requirements = [];
        foreach ($stripeaccount->requirements->entries ?? [] as $entry) {
            if (in_array($entry->minimum_deadline->status ?? null, self::DUE_NOW, true)) {
                $requirements[] = (string)$entry->description;
            }
        }
        $identity = $stripeaccount->identity ?? null;
        return new account_status(
            $account,
            ($classic->capabilities->transfers ?? null) === 'active',
            (bool)($classic->payouts_enabled ?? false),
            ($settings->payments->payouts->schedule->interval ?? null) === 'manual',
            $requirements,
            [
                'country' => self::text($identity->country ?? null, true),
                'entitytype' => self::text($identity->entity_type ?? null),
                'legalname' => self::text($identity->business_details->registered_name ?? null),
                'givenname' => self::text($identity->individual->given_name ?? null),
                'surname' => self::text($identity->individual->surname ?? null),
                'email' => self::text($stripeaccount->contact_email ?? null),
            ]
        );
    }

    /**
     * Sets the manual payout schedule and debit_negative_balances.
     *
     * @param StripeClient $client
     * @param string $account
     * @return api_result|null Null on success, a failed result otherwise.
     */
    private function apply_payout_settings(StripeClient $client, string $account): ?api_result {
        try {
            $client->balanceSettings->update(
                ['payments' => ['debit_negative_balances' => true, 'payouts' => ['schedule' => ['interval' => 'manual']]]],
                ['stripe_account' => $account]
            );
        } catch (ApiErrorException $e) {
            return api_result::from_exception($e, $account);
        }
        return null;
    }

    /**
     * Normalises an optional text value from Stripe.
     *
     * @param mixed $value
     * @param bool $upper Whether to return it in upper case.
     * @return string|null
     */
    private static function text($value, bool $upper = false): ?string {
        if (!is_string($value) || $value === '') {
            return null;
        }
        return $upper ? strtoupper($value) : $value;
    }
}
