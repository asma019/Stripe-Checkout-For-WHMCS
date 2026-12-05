<?php
/**
 * NovaStripe Checkout for WHMCS
 *
 * Typed view over the raw gateway parameter array WHMCS passes around.
 * Every module setting is read, normalised and validated here so the rest
 * of the module never touches raw admin input.
 *
 * Maintained by mehedims.com | https://mehedims.com
 * Source: https://github.com/asma019/Stripe-Checkout-For-WHMCS
 * Contact: hello@mehedims.com
 * @license MIT
 */

namespace NovaStripeCheckout;

use WHMCS\Database\Capsule;

class Config
{
    const MODULE_NAME = 'novastripe_checkout';
    const VERSION = '3.0.6';

    /** Exchange-rate sources the module accepts (also the dropdown options). */
    const EXCHANGE_SOURCES = [
        'neutrino' => 'Default (Neutrino)',
        'wise' => 'Wise',
        'visa' => 'Visa',
        'unionpay' => 'UnionPay',
        'coinbase' => 'Coinbase',
    ];

    /** Stripe Checkout payment method types this module may request. */
    const PAYMENT_METHODS = [
        'card', 'alipay', 'amazon_pay', 'bancontact', 'blik', 'boleto',
        'cashapp', 'eps', 'fpx', 'giropay', 'grabpay', 'ideal', 'klarna',
        'konbini', 'link', 'mobilepay', 'oxxo', 'p24', 'paynow', 'paypal',
        'pix', 'promptpay', 'revolut_pay', 'sepa_debit', 'sofort', 'swish',
        'twint', 'us_bank_account', 'wechat_pay',
    ];

    /** Locales Stripe Checkout accepts, plus auto. */
    const LOCALES = [
        'auto' => 'Browser default',
        'en' => 'English',
        'en-GB' => 'English (UK)',
        'bg' => 'Bulgarian',
        'cs' => 'Czech',
        'da' => 'Danish',
        'de' => 'German',
        'el' => 'Greek',
        'es' => 'Spanish',
        'es-419' => 'Spanish (Latin America)',
        'et' => 'Estonian',
        'fi' => 'Finnish',
        'fil' => 'Filipino',
        'fr' => 'French',
        'fr-CA' => 'French (Canada)',
        'hr' => 'Croatian',
        'hu' => 'Hungarian',
        'id' => 'Indonesian',
        'it' => 'Italian',
        'ja' => 'Japanese',
        'ko' => 'Korean',
        'lt' => 'Lithuanian',
        'lv' => 'Latvian',
        'ms' => 'Malay',
        'mt' => 'Maltese',
        'nb' => 'Norwegian',
        'nl' => 'Dutch',
        'pl' => 'Polish',
        'pt' => 'Portuguese',
        'pt-BR' => 'Portuguese (Brazil)',
        'ro' => 'Romanian',
        'ru' => 'Russian',
        'sk' => 'Slovak',
        'sl' => 'Slovenian',
        'sv' => 'Swedish',
        'th' => 'Thai',
        'tr' => 'Turkish',
        'vi' => 'Vietnamese',
    ];

    /** @var array Raw gateway params from WHMCS */
    private $params;

    public function __construct(array $params)
    {
        $this->params = $params;
    }

    /**
     * Load the live gateway configuration from WHMCS.
     *
     * @return self
     */
    /** @var self|null Settings already loaded this request */
    private static $loaded;

    public static function load()
    {
        if (self::$loaded !== null) {
            return self::$loaded;
        }

        // The addon area and hook context do not always have the gateway
        // helpers loaded. Without this, every setting would silently read as
        // empty and the health check would report a working gateway as
        // unconfigured.
        if (!function_exists('getGatewayVariables')) {
            $gatewayFunctions = dirname(__DIR__, 3) . '/includes/gatewayfunctions.php';
            if (is_file($gatewayFunctions)) {
                require_once $gatewayFunctions;
            }
        }

        $params = function_exists('getGatewayVariables')
            ? (array) getGatewayVariables(self::MODULE_NAME)
            : [];

        return self::$loaded = new self($params);
    }

    /** Forget the memoised settings, after they have been changed. */
    public static function flush()
    {
        self::$loaded = null;
    }

