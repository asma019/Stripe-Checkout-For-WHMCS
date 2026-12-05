<?php
/**
 * NovaStripe Checkout for WHMCS
 *
 * Stripe API work: Checkout Session creation, session retrieval for
 * reconciliation, refunds, and the read-only probes the admin health check
 * uses.
 *
 * Flow:
 *   create Checkout Session (mode: payment)
 *     -> redirect the customer to session.url (Stripe-hosted page)
 *     -> return.php credits the invoice as soon as the customer comes back
 *     -> the Checkout webhook credits it too, whichever arrives first
 *
 * @see https://docs.stripe.com/payments/checkout/how-checkout-works
 * @see https://docs.stripe.com/api/checkout/sessions
 * @see https://docs.stripe.com/api/idempotent_requests
 *
 * Maintained by mehedims.com | https://mehedims.com
 * Source: https://github.com/asma019/Stripe-Checkout-For-WHMCS
 * Contact: hello@mehedims.com
 * @license MIT
 */

namespace NovaStripeCheckout;

class StripeGateway
{
    /** Metadata keys stored on the session and its PaymentIntent. */
    const META_INVOICE_ID = 'invoice_id';
    const META_ORIGINAL_AMOUNT = 'original_amount';
    const META_WHMCS_CURRENCY = 'whmcs_currency';
    const META_EXCHANGE_RATE = 'exchange_rate';
    const META_PAYMENT_TOKEN = 'novastripe_token';

    /** @var Config */
    private $config;

    /** @var \Stripe\StripeClient|null */
    private $client;

    public function __construct(Config $config)
    {
        $this->config = $config;
    }

    /**
     * @return \Stripe\StripeClient
     * @throws GatewayException
     */
    private function client()
    {
        if ($this->client === null) {
            Autoloader::ensureStripeSdk();
            if (class_exists('\\Stripe\\Stripe') && method_exists('\\Stripe\\Stripe', 'setAppInfo')) {
                \Stripe\Stripe::setAppInfo(
                    'NovaStripe Checkout for WHMCS',
                    Config::VERSION,
                    'https://github.com/asma019/Stripe-Checkout-For-WHMCS'
                );
            }
            $this->client = new \Stripe\StripeClient([
                'api_key' => $this->config->secretKey(),
            ]);
        }

        return $this->client;
    }

    /**
     * Turn a click on the Pay button into a Stripe-hosted Checkout page.
     *
     * The caller must pass the invoice balance it just read from WHMCS; this
     * method never trusts a client-supplied amount.
     *
     * @param int    $invoiceId
     * @param string $invoiceAmount   Balance due in the invoice currency
     * @param string $invoiceCurrency Invoice currency code
     * @param int    $clientId
     * @param string $customerEmail   Pre-fills the Checkout email field
     * @return array{action:string,url:string}
     * @throws GatewayException
     */
    public function preparePayment($invoiceId, $invoiceAmount, $invoiceCurrency, $clientId = 0, $customerEmail = '')
    {
        $this->config->assertUsable();

        $stripeCurrency = $this->config->stripeCurrency();
        $conversion = ExchangeRates::resolve($this->config, $invoiceCurrency, $stripeCurrency);
        $minorAmount = Currency::toMinorUnits((float) $invoiceAmount * $conversion['rate'], $stripeCurrency);
        Currency::assertChargeable($stripeCurrency, $minorAmount);

        $store = new PaymentStore();
        $payment = $store->create([
            'mode' => $this->config->mode(),
            'invoice_id' => $invoiceId,
            'client_id' => $clientId,
            'invoice_amount' => $invoiceAmount,
            'invoice_currency' => $invoiceCurrency,
            'stripe_currency' => $stripeCurrency,
            'stripe_amount' => $minorAmount,
            'exchange_rate' => $conversion['rate'],
            'rate_source' => $conversion['source'],
        ]);

        $session = $this->createSession([
            'invoice_id' => (int) $invoiceId,
            'invoice_amount' => (string) $invoiceAmount,
            'invoice_currency' => strtoupper((string) $invoiceCurrency),
            'stripe_currency' => $stripeCurrency,
            'minor_amount' => $minorAmount,
            'rate' => $conversion['rate'],
            'customer_email' => $customerEmail,
            'token' => $payment['token'],
        ]);

        $store->attachSession($payment['token'], (string) $session->id);

        if (empty($session->url)) {
            $store->markState($payment['id'], PaymentStore::STATE_FAILED, 'Checkout Session returned no redirect URL.');

            throw new GatewayException(
                sprintf('Checkout Session %s has no redirect URL for invoice %d.', $session->id, $invoiceId)
            );
        }

        Logger::event($this->config, ModuleLog::INFO, 'payment.started', sprintf(
            'Checkout opened for invoice %d: %s %s as %s %s.',
            $invoiceId,
            $invoiceAmount,
            strtoupper((string) $invoiceCurrency),
            $minorAmount,
            $stripeCurrency
        ), [
            'invoice_id' => $invoiceId,
            'payment_id' => $payment['id'],
            'session_id' => (string) $session->id,
            'rate' => $conversion['rate'],
            'rate_source' => $conversion['source'],
        ]);

        return ['action' => 'redirect', 'url' => (string) $session->url];
    }

