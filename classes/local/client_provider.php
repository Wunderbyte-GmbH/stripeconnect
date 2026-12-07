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

use core_payment\account;
use moodle_exception;
use paygw_stripe\stripe_helper;
use Stripe\StripeClient;


defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/payment/gateway/stripe/.extlib/stripe-php/init.php');

/**
 * Provides Stripe clients for core payment accounts, using the keys of their paygw_stripe gateway.
 *
 * Not final, so services can receive a mocked provider in tests.
 *
 * @package    local_stripeconnect
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class client_provider {
    /** @var string Gateway plugin whose keys are used. */
    private const GATEWAY = 'stripe';

    /**
     * Returns a Stripe client for the payment account (secret key of its Stripe gateway, paygw_stripe's API version).
     *
     * @param int $paymentaccountid
     * @return StripeClient
     * @throws moodle_exception If the account has no enabled Stripe gateway with a secret key
     */
    public function get_client(int $paymentaccountid): StripeClient {
        return new StripeClient([
            'api_key' => $this->get_secret_key($paymentaccountid),
            'stripe_version' => stripe_helper::$apiversion,
        ]);
    }

    /**
     * Returns a Stripe client for an Express account, with the keys of the payment account that holds it.
     *
     * @param string $accountid Express account (acct_...).
     * @return StripeClient
     * @throws moodle_exception If no payment account holds the account, or it has no Stripe gateway
     */
    public function get_client_for_expressaccount(string $accountid): StripeClient {
        $settings = account_settings::find_by_expressaccount($accountid);
        if ($settings === null) {
            throw new moodle_exception('error_unknownexpressaccount', 'local_stripeconnect', '', $accountid);
        }
        return $this->get_client($settings->get_paymentaccountid());
    }

    /**
     * Whether the payment account uses live keys (sk_live_ or restricted rk_live_).
     *
     * @param int $paymentaccountid
     * @return bool
     * @throws moodle_exception If the account has no enabled Stripe gateway with a secret key
     */
    public function is_livemode(int $paymentaccountid): bool {
        return (bool)preg_match('/^(sk|rk)_live_/', $this->get_secret_key($paymentaccountid));
    }

    /**
     * Reads the secret key from the payment account's Stripe gateway configuration.
     *
     * The gateway may be switched off: a provider whose online payment is off (Express not ready yet or disconnected)
     * still needs the keys for onboarding, refunds of earlier payments and the payout of held money. Checkouts only
     * start through an enabled gateway anyway (paygw_stripe).
     *
     * @param int $paymentaccountid
     * @return string
     * @throws moodle_exception If the account has no Stripe gateway with a secret key
     */
    private function get_secret_key(int $paymentaccountid): string {
        $account = account::get_record(['id' => $paymentaccountid]);
        $gateway = $account ? ($account->get_gateways(false)[self::GATEWAY] ?? null) : null;

        $secretkey = '';
        if ($gateway && $gateway->get('id')) {
            $secretkey = (string)($gateway->get_configuration()['secretkey'] ?? '');
        }

        if ($secretkey === '') {
            throw new moodle_exception('error_nostripegateway', 'local_stripeconnect', '', $paymentaccountid);
        }
        return $secretkey;
    }
}