    /**
     * Settings read straight from the gateway table.
     *
     * The gateway's own _config() function runs while WHMCS is still building
     * the configuration array, and it is handed no parameters, so neither the
     * usual $params nor getGatewayVariables() is available there. This reads
     * the stored settings directly instead.
     *
     * Password fields stay encrypted in that table, so only non-secret
     * settings may be read from the result.
     *
     * @return self
     */
    public static function fromDatabase()
    {
        $settings = [];

        try {
            foreach (Capsule::table('tblpaymentgateways')->where('gateway', self::MODULE_NAME)->get() as $row) {
                $settings[(string) $row->setting] = (string) $row->value;
            }
        } catch (\Throwable $e) {
            $settings = [];
        }

        return new self($settings);
    }

    /** @return bool Whether the gateway is activated in WHMCS */
    public function isActivated()
    {
        return !empty($this->params['type']);
    }

    /**
     * Sandbox (Stripe test mode) switch. Test mode uses the test key pair and
     * only accepts Stripe events whose livemode flag is false, so sandbox
     * traffic can never credit invoices from live keys or the reverse.
     *
     * @return bool
     */
    public function isSandbox()
    {
        return !empty($this->params['TestMode']);
    }

    /** @return string 'sandbox' or 'live' */
    public function mode()
    {
        return $this->isSandbox() ? 'sandbox' : 'live';
    }

    /** @return string Stripe secret key for the active mode */
    public function secretKey()
    {
        $key = $this->isSandbox()
            ? ($this->params['StripeSkTest'] ?? '')
            : ($this->params['StripeSkLive'] ?? '');

        return trim((string) $key);
    }

    /** @return string Webhook signing secret for the active mode */
    public function webhookSecret()
    {
        $secret = $this->isSandbox()
            ? ($this->params['StripeWebhookKeyTest'] ?? '')
            : ($this->params['StripeWebhookKey'] ?? '');

        return trim((string) $secret);
    }

    /**
     * Every configured signing secret. The webhook endpoint verifies against
     * each one so a single callback URL can serve both the sandbox and live
     * Stripe webhook endpoints; the event's livemode flag then decides
     * whether the event belongs to the active mode.
     *
     * @return string[]
     */
    public function allWebhookSecrets()
    {
        $secrets = [
            trim((string) ($this->params['StripeWebhookKey'] ?? '')),
            trim((string) ($this->params['StripeWebhookKeyTest'] ?? '')),
        ];

        return array_values(array_unique(array_filter($secrets)));
    }

    /**
     * @return bool Whether the active secret key matches the active mode
     */
    public function secretKeyMatchesMode()
    {
        $key = $this->secretKey();
        if ($key === '') {
            return false;
        }

        return $this->isSandbox()
            ? strpos($key, 'sk_test_') === 0 || strpos($key, 'rk_test_') === 0
            : strpos($key, 'sk_live_') === 0 || strpos($key, 'rk_live_') === 0;
    }

    /** @return string Uppercase ISO code of the currency charged on Stripe */
    public function stripeCurrency()
    {
        return strtoupper(trim((string) ($this->params['StripeCurrency'] ?? '')));
    }

    /** @return string One of the EXCHANGE_SOURCES keys */
    public function exchangeSource()
    {
        $source = strtolower(trim((string) ($this->params['ExchangeType'] ?? '')));

        return array_key_exists($source, self::EXCHANGE_SOURCES) ? $source : 'neutrino';
    }

    /** @return bool Whether cross-currency conversion is permitted */
    public function allowCurrencyConversion()
    {
        return !empty($this->params['AllowCurrencyConversion']);
    }

    /** @return int Minutes a fetched rate table stays usable (5 to 1440) */
    public function rateCacheMinutes()
    {
        $minutes = (int) ($this->params['RateCacheMinutes'] ?? 60);

        return max(5, min(1440, $minutes));
    }

    /**
     * Largest tolerated move against the last cached rate, in percent.
     * A larger jump is treated as bad upstream data and rejected.
     *
     * @return float
     */
    public function rateMaxDeviationPercent()
    {
        $percent = (float) ($this->params['RateMaxDeviation'] ?? 10);

        return $percent <= 0 ? 0.0 : min(100.0, $percent);
    }

    /**
     * Administrator-managed rate that bypasses the remote rate source
     * entirely. Returns 0.0 when no fixed rate is configured.
     *
     * @return float
     */
    public function fixedExchangeRate()
    {
        $rate = (float) ($this->params['FixedExchangeRate'] ?? 0);

        return $rate > 0 ? $rate : 0.0;
    }

    /** @return int Checkout Session lifetime in minutes (30 to 1440) */
    public function sessionExpiryMinutes()
    {
        $minutes = (int) ($this->params['SessionExpiryMinutes'] ?? 60);

        return max(30, min(1440, $minutes));
    }