    /**
     * @param array $data
     * @return \Stripe\Checkout\Session
     * @throws GatewayException
     */
    private function createSession(array $data)
    {
        $invoiceId = $data['invoice_id'];
        $metadata = [
            self::META_INVOICE_ID => (string) $invoiceId,
            self::META_ORIGINAL_AMOUNT => $data['invoice_amount'],
            self::META_WHMCS_CURRENCY => $data['invoice_currency'],
            self::META_EXCHANGE_RATE => (string) $data['rate'],
            self::META_PAYMENT_TOKEN => $data['token'],
        ];

        // Stripe substitutes the literal placeholder with the real session id,
        // which the return handler uses to confirm the payment immediately.
        $successUrl = $this->config->returnUrl()
            . '?invoice=' . $invoiceId
            . '&session_id={CHECKOUT_SESSION_ID}';

        $payload = [
            'mode' => 'payment',
            'client_reference_id' => (string) $invoiceId,
            'line_items' => [
                [
                    'price_data' => [
                        'currency' => strtolower($data['stripe_currency']),
                        'product_data' => ['name' => 'Invoice #' . $invoiceId],
                        'unit_amount' => $data['minor_amount'],
                    ],
                    'quantity' => 1,
                ],
            ],
            'metadata' => $metadata,
            // Copied onto the PaymentIntent as well: refunds look the charge
            // up by transaction id and need the invoice amount there.
            'payment_intent_data' => [
                'description' => 'Invoice #' . $invoiceId,
                'metadata' => $metadata,
            ],
            'success_url' => $successUrl,
            'cancel_url' => $this->config->invoiceUrl($invoiceId),
            'expires_at' => time() + $this->config->sessionExpiryMinutes() * 60,
            'billing_address_collection' => $this->config->billingAddressCollection(),
            'phone_number_collection' => ['enabled' => $this->config->collectPhoneNumber()],
        ];

        if ($this->config->checkoutLocale() !== 'auto') {
            $payload['locale'] = $this->config->checkoutLocale();
        }
        if ($this->config->allowPromotionCodes()) {
            $payload['allow_promotion_codes'] = true;
        }
        $paymentMethods = $this->config->allowedPaymentMethods();
        if ($paymentMethods !== null) {
            $payload['payment_method_types'] = $paymentMethods;
        }
        $descriptor = $this->config->statementDescriptor($invoiceId);
        if ($descriptor !== '') {
            $payload['payment_intent_data']['statement_descriptor'] = $descriptor;
        }
        if ($data['customer_email'] !== '' && $this->config->prefillEmail()) {
            $payload['customer_email'] = $data['customer_email'];
        }

        // The token makes the key unique per attempt, so a double-submitted
        // form replays one Stripe request instead of opening two sessions.
        $idempotencyKey = 'nsc-cs-' . hash('sha256', $data['token']);

        return $this->request('Checkout Session Create', function () use ($payload, $idempotencyKey) {
            return $this->client()->checkout->sessions->create($payload, ['idempotency_key' => $idempotencyKey]);
        });
    }

