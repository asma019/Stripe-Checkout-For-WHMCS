<?php
/**
 * NovaStripe Checkout for WHMCS
 *
 * Webhook endpoint logic. The raw request body is verified against the
 * configured signing secrets with the official Stripe library, then paid
 * Checkout Sessions are handed to PaymentProcessor, which is the only code
 * path that credits a WHMCS invoice.
 *
 * Both the live and the sandbox signing secret are accepted, so one callback
 * URL can serve both Stripe webhook endpoints. The event's livemode flag then
 * decides whether it belongs to the mode the gateway is running in, which
 * keeps sandbox traffic from touching live invoices and the reverse.
 *
 * @see https://docs.stripe.com/webhooks
 * @see https://docs.stripe.com/checkout/fulfillment
 * @see https://developers.whmcs.com/payment-gateways/callbacks/
 *
 * Maintained by mehedims.com | https://mehedims.com
 * Source: https://github.com/asma019/Stripe-Checkout-For-WHMCS
 * Contact: hello@mehedims.com
 * @license MIT
 */

namespace NovaStripeCheckout;

class WebhookController
{
    /** Events the Stripe endpoint must subscribe to for payments to apply. */
    const REQUIRED_EVENTS = [
        'checkout.session.completed',
        'checkout.session.async_payment_succeeded',
    ];

    /** Events the module uses for logging and reconciliation. */
    const OPTIONAL_EVENTS = [
        'checkout.session.async_payment_failed',
        'checkout.session.expired',
        'charge.refunded',
        'refund.updated',
    ];

    /** @var Config */
    private $config;

    public function __construct(Config $config)
    {
        $this->config = $config;
    }

    /**
     * Handle one webhook delivery, emitting the HTTP status and body.
     *
     * @param string $payload   Raw request body
     * @param string $signature Stripe-Signature header value
     */
    public function handle($payload, $signature)
    {
        $secrets = $this->config->allWebhookSecrets();
        if (!$secrets) {
            $this->respond(500, 'No webhook signing secret is configured');

            return;
        }

        try {
            Autoloader::ensureStripeSdk();
        } catch (\Throwable $e) {
            Logger::transaction($this->config, ['error' => $e->getMessage()], 'Webhook Error');
            $this->respond(500, 'Stripe SDK unavailable');

            return;
        }

        $event = null;
        $lastError = '';
        foreach ($secrets as $secret) {
            try {
                $event = \Stripe\Webhook::constructEvent($payload, $signature, $secret);
                break;
            } catch (\UnexpectedValueException $e) {
                $this->respond(400, 'Invalid payload');

                return;
            } catch (\Stripe\Exception\SignatureVerificationException $e) {
                $lastError = $e->getMessage();
            } catch (\Throwable $e) {
                Logger::transaction($this->config, ['error' => $e->getMessage()], 'Webhook Error');
                $this->respond(500, 'Webhook processing error');

                return;
            }
        }

        if ($event === null) {
            // Unsigned or foreign payload. It is not written to the WHMCS
            // gateway log, which is for real transactions, but an operator
            // still needs to see it when a signing secret is wrong.
            Logger::event($this->config, ModuleLog::WARNING, 'webhook.bad_signature', 'Rejected a webhook whose signature did not match any configured secret.', [
                'error' => $lastError,
                'secrets_tried' => count($secrets),
            ]);
            $this->respond(400, 'Invalid signature');

            return;
        }

        try {
            $this->dispatch($event);
        } catch (\Throwable $e) {
            Logger::transaction(
                $this->config,
                ['event_id' => StripeData::value($event, 'id'), 'error' => $e->getMessage()],
                'Webhook Error'
            );
            // Non-2xx so Stripe retries transient failures.
            $this->respond(500, 'Webhook processing error');
        }
    }

