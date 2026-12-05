<?php
/**
 * NovaStripe Checkout for WHMCS
 *
 * The single place a Stripe payment turns into a WHMCS invoice payment.
 * Webhook deliveries, the Checkout return page and cron reconciliation all
 * call it, so an invoice is credited exactly once no matter which of them
 * observes the payment first.
 *
 * A payment is applied only when every one of these holds:
 *   - the Checkout Session reports payment_status = paid
 *   - the session's livemode matches the gateway's configured mode
 *   - the session carries a token issued by this module
 *   - a stored payment record matches that token and session id
 *   - the amount and currency Stripe charged match the stored record
 *   - this process wins the atomic claim on that record
 *
 * @see https://docs.stripe.com/checkout/fulfillment
 * @see https://developers.whmcs.com/payment-gateways/callbacks/
 *
 * Maintained by mehedims.com | https://mehedims.com
 * Source: https://github.com/asma019/Stripe-Checkout-For-WHMCS
 * Contact: hello@mehedims.com
 * @license MIT
 */

namespace NovaStripeCheckout;

use WHMCS\Database\Capsule;

class PaymentProcessor
{
    /** Outcome codes returned to the caller. */
    const CREDITED = 'credited';
    const ALREADY_CREDITED = 'already_credited';
    const AWAITING_PAYMENT = 'awaiting_payment';
    const EXPIRED = 'expired';
    const IGNORED = 'ignored';
    const IN_PROGRESS = 'in_progress';
    const REJECTED = 'rejected';
    const RETRY = 'retry';

    /** @var Config */
    private $config;

    public function __construct(Config $config)
    {
        $this->config = $config;
    }

    /**
     * Apply a Checkout Session to its invoice.
     *
     * @param mixed  $session Stripe Checkout Session (object or array)
     * @param string $eventId Stripe event id, or '' outside webhook delivery
     * @param string $via     webhook|return|reconcile
     * @return array{outcome:string,message:string,invoice_id:int}
     */
    public function creditFromSession($session, $eventId, $via)
    {
        $sessionId = StripeData::value($session, 'id');
        $token = StripeData::metadata($session, StripeGateway::META_PAYMENT_TOKEN);
        $paymentStatus = StripeData::value($session, 'payment_status');
        $sessionStatus = StripeData::value($session, 'status');

        if ($sessionId === '' || $token === '') {
            // Another integration on the same Stripe account, or a session
            // created before this module owned the gateway.
            Logger::event($this->config, ModuleLog::DEBUG, 'webhook.ignored', 'Ignored a Checkout Session that this module did not create.', [
                'session_id' => $sessionId,
                'via' => $via,
            ]);

            return $this->result(self::IGNORED, 'Session was not created by this module.', 0);
        }

        if (StripeData::isLiveMode($session) === $this->config->isSandbox()) {
            Logger::event($this->config, ModuleLog::WARNING, 'payment.mode_mismatch', 'Discarded a payment from the other Stripe mode.', [
                'session_id' => $sessionId,
                'session_mode' => StripeData::isLiveMode($session) ? 'live' : 'sandbox',
                'gateway_mode' => $this->config->mode(),
                'via' => $via,
            ]);

            return $this->result(
                self::IGNORED,
                sprintf('Session belongs to %s mode; gateway is in %s mode.', StripeData::isLiveMode($session) ? 'live' : 'sandbox', $this->config->mode()),
                0
            );
        }

        $store = new PaymentStore();
        $payment = $store->findForSession($token, $sessionId);
        if (!$payment) {
            Logger::event($this->config, ModuleLog::ERROR, 'payment.unknown_session', 'Refused a payment with no matching record.', [
                'session_id' => $sessionId,
                'via' => $via,
            ]);

            return $this->result(self::REJECTED, 'No stored payment record matches this session.', 0);
        }

        $invoiceId = (int) $payment->invoice_id;

        if ($payment->state === PaymentStore::STATE_PAID) {
            return $this->result(self::ALREADY_CREDITED, 'Payment was already credited.', $invoiceId);
        }

        if ($paymentStatus !== 'paid') {
            if ($sessionStatus === 'expired') {
                $store->markState($payment->id, PaymentStore::STATE_EXPIRED, 'Checkout Session expired before payment.');
                Logger::event($this->config, ModuleLog::INFO, 'payment.expired', 'Checkout expired before the customer paid.', [
                    'invoice_id' => $invoiceId,
                    'payment_id' => $payment->id,
                    'session_id' => $sessionId,
                ]);

                return $this->result(self::EXPIRED, 'Checkout Session expired before payment.', $invoiceId);
            }

            // Delayed methods (bank debits, vouchers) settle later and arrive
            // on checkout.session.async_payment_succeeded.
            return $this->result(self::AWAITING_PAYMENT, 'Payment has not been collected yet.', $invoiceId);
        }

        $chargedAmount = (int) StripeData::value($session, 'amount_total');
        $chargedCurrency = strtoupper(StripeData::value($session, 'currency'));
        if ($chargedAmount !== (int) $payment->stripe_amount || $chargedCurrency !== (string) $payment->stripe_currency) {
            $store->markState(
                $payment->id,
                PaymentStore::STATE_FAILED,
                sprintf(
                    'Stripe charged %d %s but the record expects %d %s.',
                    $chargedAmount,
                    $chargedCurrency,
                    (int) $payment->stripe_amount,
                    (string) $payment->stripe_currency
                )
            );

            Logger::event($this->config, ModuleLog::ERROR, 'payment.amount_mismatch', 'Refused a payment whose amount does not match the record.', [
                'invoice_id' => $invoiceId,
                'payment_id' => $payment->id,
                'charged' => $chargedAmount . ' ' . $chargedCurrency,
                'expected' => $payment->stripe_amount . ' ' . $payment->stripe_currency,
                'via' => $via,
            ]);

            return $this->result(self::REJECTED, 'Charged amount does not match the stored payment record.', $invoiceId);
        }

        $transactionId = StripeData::value($session, 'payment_intent');
        if ($transactionId === '') {
            // Stripe has not attached the PaymentIntent yet; a retry will.
            return $this->result(self::RETRY, 'Paid session has no PaymentIntent yet.', $invoiceId);
        }

        if ($this->transactionExists($transactionId)) {
            $store->markPaid($payment->id, $transactionId, $eventId, $via);

            return $this->result(self::ALREADY_CREDITED, 'Transaction is already recorded in WHMCS.', $invoiceId);
        }

        if (!$store->claimForCrediting($payment->id)) {
            // Another delivery holds the claim. Reporting this as credited
            // would be a lie if that process then failed, so it is left open:
            // the next delivery sees the final state, and the reconciler takes
            // over a claim its holder never released.
            return $this->result(self::IN_PROGRESS, 'Another process is crediting this payment.', $invoiceId);
        }

        try {
            $this->applyToInvoice($invoiceId, $transactionId, (string) $payment->invoice_amount, $session, $via);
            $store->markPaid($payment->id, $transactionId, $eventId, $via);
        } catch (\Throwable $e) {
            $store->release($payment->id, $e->getMessage());
            Logger::event($this->config, ModuleLog::ERROR, 'payment.credit_failed', 'Could not apply a payment; it will be retried.', [
                'invoice_id' => $invoiceId,
                'payment_id' => $payment->id,
                'transaction_id' => $transactionId,
                'error' => $e->getMessage(),
                'via' => $via,
            ]);
            Logger::transaction(
                $this->config,
                ['invoice_id' => $invoiceId, 'transaction_id' => $transactionId, 'error' => $e->getMessage()],
                'Payment Error'
            );

            return $this->result(self::RETRY, 'Could not apply the payment: ' . $e->getMessage(), $invoiceId);
        }

        Logger::event($this->config, ModuleLog::INFO, 'payment.credited', sprintf(
            'Invoice %d marked paid: %s %s charged as %s %s.',
            $invoiceId,
            $payment->invoice_amount,
            $payment->invoice_currency,
            $payment->stripe_amount,
            $payment->stripe_currency
        ), [
            'invoice_id' => $invoiceId,
            'payment_id' => $payment->id,
            'transaction_id' => $transactionId,
            'via' => $via,
            'rate' => $payment->exchange_rate,
            'rate_source' => $payment->rate_source,
        ]);

        return $this->result(self::CREDITED, 'Payment applied to invoice ' . $invoiceId . '.', $invoiceId);
    }

