<?php
/**
 * NovaStripe Checkout Admin - Hooks
 *
 * Automation that runs without an administrator present:
 *   - every WHMCS cron run re-checks payments that left Checkout without a
 *     confirmed outcome, so a missed webhook still marks the invoice paid,
 *     and trims the activity log to its retention limit
 *   - the admin home page carries a status widget, and a banner if the
 *     database is out of sync
 *
 * @see https://developers.whmcs.com/hooks/
 *
 * Maintained by mehedims.com | https://mehedims.com
 * Source: https://github.com/asma019/Stripe-Checkout-For-WHMCS
 * Contact: hello@mehedims.com
 * @license MIT
 */

use NovaStripeCheckout\Config;
use NovaStripeCheckout\Autoloader;
use NovaStripeCheckout\ModuleLog;
use NovaStripeCheckout\PaymentStore;
use NovaStripeCheckout\Reconciler;
use NovaStripeCheckout\Updater;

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

    foreach (['gatewayfunctions.php', 'invoicefunctions.php'] as $include) {
        $path = dirname(__DIR__, 3) . '/includes/' . $include;
        if (is_file($path)) {
            require_once $path;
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
        if (!$config->isActivated()) {
            return;
        }

        if ($config->autoReconcile()) {
            (new Reconciler($config))->run(100);
        }

        // Keep the log inside its retention limit even on a quiet install
        // where few writes happen and amortised pruning rarely triggers.
        ModuleLog::prune($config);

        // Refresh the cached release check off the critical path, so an admin
        // page never waits on GitHub.
        if ($config->updateCheckEnabled()) {
            Updater::status($config, false);
        }
    } catch (\Throwable $e) {
        if (function_exists('logActivity')) {
            logActivity('NovaStripe Checkout cron task failed: ' . $e->getMessage());
        }
    }
});

add_hook('AdminAreaFooterOutput', 1, static function ($vars) {
    try {
        // Shown on the admin home page only, so it is visible without being
        // repeated on every screen an administrator opens.
        if (($vars['filename'] ?? '') !== 'index') {
            return '';
        }
        if (!novastripe_checkout_hooks_bootstrap()) {
            return '';
        }

        $config = Config::load();
        if (!$config->isActivated()) {
            return '';
        }

        // Only the blocking condition goes here. Version and status live in
        // the dashboard widget, which should not be duplicated by a banner.
        if (!PaymentStore::isReady()) {
            return '<div class="alert alert-danger" style="margin:15px">'
                . '<strong>NovaStripe Checkout:</strong> the payment database is not in sync, so payments are disabled. '
                . '<a href="addonmodules.php?module=novastripe_checkout_admin">Create / Repair Database</a>.'
                . '</div>';
        }

        return '';
    } catch (\Throwable $e) {
        // A footer hook must never break the admin area.
        return '';
    }
});

add_hook('AdminHomeWidgets', 1, static function () {
    try {
        // Declaring the class needs WHMCS's widget base class, which only
        // exists in the admin area, so it is required here rather than at the
        // top of a file that loads on every request.
        require_once __DIR__ . '/widget.php';

        return class_exists('NovaStripeCheckoutWidget') ? new NovaStripeCheckoutWidget() : null;
    } catch (\Throwable $e) {
        // A broken widget must never take down the admin home page.
        return null;
    }
});
