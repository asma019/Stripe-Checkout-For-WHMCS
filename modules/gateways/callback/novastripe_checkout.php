<?php
/**
 * NovaStripe Checkout - Stripe Webhook Endpoint
 *
 * Configure this URL as a webhook endpoint in the Stripe Dashboard:
 *   https://<your-whmcs>/modules/gateways/callback/novastripe_checkout.php
 * subscribing to checkout.session.completed and
 * checkout.session.async_payment_succeeded.
 *
 * The same URL serves both the live and the test-mode endpoint: the module
 * verifies against whichever signing secret matches and then checks that the
 * event's mode matches the gateway's configured mode.
 *
 * The raw request body is passed straight to signature verification, as the
 * Stripe webhook documentation requires.
 *
 * @see https://docs.stripe.com/webhooks
 * @see https://developers.whmcs.com/payment-gateways/callbacks/
 *
 * Maintained by mehedims.com | https://mehedims.com
 * Source: https://github.com/asma019/Stripe-Checkout-For-WHMCS
 * Contact: hello@mehedims.com
 * @license MIT
 */

use NovaStripeCheckout\Autoloader;
use NovaStripeCheckout\Config;
use NovaStripeCheckout\WebhookController;

require_once __DIR__ . '/../../../init.php';
require_once __DIR__ . '/../../../includes/gatewayfunctions.php';
require_once __DIR__ . '/../../../includes/invoicefunctions.php';

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

$autoloader = __DIR__ . '/../novastripe_checkout/lib/Autoloader.php';
if (!is_file($autoloader)) {
    // Incomplete upload: answer 500 so Stripe keeps retrying the event until
    // the module files are restored.
    http_response_code(500);
    die('Gateway module installation is incomplete');
}
require_once $autoloader;
Autoloader::register();

$config = Config::load();
if (!$config->isActivated()) {
    http_response_code(503);
    die('Module Not Activated');
}

$signature = isset($_SERVER['HTTP_STRIPE_SIGNATURE']) ? (string) $_SERVER['HTTP_STRIPE_SIGNATURE'] : '';
if ($signature === '') {
    http_response_code(400);
    die('Missing Stripe-Signature header');
}

$payload = file_get_contents('php://input');
if ($payload === false || $payload === '') {
    http_response_code(400);
    die('Empty request body');
}

(new WebhookController($config))->handle((string) $payload, $signature);