    /**
     * Record the payment against the invoice using the WHMCS payment helper.
     *
     * @param int    $invoiceId
     * @param string $transactionId
     * @param string $amount
     * @param mixed  $session
     * @param string $via
     * @throws \RuntimeException when the invoice is not usable
     */
    private function applyToInvoice($invoiceId, $transactionId, $amount, $session, $via)
    {
        if (!function_exists('addInvoicePayment')) {
            throw new \RuntimeException('WHMCS invoice functions are unavailable.');
        }

        $invoice = Capsule::table('tblinvoices')->where('id', $invoiceId)->first();
        if (!$invoice) {
            throw new \RuntimeException('Invoice ' . $invoiceId . ' no longer exists.');
        }

        $log = StripeData::summary($session, 'credited via ' . $via);
        $log['invoice_id'] = $invoiceId;
        $log['invoice_status'] = (string) $invoice->status;
        $log['transaction_id'] = $transactionId;
        $log['applied_amount'] = $amount;
        $log['gateway_module'] = $this->config->gatewayModuleName();
        $log['mode'] = $this->config->mode();
        Logger::transaction($this->config, $log, 'Successful');

        addInvoicePayment(
            $invoiceId,
            $transactionId,
            $amount,
            0,
            $this->config->gatewayModuleName()
        );
    }

    /**
     * WHMCS rejects duplicate transaction ids in its own callback helper, but
     * that helper halts the request. The return page and the cron reconciler
     * need the same answer without dying, so the check is done directly.
     *
     * @param string $transactionId
     * @return bool
     */
    private function transactionExists($transactionId)
    {
        try {
            return Capsule::table('tblaccounts')
                ->where('transid', (string) $transactionId)
                ->exists();
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * @param string $outcome
     * @param string $message
     * @param int    $invoiceId
     * @return array{outcome:string,message:string,invoice_id:int}
     */
    private function result($outcome, $message, $invoiceId)
    {
        return ['outcome' => $outcome, 'message' => $message, 'invoice_id' => (int) $invoiceId];
    }
}
