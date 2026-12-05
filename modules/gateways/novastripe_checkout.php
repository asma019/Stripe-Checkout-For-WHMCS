<?php
/**
 * NovaStripe Checkout - WHMCS Payment Gateway Module
 *
 * Accepts payments through the Stripe-hosted Checkout page and marks the
 * invoice paid automatically, converting the invoice amount into a
 * configurable Stripe presentment currency when needed.
 *
 * Module layout:
 *   modules/gateways/novastripe_checkout.php            this file (thin entry)
 *   modules/gateways/callback/novastripe_checkout.php   Stripe webhook endpoint
 *   modules/gateways/novastripe_checkout/pay.php        Pay button target
 *   modules/gateways/novastripe_checkout/return.php     Checkout return handler
 *   modules/gateways/novastripe_checkout/lib/           module classes
 *   modules/addons/novastripe_checkout_admin/           admin health check
 *
 * All functions are prefixed with the module filename per the WHMCS gateway
 * module conventions.
 *
 * @see https://developers.whmcs.com/payment-gateways/
 * @see https://docs.stripe.com/payments/checkout
 *
 * Maintained by mehedims.com | https://mehedims.com
 * Source: https://github.com/asma019/Stripe-Checkout-For-WHMCS
 * Contact: hello@mehedims.com
 * @license MIT
 */

use NovaStripeCheckout\Autoloader;
use NovaStripeCheckout\Config;
use NovaStripeCheckout\Currency;
use NovaStripeCheckout\GatewayException;
use NovaStripeCheckout\Lang;
use NovaStripeCheckout\PaymentStore;
use NovaStripeCheckout\StripeGateway;
use NovaStripeCheckout\View;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

/**
 * Load the module's class library from the support directory.
 *
 * Guarded so an incomplete upload degrades into a visible warning in the
 * admin area instead of a fatal error that takes down the whole payment
 * gateway configuration page.
 *
 * @return bool Whether the support directory is present and loaded
 */
function novastripe_checkout_bootstrap()
{
    static $ready = null;
    if ($ready !== null) {
        return $ready;
    }

    $autoloader = __DIR__ . '/novastripe_checkout/lib/Autoloader.php';
    if (!is_file($autoloader)) {
        return $ready = false;
    }

    require_once $autoloader;
    Autoloader::register();

    return $ready = true;
}

/** Shown wherever the module cannot run because files are missing. */
define(
    'NOVASTRIPE_CHECKOUT_INCOMPLETE',
    'NovaStripe Checkout installation is incomplete: the modules/gateways/novastripe_checkout/ support directory is missing. Upload all module files.'
);

/**
 * Define module related meta data.
 *
 * @see https://developers.whmcs.com/payment-gateways/meta-data-params/
 *
 * @return array
 */
function novastripe_checkout_MetaData()
{
    return [
        'DisplayName' => 'NovaStripe Checkout',
        'APIVersion' => '1.1',
        'DisableLocalCreditCardInput' => true,
        'TokenisedStorage' => false,
    ];
}

/**
 * Define gateway configuration options.
 *
 * @see https://developers.whmcs.com/payment-gateways/configuration/
 *
 * @return array
 */