    /**
     * @param \Stripe\Event $event
     */
    private function dispatch($event)
    {
        $type = (string) StripeData::value($event, 'type');
        $object = $event->data->object;

        switch ($type) {
            case 'checkout.session.completed':
            case 'checkout.session.async_payment_succeeded':
                $this->onCheckoutSession($event, $object);
                break;

            case 'checkout.session.async_payment_failed':
                $this->logEvent($event, $object, 'Payment Failed');
                Logger::event($this->config, ModuleLog::WARNING, 'payment.failed', 'A delayed payment failed at Stripe.', [
                    'session_id' => StripeData::value($object, 'id'),
                ]);
                $this->markFailed($object, 'The delayed payment failed at Stripe.');
                $this->respond(200, 'Failure recorded');
                break;

            case 'checkout.session.expired':
                $this->markFailed($object, 'The Checkout Session expired before payment.', PaymentStore::STATE_EXPIRED);
                $this->respond(200, 'Expiry recorded');
                break;

            case 'refund.updated':
            case 'charge.refunded':
                $this->onRefund($event, $object);
                break;

            default:
                $this->respond(200, 'Ignored event type: ' . $type);
        }
    }

    /**
     * @param \Stripe\Event $event
     * @param mixed         $session
     */
    private function onCheckoutSession($event, $session)
    {
        $processor = new PaymentProcessor($this->config);
        $result = $processor->creditFromSession($session, StripeData::value($event, 'id'), 'webhook');

        switch ($result['outcome']) {
            case PaymentProcessor::CREDITED:
            case PaymentProcessor::ALREADY_CREDITED:
            case PaymentProcessor::AWAITING_PAYMENT:
            case PaymentProcessor::EXPIRED:
            case PaymentProcessor::IGNORED:
            case PaymentProcessor::IN_PROGRESS:
                $this->respond(200, $result['message']);
                break;

            case PaymentProcessor::REJECTED:
                $this->logEvent($event, $session, 'Payment Rejected');
                // Acknowledged: retrying cannot change the outcome.
                $this->respond(200, $result['message']);
                break;

            default:
                // Transient: a non-2xx asks Stripe to deliver the event again.
                $this->respond(500, $result['message']);
        }
    }

    /**
     * @param \Stripe\Event $event
     * @param mixed         $object
     */
    private function onRefund($event, $object)
    {
        $paymentIntent = StripeData::value($object, 'payment_intent');
        $refundId = StripeData::value($object, 'id');
        $status = StripeData::value($object, 'status');

        if ($paymentIntent !== '' && StripeData::value($object, 'object') === 'refund') {
            PaymentStore::recordRefund($paymentIntent, $refundId, $status !== '' ? $status : 'updated');
        }

        $this->logEvent($event, $object, 'Refund Notice');
        Logger::event($this->config, ModuleLog::INFO, 'refund.notice', sprintf('Stripe reported a refund as %s.', $status !== '' ? $status : 'updated'), [
            'refund_id' => $refundId,
            'payment_intent' => $paymentIntent,
            'status' => $status,
        ]);
        $this->respond(200, 'Refund recorded');
    }

    /**
     * @param mixed  $session
     * @param string $reason
     * @param string $state
     */
    private function markFailed($session, $reason, $state = PaymentStore::STATE_FAILED)
    {
        $token = StripeData::metadata($session, StripeGateway::META_PAYMENT_TOKEN);
        $sessionId = StripeData::value($session, 'id');
        if ($token === '' || $sessionId === '') {
            return;
        }

        $store = new PaymentStore();
        $payment = $store->findForSession($token, $sessionId);
        if ($payment && $payment->state !== PaymentStore::STATE_PAID) {
            $store->markState($payment->id, $state, $reason);
        }
    }

    /**
     * @param \Stripe\Event $event
     * @param mixed         $object
     * @param string        $status
     */
    private function logEvent($event, $object, $status)
    {
        $summary = StripeData::summary($object);
        $summary['event_id'] = StripeData::value($event, 'id');
        $summary['event_type'] = StripeData::value($event, 'type');
        $summary['gateway_mode'] = $this->config->mode();
        Logger::transaction($this->config, $summary, $status);
    }

    /**
     * @param int    $status
     * @param string $body
     */
    private function respond($status, $body)
    {
        http_response_code($status);
        echo $body;
    }
}
