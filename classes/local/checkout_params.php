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

use core_text;
use local_stripeconnect\event\checkout_refused;
use local_stripeconnect\hook\application_fee;
use local_stripeconnect\hook\excluded_payment_methods;
use moodle_exception;
use paygw_stripe\hook\checkout_session_params;

/**
 * Turns a paygw_stripe Checkout Session into a Stripe Connect destination charge (mode express).
 *
 * In mode platform nothing changes. In mode express the checkout is refused, before any money moves,
 * if the Express account is missing, the application fee is not answered or refused, or the account cannot receive
 * transfers.
 *
 * @package    local_stripeconnect
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class checkout_params {
    /** @var string Mode express without stored Express account. */
    public const REASON_NOEXPRESSACCOUNT = 'noexpressaccount';
    /** @var string No callback answered the application_fee hook. */
    public const REASON_NOAPPLICATIONFEE = 'noapplicationfee';
    /** @var string Stripe could not be asked about the Express account. */
    public const REASON_ACCOUNTUNAVAILABLE = 'accountunavailable';
    /** @var string The Express account cannot receive transfers. */
    public const REASON_TRANSFERSINACTIVE = 'transfersinactive';
    /** @var string A callback of the application_fee hook refused the checkout (e.g. the seller may not sell). */
    public const REASON_REFUSEDBYCALLBACK = 'refusedbycallback';

    /** @var int Suffix length that fits behind a platform prefix of up to 11 characters (22 in total). */
    private const DESCRIPTOR_SUFFIX_MAX_LENGTH = 9;

    /**
     * Constructor.
     *
     * @param connected_account_reader $accounts Reads the Express account from Stripe.
     * @param payment_repository $payments Stores the payment rows.
     * @param client_provider $clients Tells whether a live key is used.
     */
    public function __construct(
        /** @var connected_account_reader Reads the Express account from Stripe. */
        private readonly connected_account_reader $accounts,
        /** @var payment_repository Stores the payment rows. */
        private readonly payment_repository $payments,
        /** @var client_provider Tells whether a live key is used. */
        private readonly client_provider $clients
    ) {
    }

    /**
     * Adds the Stripe Connect parameters to the Checkout Session, or refuses the checkout.
     *
     * @param checkout_session_params $hook Hook of paygw_stripe.
     * @throws moodle_exception error_checkoutunavailable if the checkout is refused.
     */
    public function apply(checkout_session_params $hook): void {
        $settings = account_settings::load($hook->paymentaccountid);
        if (!$settings->is_express()) {
            return;
        }

        $accountid = $settings->get_expressaccount();
        if ($accountid === null) {
            $this->refuse($hook, self::REASON_NOEXPRESSACCOUNT, null);
        }

        $answer = $this->ask_application_fee($hook);
        if ($answer->get_refusal() !== null) {
            $this->refuse($hook, self::REASON_REFUSEDBYCALLBACK, $accountid, $answer->get_refusal());
        }
        $fee = $answer->get_fee();
        if ($fee === null) {
            $this->refuse($hook, self::REASON_NOAPPLICATIONFEE, $accountid);
        }
        $excluded = $this->ask_excluded_payment_methods($hook);

        try {
            $account = $this->accounts->read($hook->paymentaccountid, $accountid);
        } catch (moodle_exception $e) {
            $this->refuse($hook, self::REASON_ACCOUNTUNAVAILABLE, $accountid, (string)$e->debuginfo);
        }
        if (!$account->transfersactive) {
            $this->refuse($hook, self::REASON_TRANSFERSINACTIVE, $accountid);
        }

        $paymentid = $this->payments->create_open(
            paymentaccountid: $hook->paymentaccountid,
            component: $hook->component,
            paymentarea: $hook->paymentarea,
            itemid: $hook->itemid,
            mode: account_settings::MODE_EXPRESS,
            connectedaccount: $accountid,
            amount: (int)round($hook->amount * 100),
            currency: $hook->currency,
            applicationfeeamount: $fee,
            livemode: $this->clients->is_livemode($hook->paymentaccountid)
        );

        $hook->set_params($this->build_params(
            $hook->get_params(),
            $hook->paymentaccountid,
            $paymentid,
            $accountid,
            $fee,
            $excluded,
            self::descriptor_suffix($account->displayname)
        ));
    }

    /**
     * Asks local_marketplace (or any other callback) for the application fee.
     *
     * @param checkout_session_params $hook
     * @return application_fee The answered hook: fee in cents or null, and a refusal if any.
     */
    private function ask_application_fee(checkout_session_params $hook): application_fee {
        $question = new application_fee(
            $hook->paymentaccountid,
            $hook->component,
            $hook->paymentarea,
            $hook->itemid,
            $hook->amount,
            $hook->currency
        );
        \core\di::get(\core\hook\manager::class)->dispatch($question);
        return $question;
    }

    /**
     * Asks local_marketplace (or any other callback) which payment methods must not be offered.
     *
     * @param checkout_session_params $hook
     * @return string[] Stripe payment method types.
     */
    private function ask_excluded_payment_methods(checkout_session_params $hook): array {
        $question = new excluded_payment_methods(
            $hook->paymentaccountid,
            $hook->component,
            $hook->paymentarea,
            $hook->itemid
        );
        \core\di::get(\core\hook\manager::class)->dispatch($question);
        return $question->get_excluded();
    }

    /**
     * Builds the destination charge parameters on top of paygw_stripe's parameters.
     *
     * @param array $params Parameters from paygw_stripe.
     * @param int $paymentaccountid Payment account.
     * @param int $paymentid Id of the payment row.
     * @param string $accountid Express account receiving the money.
     * @param int $fee Application fee in cents.
     * @param string[] $excluded Payment method types to exclude.
     * @param string|null $suffix Statement descriptor suffix, null for none.
     * @return array
     */
    private function build_params(
        array $params,
        int $paymentaccountid,
        int $paymentid,
        string $accountid,
        int $fee,
        array $excluded,
        ?string $suffix
    ): array {
        $metadata = [
            'stripeconnect_paymentid' => (string)$paymentid,
            'paymentaccountid' => (string)$paymentaccountid,
        ];

        $intent = $params['payment_intent_data'] ?? [];
        unset($intent['on_behalf_of']);
        $intent['transfer_data'] = ['destination' => $accountid];
        if ($fee > 0) {
            $intent['application_fee_amount'] = $fee;
        }
        if ($suffix !== null) {
            $intent['statement_descriptor_suffix'] = $suffix;
        }
        $intent['metadata'] = array_merge($intent['metadata'] ?? [], $metadata);

        $params['payment_intent_data'] = $intent;
        $params['metadata'] = array_merge($params['metadata'] ?? [], $metadata);
        // A promotion code would lower the charge, while the fee and the seller's payment row keep the full price (#2905).
        $params['allow_promotion_codes'] = false;
        unset($params['discounts']);
        if ($excluded) {
            $params['excluded_payment_method_types'] = array_values(array_unique(
                array_merge($params['excluded_payment_method_types'] ?? [], $excluded)
            ));
        }
        return $params;
    }

    /**
     * Shortens a display name to a valid Stripe statement descriptor suffix.
     *
     * @param string|null $displayname Display name of the Express account.
     * @return string|null Suffix, or null if nothing valid is left.
     */
    private static function descriptor_suffix(?string $displayname): ?string {
        if ($displayname === null) {
            return null;
        }
        $clean = preg_replace('/[^A-Za-z0-9 &.,\-]/', '', core_text::specialtoascii($displayname));
        $clean = trim(preg_replace('/\s+/', ' ', $clean));
        $suffix = rtrim(substr($clean, 0, self::DESCRIPTOR_SUFFIX_MAX_LENGTH));
        return preg_match('/[A-Za-z]/', $suffix) ? $suffix : null;
    }

    /**
     * Logs the refusal for the admin and refuses the checkout with a neutral message for the customer.
     *
     * @param checkout_session_params $hook
     * @param string $reason One of the REASON_* constants.
     * @param string|null $accountid Express account, if known.
     * @param string $details Technical details for the debug info.
     * @throws moodle_exception Always.
     */
    private function refuse(checkout_session_params $hook, string $reason, ?string $accountid, string $details = ''): never {
        checkout_refused::create([
            'context' => \context_system::instance(),
            'other' => [
                'reason' => $reason,
                'paymentaccountid' => $hook->paymentaccountid,
                'component' => $hook->component,
                'paymentarea' => $hook->paymentarea,
                'itemid' => $hook->itemid,
                'connectedaccount' => $accountid,
            ],
        ])->trigger();

        throw new moodle_exception('error_checkoutunavailable', 'local_stripeconnect', '', null, trim("{$reason} {$details}"));
    }
}