    /** @return string Checkout locale accepted by Stripe, or auto */
    public function checkoutLocale()
    {
        $locale = (string) ($this->params['CheckoutLocale'] ?? 'auto');

        return array_key_exists($locale, self::LOCALES) ? $locale : 'auto';
    }

    /** @return bool */
    public function collectPhoneNumber()
    {
        return !empty($this->params['CollectPhoneNumber']);
    }

    /** @return string auto or required */
    public function billingAddressCollection()
    {
        return ($this->params['BillingAddressCollection'] ?? 'auto') === 'required' ? 'required' : 'auto';
    }

    /** @return bool */
    public function allowPromotionCodes()
    {
        return !empty($this->params['AllowPromotionCodes']);
    }

    /** @return bool Pre-fill the Checkout email field from the client record */
    public function prefillEmail()
    {
        return !isset($this->params['PrefillEmail']) || !empty($this->params['PrefillEmail']);
    }

    /**
     * Credit the invoice as soon as the customer returns from Stripe, instead
     * of waiting for the webhook. The payment is still verified against the
     * Stripe API and the module's own payment record, and crediting stays
     * single-shot, so this only removes webhook latency.
     *
     * @return bool
     */
    public function autoCreditOnReturn()
    {
        return !isset($this->params['AutoCreditOnReturn']) || !empty($this->params['AutoCreditOnReturn']);
    }

    /** @return bool Reconcile unfinished payments from the WHMCS cron */
    public function autoReconcile()
    {
        return !isset($this->params['AutoReconcile']) || !empty($this->params['AutoReconcile']);
    }

    /**
     * @return array|null Explicit Checkout payment methods, or null to let the
     *                    Stripe Dashboard decide which methods are offered
     */
    public function allowedPaymentMethods()
    {
        if (($this->params['PaymentMethodMode'] ?? 'dashboard') !== 'restricted') {
            return null;
        }

        $configured = array_filter(array_map(
            static function ($method) {
                return strtolower(trim($method));
            },
            explode(',', (string) ($this->params['AllowedPaymentMethods'] ?? ''))
        ));
        $methods = array_values(array_intersect(array_unique($configured), self::PAYMENT_METHODS));

        return $methods ?: ['card'];
    }

    /**
     * Full statement descriptor override, shown on the customer's statement
     * in place of the account's default descriptor.
     *
     * Non-card charges always accept it. For card charges the behaviour is
     * account-dependent: accounts on the newer prefix+suffix descriptor model
     * reject the parameter, while accounts opened before that model keep the
     * historical full-override behaviour. The template may contain {invoice},
     * replaced with the invoice id. The result is sanitised to Stripe's rules:
     * printable ASCII without < > \ ' " *, 5-22 characters with at least one
     * letter, otherwise '' so nothing is sent.
     *
     * @see https://docs.stripe.com/get-started/account/statement-descriptors
     *
     * @param int|string $invoiceId
     * @return string Sanitised descriptor, or '' to leave the account default
     */
    public function statementDescriptor($invoiceId)
    {
        $template = trim((string) ($this->params['StatementDescriptor'] ?? ''));
        if ($template === '') {
            return '';
        }

        $text = str_replace('{invoice}', (string) $invoiceId, $template);
        $text = preg_replace('/[^\x20-\x7E]/', '', $text);
        $text = str_replace(['<', '>', '\\', "'", '"', '*'], '', $text);
        $text = trim(substr(trim($text), 0, 22));

        return strlen($text) >= 5 && preg_match('/[A-Za-z]/', $text) ? $text : '';
    }

    /**
     * Lowest severity written to the module's own activity log.
     *
     * @return string debug|info|warning|error
     */
    public function logThreshold()
    {
        $level = strtolower(trim((string) ($this->params['LogLevel'] ?? 'info')));

        return in_array($level, ['debug', 'info', 'warning', 'error'], true) ? $level : 'info';
    }

    /**
     * How many log entries to keep. Older entries are deleted automatically
     * once this is exceeded, so the table can never grow without bound.
     *
     * @return int
     */
    public function logRetention()
    {
        $retention = (int) ($this->params['LogRetention'] ?? 500);

        return max(50, min(10000, $retention));
    }

    /** @return bool Whether to check GitHub for new releases */
    public function updateCheckEnabled()
    {
        return !isset($this->params['UpdateCheck']) || !empty($this->params['UpdateCheck']);
    }

    /** @return int Hours a release check result is reused (1 to 168) */
    public function updateCheckHours()
    {
        $hours = (int) ($this->params['UpdateCheckHours'] ?? 12);

        return max(1, min(168, $hours));
    }

