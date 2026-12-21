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

use paygw_stripe\hook\checkout_session_params;

/**
 * Callbacks of local_stripeconnect for hooks of other plugins.
 *
 * @package    local_stripeconnect
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class hook_callbacks {
    /**
     * Adds the Stripe Connect parameters to a paygw_stripe Checkout Session.
     *
     * @param checkout_session_params $hook
     */
    public static function checkout_session_params(checkout_session_params $hook): void {
        \core\di::get(checkout_params::class)->apply($hook);
    }

    /**
     * Blocks the cancellation of a cart purchase while its payment is disputed at the bank (#2651).
     *
     * Stripe refuses refunds of a disputed charge; the bank pays the customer back if the dispute is lost.
     *
     * @param \local_shopping_cart\hook\purchase_cancellable $hook
     */
    public static function purchase_cancellable(\local_shopping_cart\hook\purchase_cancellable $hook): void {
        if ($hook->is_blocked()) {
            return;
        }
        $payment = \core\di::get(payment_repository::class)->find_latest_checkout(
            'local_shopping_cart',
            'main',
            (string)$hook->identifier
        );
        if (
            $payment
            && $payment->status === payment_repository::STATUS_DISPUTED
            && (!$hook->paymentaccountid || (int)$payment->paymentaccountid === $hook->paymentaccountid)
        ) {
            $hook->block(get_string('error_canceldisputed', 'local_stripeconnect'));
        }
    }

    /**
     * Pays a local_shopping_cart payment back through Stripe (#2637).
     *
     * Payments Stripe does not know (other gateways, cash) stay unanswered, so the cart has them paid back outside.
     *
     * @param \local_shopping_cart\hook\gateway_refund $hook
     */
    public static function gateway_refund(\local_shopping_cart\hook\gateway_refund $hook): void {
        if ($hook->is_answered() || $hook->amount <= 0 || $hook->paymentaccountid <= 0) {
            return;
        }
        try {
            $result = \core\di::get(refund_service::class)->refund(
                $hook->paymentaccountid,
                $hook->component,
                $hook->paymentarea,
                (string)$hook->identifier,
                $hook->amount,
                $hook->reason,
                $hook->idempotencykey
            );
        } catch (\moodle_exception $e) {
            // No Stripe keys on this payment account: not a Stripe payment.
            return;
        }
        $status = match ($result->status) {
            refund_result::STATUS_SUCCEEDED => \local_shopping_cart\hook\gateway_refund::STATUS_SUCCEEDED,
            refund_result::STATUS_PENDING => \local_shopping_cart\hook\gateway_refund::STATUS_PENDING,
            refund_result::STATUS_FAILED => \local_shopping_cart\hook\gateway_refund::STATUS_FAILED,
            refund_result::STATUS_DISPUTED => \local_shopping_cart\hook\gateway_refund::STATUS_DISPUTED,
            default => null,
        };
        if ($status !== null) {
            $hook->set_result($status, $result->refundid, $result->error);
        }
    }
}
