<?php
/**
 * NovaStripe Checkout - Checkout Return Handler
 *
 * Stripe sends the customer here after Checkout. The session id in the URL
 * is used to read the Checkout Session back from the Stripe API, and a paid
 * session is credited immediately, so the invoice is marked paid while the
 * customer is still watching instead of whenever the webhook arrives.
 *
 * Nothing here trusts the browser: the payment is confirmed by the Stripe
 * API and matched against the module's own payment record, and crediting is
 * single-shot, so this and the webhook can both run without double-paying.
 *
 * @see https://docs.stripe.com/checkout/fulfillment
 *
 * Maintained by mehedims.com | https://mehedims.com
 * Source: https://github.com/asma019/Stripe-Checkout-For-WHMCS
 * Contact: hello@mehedims.com
 * @license MIT
 */

use NovaStripeCheckout\Autoloader;
use NovaStripeCheckout\Config;
use NovaStripeCheckout\Lang;
use NovaStripeCheckout\Logger;
use NovaStripeCheckout\PaymentProcessor;
use NovaStripeCheckout\StripeGateway;

require_once __DIR__ . '/../../../init.php';
require_once __DIR__ . '/../../../includes/gatewayfunctions.php';
require_once __DIR__ . '/../../../includes/invoicefunctions.php';

require_once __DIR__ . '/lib/Autoloader.php';
Autoloader::register();

$config = Config::load();
if (!$config->isActivated()) {
    http_response_code(503);
    die('Module Not Activated');
}

$invoiceId = (int) ($_GET['invoice'] ?? 0);
$sessionId = (string) ($_GET['session_id'] ?? '');
$destination = $invoiceId > 0
    ? $config->invoiceUrl($invoiceId)
    : $config->systemUrl() . 'clientarea.php?action=invoices';

// Only Stripe-shaped session ids are worth an API call.
if ($config->autoCreditOnReturn() && preg_match('/^cs_[A-Za-z0-9_]{10,255}$/', $sessionId)) {
    try {
        $gateway = new StripeGateway($config);
        $session = $gateway->retrieveSession($sessionId);
        $result = (new PaymentProcessor($config))->creditFromSession($session, '', 'return');

        if ($result['invoice_id'] > 0) {
            $destination = $config->invoiceUrl($result['invoice_id']);
        }
        if (!in_array($result['outcome'], [PaymentProcessor::CREDITED, PaymentProcessor::ALREADY_CREDITED, PaymentProcessor::AWAITING_PAYMENT], true)) {
            // The webhook is the backstop for anything unresolved here.
            Logger::module(
                $config,
                'Checkout Return',
                ['invoice_id' => $result['invoice_id'], 'session_id' => $sessionId],
                $result['outcome'] . ': ' . $result['message']
            );
        }
    } catch (\Throwable $e) {
        Logger::module($config, 'Checkout Return', ['invoice_id' => $invoiceId, 'session_id' => $sessionId], 'ERROR: ' . $e->getMessage());
    }
}

// The invoice page shows the authoritative paid/unpaid state either way.
header('Location: ' . $destination, true, 303);
echo '<!-- NovaStripe Checkout for WHMCS - https://mehedims.com -->';
echo '<p><a href="' . htmlspecialchars($destination, ENT_QUOTES, 'UTF-8') . '">'
    . htmlspecialchars(Lang::trans('back_to_invoice'), ENT_QUOTES, 'UTF-8')
    . '</a></p>';
exit;