function novastripe_checkout_config()
{
    if (!novastripe_checkout_bootstrap()) {
        return [
            'FriendlyName' => [
                'Type' => 'System',
                'Value' => 'NovaStripe Checkout',
            ],
            'incompleteInstall' => [
                'FriendlyName' => 'Incomplete Installation',
                'Type' => 'System',
                'Value' => NOVASTRIPE_CHECKOUT_INCOMPLETE,
            ],
        ];
    }

    $currencyOptions = [];
    $codes = array_keys(Currency::MINIMUM_AMOUNTS);
    sort($codes);
    foreach ($codes as $code) {
        $currencyOptions[$code] = $code;
    }

    $storage = PaymentStore::schemaStatus();
    $storageValue = $storage['ready']
        ? 'In sync. ' . $storage['message']
        : 'NOT IN SYNC. ' . $storage['message'] . ' Open Addons, NovaStripe Checkout, and use Create / Repair Database.';

    return [
        'FriendlyName' => [
            'Type' => 'System',
            'Value' => 'NovaStripe Checkout ' . Config::VERSION . ' by mehedims.com',
        ],
        'databaseStatus' => [
            'FriendlyName' => 'Database Status',
            'Type' => 'System',
            'Value' => $storageValue,
        ],
        'healthCheckLink' => [
            'FriendlyName' => 'Health Check',
            'Type' => 'System',
            'Value' => 'Addons, NovaStripe Checkout: connectivity, webhook, database and payment diagnostics.',
        ],

        'TestMode' => [
            'FriendlyName' => 'Sandbox Mode',
            'Type' => 'yesno',
            'Description' => 'Use Stripe test keys. Turn this off for production. Sandbox payments can never credit invoices with live keys, or the reverse.',
        ],

        'StripeSkLive' => [
            'FriendlyName' => 'Live Secret Key',
            'Type' => 'password',
            'Size' => '50',
            'Default' => '',
            'Description' => 'The sk_live_... key from the Stripe Dashboard. Used when Sandbox Mode is off.',
        ],
        'StripeWebhookKey' => [
            'FriendlyName' => 'Live Webhook Signing Secret',
            'Type' => 'password',
            'Size' => '50',
            'Default' => '',
            'Description' => 'The whsec_... secret of your live webhook endpoint.',
        ],
        'StripeSkTest' => [
            'FriendlyName' => 'Sandbox Secret Key',
            'Type' => 'password',
            'Size' => '50',
            'Default' => '',
            'Description' => 'The sk_test_... key from the Stripe Dashboard. Used when Sandbox Mode is on.',
        ],
        'StripeWebhookKeyTest' => [
            'FriendlyName' => 'Sandbox Webhook Signing Secret',
            'Type' => 'password',
            'Size' => '50',
            'Default' => '',
            'Description' => 'The whsec_... secret of your test-mode webhook endpoint. Both endpoints can use the same callback URL.',
        ],

        'StripeCurrency' => [
            'FriendlyName' => 'Presentment Currency',
            'Type' => 'dropdown',
            'Options' => $currencyOptions,
            'Default' => 'USD',
            'Description' => 'The currency charged through Stripe. It must be supported by your Stripe account.',
        ],
        'AllowCurrencyConversion' => [
            'FriendlyName' => 'Allow Currency Conversion',
            'Type' => 'yesno',
            'Description' => 'Required when an invoice currency differs from the presentment currency. Leave off to accept same-currency invoices only.',
        ],
        'ExchangeType' => [
            'FriendlyName' => 'Exchange-Rate Source',
            'Type' => 'dropdown',
            'Options' => Config::EXCHANGE_SOURCES,
            'Default' => 'neutrino',
            'Description' => 'Compare sources: https://github.com/DyAxy/NewExchangeRatesTable/tree/main/data',
        ],
        'RateCacheMinutes' => [
            'FriendlyName' => 'Rate Cache Lifetime',
            'Type' => 'dropdown',
            'Options' => ['15' => '15 minutes', '30' => '30 minutes', '60' => '1 hour', '240' => '4 hours', '720' => '12 hours', '1440' => '24 hours'],
            'Default' => '60',
            'Description' => 'How long a fetched rate table is reused before refreshing.',
        ],
        'RateMaxDeviation' => [
            'FriendlyName' => 'Reject Rate Moves Above',
            'Type' => 'text',
            'Size' => '6',
            'Default' => '10',
            'Description' => 'Percent. A refreshed rate that jumps more than this keeps the cached rate instead, which protects against bad upstream data. Set 0 to disable.',
        ],
        'FixedExchangeRate' => [
            'FriendlyName' => 'Fixed Exchange Rate',
            'Type' => 'text',
            'Size' => '16',
            'Default' => '',
            'Description' => 'Optional. Multiplier from invoice currency to presentment currency. When set, no remote rate source is used.',
        ],

        'AutoCreditOnReturn' => [
            'FriendlyName' => 'Mark Invoices Paid Immediately',
            'Type' => 'yesno',
            'Default' => 'on',
            'Description' => 'Confirm the payment with Stripe and mark the invoice paid as soon as the customer returns, instead of waiting for the webhook. Recommended.',
        ],
        'AutoReconcile' => [
            'FriendlyName' => 'Reconcile On Cron',
            'Type' => 'yesno',
            'Default' => 'on',
            'Description' => 'Re-check unconfirmed payments on every WHMCS cron run so a missed webhook still marks the invoice paid. Recommended.',
        ],

        'PaymentMethodMode' => [
            'FriendlyName' => 'Payment Method Control',
            'Type' => 'dropdown',
            'Options' => [
                'dashboard' => 'Use Stripe Dashboard settings (recommended)',
                'restricted' => 'Restrict to the list below',
            ],
            'Default' => 'dashboard',
        ],
        'AllowedPaymentMethods' => [
            'FriendlyName' => 'Allowed Payment Methods',
            'Type' => 'text',
            'Size' => '80',
            'Default' => 'card',
            'Description' => 'Used only in restricted mode. Comma separated, for example: card, paypal, ideal, sepa_debit.',
        ],
        'SessionExpiryMinutes' => [
            'FriendlyName' => 'Checkout Expiry',
            'Type' => 'dropdown',
            'Options' => ['30' => '30 minutes', '60' => '1 hour', '120' => '2 hours', '240' => '4 hours', '720' => '12 hours', '1440' => '24 hours'],
            'Default' => '60',
            'Description' => 'How long a Stripe Checkout page stays valid.',
        ],
        'CheckoutLocale' => [
            'FriendlyName' => 'Checkout Language',
            'Type' => 'dropdown',
            'Options' => Config::LOCALES,
            'Default' => 'auto',
        ],
        'BillingAddressCollection' => [
            'FriendlyName' => 'Billing Address',
            'Type' => 'dropdown',
            'Options' => ['auto' => 'Collect only when required', 'required' => 'Always collect'],
            'Default' => 'auto',
        ],
        'CollectPhoneNumber' => [
            'FriendlyName' => 'Collect Phone Number',
            'Type' => 'yesno',
        ],
        'AllowPromotionCodes' => [
            'FriendlyName' => 'Allow Stripe Promotion Codes',
            'Type' => 'yesno',
            'Description' => 'Lets customers enter a Stripe promotion code. The invoice is still credited its full balance, so only enable this if you intend to discount.',
        ],
        'PrefillEmail' => [
            'FriendlyName' => 'Pre-fill Customer Email',
            'Type' => 'yesno',
            'Default' => 'on',
        ],

        'StatementDescriptor' => [
            'FriendlyName' => 'Statement Descriptor',
            'Type' => 'text',
            'Size' => '22',
            'Default' => '',
            'Description' => 'Optional override of the account default, for example Invoice #{invoice}. 5 to 22 ASCII characters including a letter. Newer Stripe accounts reject this for card payments, so test with a test card before enabling it.',
        ],
        'RefundFixed' => [
            'FriendlyName' => 'Fixed Refund Fee',
            'Type' => 'text',
            'Size' => '10',
            'Default' => '0.00',
            'Description' => 'Withheld from refunds, in the invoice currency.',
        ],
        'RefundPercent' => [
            'FriendlyName' => 'Percentage Refund Fee',
            'Type' => 'text',
            'Size' => '10',
            'Default' => '0.00',
            'Description' => 'Withheld from refunds, in percent.',
        ],
    ];
}