    /**
     * Read a Checkout Session back from Stripe. Used by the return handler and
     * the reconciler so a payment is confirmed by the API rather than by
     * anything the browser supplied.
     *
     * @param string $sessionId
     * @return \Stripe\Checkout\Session
     * @throws GatewayException
     */
    public function retrieveSession($sessionId)
    {
        return $this->request('Checkout Session Retrieve', function () use ($sessionId) {
            return $this->client()->checkout->sessions->retrieve((string) $sessionId, []);
        });
    }

    /**
     * Process a refund initiated from the WHMCS admin area.
     *
     * @param array $params WHMCS refund parameters
     * @return array WHMCS refund response (status/rawdata/transid/fees)
     */
    public function refund(array $params)
    {
        $transactionId = (string) ($params['transid'] ?? '');

        try {
            $calculator = new RefundCalculator(
                (float) ($params['amount'] ?? 0),
                $this->config->refundFixedFee(),
                $this->config->refundPercentFee()
            );

            try {
                $intent = $this->request('PaymentIntent Retrieve', function () use ($transactionId) {
                    return $this->client()->paymentIntents->retrieve($transactionId, [
                        'expand' => ['latest_charge'],
                    ]);
                });
            } catch (GatewayException $expandError) {
                // Accounts pinned to a pre-2022-11-15 API version cannot expand
                // latest_charge; retry plain and skip the refunded-so-far check.
                $intent = $this->request('PaymentIntent Retrieve', function () use ($transactionId) {
                    return $this->client()->paymentIntents->retrieve($transactionId, []);
                });
            }

            $captured = (int) $intent->amount_received;
            if ($captured <= 0) {
                throw new GatewayException('No captured amount available to refund.');
            }

            $alreadyRefunded = 0;
            if (isset($intent->latest_charge) && is_object($intent->latest_charge)) {
                $alreadyRefunded = (int) $intent->latest_charge->amount_refunded;
            }
            $remaining = $captured - $alreadyRefunded;
            if ($remaining <= 0) {
                throw new GatewayException('The charge is already fully refunded on Stripe.');
            }

            $minorAmount = $calculator->stripeMinorAmount(
                $captured,
                (float) StripeData::metadata($intent, self::META_ORIGINAL_AMOUNT)
            );
            // Clamp rounding overshoot; anything left over stays on Stripe.
            $minorAmount = min($minorAmount, $remaining);

            $refund = $this->request('Refund Create', function () use ($transactionId, $minorAmount, $params, $alreadyRefunded) {
                return $this->client()->refunds->create(
                    [
                        'payment_intent' => $transactionId,
                        'amount' => $minorAmount,
                        'metadata' => [
                            self::META_INVOICE_ID => (string) ($params['invoiceid'] ?? ''),
                            'whmcs_refund_amount' => (string) ($params['amount'] ?? ''),
                        ],
                    ],
                    [
                        // Distinct per remaining balance so an identical retry
                        // dedupes, while a second same-sized refund goes through.
                        'idempotency_key' => 'nsc-refund-' . hash('sha256', $transactionId . '|' . $minorAmount . '|' . $alreadyRefunded),
                    ]
                );
            });

            PaymentStore::recordRefund($transactionId, (string) $refund->id, (string) $refund->status);
            Logger::event(
                $this->config,
                $refund->status === 'succeeded' ? ModuleLog::INFO : ModuleLog::WARNING,
                'refund.created',
                sprintf('Refund of %d %s is %s.', $minorAmount, strtoupper((string) $refund->currency), (string) $refund->status),
                [
                    'invoice_id' => (int) ($params['invoiceid'] ?? 0),
                    'refund_id' => (string) $refund->id,
                    'payment_intent' => $transactionId,
                    'requested' => (string) ($params['amount'] ?? ''),
                    'fees_withheld' => $calculator->fees(),
                ]
            );

            if ($refund->status === 'failed' || $refund->status === 'canceled') {
                return [
                    'status' => 'declined',
                    'rawdata' => $refund->toArray(),
                    'transid' => $refund->id,
                    'fees' => 0,
                ];
            }

            if ($refund->status === 'pending') {
                // Stripe has accepted the refund but has not settled it. WHMCS
                // has no pending refund state, so it is recorded and surfaced
                // in the admin health check until Stripe confirms it.
                Logger::transaction(
                    $this->config,
                    ['refund_id' => $refund->id, 'payment_intent' => $transactionId, 'amount' => $minorAmount],
                    'Refund Pending'
                );
            }

            return [
                'status' => 'success',
                'rawdata' => $refund->toArray(),
                'transid' => $refund->id,
                'fees' => $calculator->fees(),
            ];
        } catch (\Throwable $e) {
            Logger::event($this->config, ModuleLog::ERROR, 'refund.failed', 'Refund failed: ' . $e->getMessage(), [
                'invoice_id' => (int) ($params['invoiceid'] ?? 0),
                'payment_intent' => $transactionId,
                'requested' => (string) ($params['amount'] ?? ''),
            ]);

            return [
                'status' => 'error',
                'rawdata' => $e->getMessage(),
                'transid' => $transactionId,
                'fees' => 0,
            ];
        }
    }