    /**
     * Whether an administrator may install an update from the admin area.
     * Off by default: it overwrites live payment code, so it is opt-in.
     *
     * @return bool
     */
    public function allowOneClickUpdate()
    {
        return !empty($this->params['AllowOneClickUpdate']);
    }

    /** @return bool Whether pre-release versions count as available updates */
    public function includePrereleases()
    {
        return !empty($this->params['IncludePrereleases']);
    }

    /** @return float Fixed fee deducted from refunds, in invoice currency */
    public function refundFixedFee()
    {
        return max(0.0, (float) ($this->params['RefundFixed'] ?? 0));
    }

    /** @return float Percentage fee deducted from refunds */
    public function refundPercentFee()
    {
        return max(0.0, (float) ($this->params['RefundPercent'] ?? 0));
    }

    /** @return string WHMCS base URL with a single trailing slash */
    public function systemUrl()
    {
        $url = trim((string) ($this->params['systemurl'] ?? ''));
        if ($url === '' && defined('WHMCS_URL')) {
            $url = (string) WHMCS_URL;
        }

        return rtrim($url, '/') . '/';
    }

    /** @return string Absolute URL of the Stripe webhook endpoint */
    public function callbackUrl()
    {
        return $this->systemUrl() . 'modules/gateways/callback/' . self::MODULE_NAME . '.php';
    }

    /** @return string Absolute URL of the Checkout return handler */
    public function returnUrl()
    {
        return $this->systemUrl() . 'modules/gateways/' . self::MODULE_NAME . '/return.php';
    }

    /** @return string Absolute URL of the payment redirect handler */
    public function payUrl()
    {
        return $this->systemUrl() . 'modules/gateways/' . self::MODULE_NAME . '/pay.php';
    }

    /**
     * @param int $invoiceId
     * @return string Client-area invoice URL
     */
    public function invoiceUrl($invoiceId)
    {
        return $this->systemUrl() . 'viewinvoice.php?id=' . (int) $invoiceId;
    }

    /** @return string Gateway display name as configured in WHMCS */
    public function displayName()
    {
        $name = trim((string) ($this->params['name'] ?? ''));

        return $name !== '' ? $name : 'NovaStripe Checkout';
    }

    /** @return string WHMCS gateway module identifier for transaction records */
    public function gatewayModuleName()
    {
        $moduleName = trim((string) ($this->params['paymentmethod'] ?? ''));

        return $moduleName !== '' ? $moduleName : self::MODULE_NAME;
    }

    /** @return array Raw parameter array (for WHMCS helpers that expect it) */
    public function raw()
    {
        return $this->params;
    }

    /**
     * Assert the module is configured well enough to take a payment.
     *
     * @throws GatewayException
     */
    public function assertUsable()
    {
        if ($this->secretKey() === '') {
            throw new GatewayException(
                sprintf('Stripe secret key for %s mode is not configured.', $this->mode()),
                'error_not_configured'
            );
        }
        if (!$this->secretKeyMatchesMode()) {
            throw new GatewayException(
                sprintf('The configured secret key does not belong to %s mode.', $this->mode()),
                'error_not_configured'
            );
        }
        if ($this->webhookSecret() === '') {
            throw new GatewayException(
                sprintf('Webhook signing secret for %s mode is not configured.', $this->mode()),
                'error_not_configured'
            );
        }
        if (!Currency::isSupported($this->stripeCurrency())) {
            throw new GatewayException(
                sprintf('Currency "%s" is not supported by this module.', $this->stripeCurrency()),
                'error_not_configured'
            );
        }
        if (!PaymentStore::isReady()) {
            throw new GatewayException('Payment audit storage is not ready.', 'error_storage');
        }
    }

    /**
     * HMAC proving a pay request came from an invoice page this module
     * rendered. Only the invoice id is signed: the charged amount and
     * currency are always re-read from WHMCS at payment time, so a replayed
     * form can never fix an obsolete price.
     *
     * @param int|string $invoiceId
     * @return string
     */
    public function signInvoiceId($invoiceId)
    {
        return hash_hmac(
            'sha256',
            'invoice:' . (int) $invoiceId,
            'nsc-link-v3:' . $this->mode() . ':' . $this->secretKey()
        );
    }

    /**
     * @param int|string $invoiceId
     * @param string     $signature
     * @return bool
     */
    public function verifyInvoiceId($invoiceId, $signature)
    {
        if (!is_string($signature) || $signature === '') {
            return false;
        }

        return hash_equals($this->signInvoiceId($invoiceId), $signature);
    }
}