/**
 * Render the payment button on the invoice.
 *
 * No Stripe or exchange-rate call happens here: the button posts to pay.php,
 * which re-reads the invoice balance, creates the Checkout Session and
 * redirects. Invoice pages stay fast and keep rendering even when Stripe or
 * the rate source is briefly unreachable.
 *
 * @see https://developers.whmcs.com/payment-gateways/third-party-gateway/
 *
 * @param array $params Payment gateway module parameters
 * @return string HTML for the invoice payment area
 */
function novastripe_checkout_link($params)
{
    if (!novastripe_checkout_bootstrap()) {
        return View::alert(NOVASTRIPE_CHECKOUT_INCOMPLETE, 'danger');
    }

    $config = new Config($params);

    try {
        $config->assertUsable();
    } catch (GatewayException $e) {
        return View::alert(Lang::trans($e->getLangKey(), $e->getContext()), 'warning');
    }

    $invoiceId = (int) $params['invoiceid'];
    $notice = $config->isSandbox() ? Lang::trans('sandbox_notice') : '';

    return View::payForm(
        $config->payUrl(),
        [
            'invoice_id' => (string) $invoiceId,
            'signature' => $config->signInvoiceId($invoiceId),
        ],
        !empty($params['langpaynow']) ? $params['langpaynow'] : Lang::trans('pay_now'),
        $notice
    );
}

/**
 * Process a refund initiated from the WHMCS admin area.
 *
 * A fixed fee and a percentage fee are withheld from the requested amount;
 * the remainder is refunded on Stripe in proportion to the captured charge.
 * Partial refunds are supported.
 *
 * @see https://developers.whmcs.com/payment-gateways/refunds/
 *
 * @param array $params Payment gateway module parameters
 * @return array Refund status, raw response data, transaction id and fees
 */
function novastripe_checkout_refund($params)
{
    if (!novastripe_checkout_bootstrap()) {
        return [
            'status' => 'error',
            'rawdata' => NOVASTRIPE_CHECKOUT_INCOMPLETE,
            'transid' => isset($params['transid']) ? $params['transid'] : '',
            'fees' => 0,
        ];
    }

    return (new StripeGateway(new Config($params)))->refund($params);
}