    /**
     * Read-only account probe for the admin health check.
     *
     * @return array{ok:bool,detail:string,livemode:bool|null}
     */
    public function probeAccount()
    {
        try {
            $balance = $this->client()->balance->retrieve([]);
            $livemode = StripeData::isLiveMode($balance);
            $currencies = [];
            foreach ((array) ($balance->available ?? []) as $entry) {
                $code = strtoupper(StripeData::value($entry, 'currency'));
                if ($code !== '') {
                    $currencies[] = $code;
                }
            }

            return [
                'ok' => true,
                'livemode' => $livemode,
                'detail' => sprintf(
                    'Connected in %s mode. Settlement currencies: %s.',
                    $livemode ? 'live' : 'test',
                    $currencies ? implode(', ', array_unique($currencies)) : 'none reported'
                ),
            ];
        } catch (\Throwable $e) {
            return ['ok' => false, 'livemode' => null, 'detail' => $e->getMessage()];
        }
    }

    /**
     * Confirm a webhook endpoint for this installation exists in Stripe and
     * subscribes to the events the module needs.
     *
     * @param string[] $requiredEvents
     * @return array{ok:bool,detail:string}
     */
    public function probeWebhookEndpoint(array $requiredEvents)
    {
        try {
            $endpoints = $this->client()->webhookEndpoints->all(['limit' => 100]);
        } catch (\Throwable $e) {
            return ['ok' => false, 'detail' => 'Could not list webhook endpoints: ' . $e->getMessage()];
        }

        $target = $this->config->callbackUrl();
        $match = null;
        foreach ($endpoints->data as $endpoint) {
            if (rtrim(StripeData::value($endpoint, 'url'), '/') === rtrim($target, '/')) {
                $match = $endpoint;
                break;
            }
        }

        if ($match === null) {
            return ['ok' => false, 'detail' => 'No Stripe webhook endpoint points at ' . $target];
        }
        if (StripeData::value($match, 'status') === 'disabled') {
            return ['ok' => false, 'detail' => 'The Stripe webhook endpoint for this site is disabled.'];
        }

        $subscribed = (array) ($match->enabled_events ?? []);
        if (in_array('*', $subscribed, true)) {
            return ['ok' => true, 'detail' => 'Endpoint receives all events.'];
        }

        $missing = array_values(array_diff($requiredEvents, $subscribed));
        if ($missing) {
            return ['ok' => false, 'detail' => 'Endpoint is missing required events: ' . implode(', ', $missing)];
        }

        return ['ok' => true, 'detail' => 'Endpoint is enabled with all required events.'];
    }

    /**
     * Run a Stripe API call with module-log instrumentation.
     *
     * @param string   $action
     * @param callable $call
     * @return mixed
     * @throws GatewayException on Stripe API errors
     */
    private function request($action, callable $call)
    {
        try {
            $result = $call();
            Logger::module($this->config, $action, ['mode' => $this->config->mode()], StripeData::summary($result));

            return $result;
        } catch (\Stripe\Exception\ApiErrorException $e) {
            Logger::module($this->config, $action, ['mode' => $this->config->mode()], 'ERROR: ' . $e->getMessage());

            throw new GatewayException($action . ' failed: ' . $e->getMessage());
        } catch (\Throwable $e) {
            Logger::module($this->config, $action, ['mode' => $this->config->mode()], 'ERROR: ' . $e->getMessage());

            throw new GatewayException($action . ' failed: ' . $e->getMessage());
        }
    }
}
