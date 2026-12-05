<?php
/**
 * NovaStripe Checkout Admin - Hooks
 *
 * Automation that runs without an administrator present:
 *   - every WHMCS cron run re-checks payments that left Checkout without a
 *     confirmed outcome, so a missed webhook still marks the invoice paid
 *   - the admin home page warns when the database is out of sync
 *
 * @see https://developers.whmcs.com/hooks/
 *
 * Maintained by mehedims.com | https://mehedims.com
 * Source: https://github.com/asma019/Stripe-Checkout-For-WHMCS
 * Contact: hello@mehedims.com
 * @license MIT
 */

use NovaStripeCheckout\Autoloader;
use NovaStripeCheckout\Config;
use NovaStripeCheckout\PaymentStore;
use NovaStripeCheckout\Reconciler;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

/**
 * @return bool
 */
function novastripe_checkout_hooks_bootstrap()
{
    $autoloader = dirname(__DIR__, 2) . '/gateways/novastripe_checkout/lib/Autoloader.php';
    if (!is_file($autoloader)) {
        return false;
    }

    require_once $autoloader;
    Autoloader::register();

    if (!function_exists('getGatewayVariables')) {
        $gatewayFunctions = dirname(__DIR__, 3) . '/includes/gatewayfunctions.php';
        if (is_file($gatewayFunctions)) {
            require_once $gatewayFunctions;
        }
    }
    if (!function_exists('addInvoicePayment')) {
        $invoiceFunctions = dirname(__DIR__, 3) . '/includes/invoicefunctions.php';
        if (is_file($invoiceFunctions)) {
            require_once $invoiceFunctions;
        }
    }

    return function_exists('getGatewayVariables') && function_exists('addInvoicePayment');
}

add_hook('AfterCronJob', 1, static function () {
    try {
        if (!novastripe_checkout_hooks_bootstrap() || !PaymentStore::isReady()) {
            return;
        }

        $config = Config::load();
        if (!$config->isActivated() || !$config->autoReconcile()) {
            return;
        }

        (new Reconciler($config))->run(100);
    } catch (\Throwable $e) {
        if (function_exists('logActivity')) {
            logActivity('NovaStripe Checkout reconciliation failed: ' . $e->getMessage());
        }
    }
});

add_hook('AdminAreaFooterOutput', 1, static function ($vars) {
    try {
        if (($vars['filename'] ?? '') !== 'index') {
            return '';
        }
        if (!novastripe_checkout_hooks_bootstrap()) {
            return '';
        }

        $config = Config::load();
        if (!$config->isActivated() || PaymentStore::isReady()) {
            return '';
        }

        return '<div class="alert alert-danger" style="margin:15px">'
            . '<strong>NovaStripe Checkout:</strong> the payment database is not in sync, so payments are disabled. '
            . '<a href="addonmodules.php?module=novastripe_checkout_admin">Create / Repair Database</a>.'
            . '</div>';
    } catch (\Throwable $e) {
        // A footer hook must never break the admin area.
        return '';
    }
});
