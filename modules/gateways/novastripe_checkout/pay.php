<?php
/**
 * NovaStripe Checkout - Payment Redirect Handler
 *
 * Target of the Pay button rendered by the gateway's _link function. It
 * authenticates the request, re-reads what the invoice owes right now,
 * creates the Checkout Session and sends the customer to Stripe.
 *
 * The signed field proves the request came from an invoice page this module
 * rendered. The amount and currency are always taken from WHMCS at this
 * moment, never from the submitted form.
 *
 * @see https://developers.whmcs.com/payment-gateways/third-party-gateway/
 *
 * Maintained by mehedims.com | https://mehedims.com
 * Source: https://github.com/asma019/Stripe-Checkout-For-WHMCS
 * Contact: hello@mehedims.com
 * @license MIT
 */

use NovaStripeCheckout\Autoloader;
use NovaStripeCheckout\Config;
use NovaStripeCheckout\GatewayException;
use NovaStripeCheckout\Invoice;
use NovaStripeCheckout\Lang;
use NovaStripeCheckout\Logger;
use NovaStripeCheckout\StripeGateway;
use NovaStripeCheckout\View;

require_once __DIR__ . '/../../../init.php';
require_once __DIR__ . '/../../../includes/gatewayfunctions.php';

require_once __DIR__ . '/lib/Autoloader.php';
Autoloader::register();

$config = Config::load();
if (!$config->isActivated()) {
    http_response_code(503);
    die('Module Not Activated');
}

/**
 * Render a standalone notice and stop.
 *
 * @param Config $config
 * @param string $messageKey
 * @param array  $context
 * @param int    $invoiceId
 */
$fail = static function (Config $config, $messageKey, array $context, $invoiceId) {
    http_response_code(400);
    echo View::standalonePage(
        $config->displayName(),
        Lang::trans($messageKey, $context),
        $invoiceId > 0 ? $config->invoiceUrl($invoiceId) : $config->systemUrl() . 'clientarea.php',
        Lang::trans('back_to_invoice')
    );
    exit;
};

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    $fail($config, 'error_bad_request', [], 0);
}

$invoiceId = (int) ($_POST['invoice_id'] ?? 0);
$signature = (string) ($_POST['signature'] ?? '');

if ($invoiceId <= 0 || !$config->verifyInvoiceId($invoiceId, $signature)) {
    $fail($config, 'error_bad_request', [], $invoiceId);
}

$invoice = Invoice::snapshot($invoiceId);
if (!$invoice['found']) {
    $fail($config, 'error_invoice_not_found', [], 0);
}
if (!Invoice::sessionMayPay($invoice['client_id'])) {
    $fail($config, 'error_bad_request', [], 0);
}
if (!$invoice['payable']) {
    $fail($config, $invoice['settled'] ? 'error_invoice_paid' : 'error_invoice_not_payable', [], $invoiceId);
}

try {
    $gateway = new StripeGateway($config);
    $result = $gateway->preparePayment(
        $invoiceId,
        $invoice['amount'],
        $invoice['currency'],
        $invoice['client_id'],
        $invoice['email']
    );
} catch (GatewayException $e) {
    Logger::module($config, 'Pay Redirect', ['invoice_id' => $invoiceId], 'ERROR: ' . $e->getMessage());
    $fail($config, $e->getLangKey(), $e->getContext(), $invoiceId);
} catch (\Throwable $e) {
    Logger::module($config, 'Pay Redirect', ['invoice_id' => $invoiceId], 'ERROR: ' . $e->getMessage());
    $fail($config, 'error_gateway', [], $invoiceId);
}

header('Location: ' . $result['url'], true, 303);
exit;
