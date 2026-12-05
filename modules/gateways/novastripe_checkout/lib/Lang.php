<?php
/**
 * NovaStripe Checkout for WHMCS
 *
 * Customer-facing strings. The module ships in English only; messages are
 * deliberately generic so an error never reveals gateway internals to a
 * customer. Operators get the detail in the WHMCS logs instead.
 *
 * Maintained by mehedims.com | https://mehedims.com
 * Source: https://github.com/asma019/Stripe-Checkout-For-WHMCS
 * Contact: hello@mehedims.com
 * @license MIT
 */

namespace NovaStripeCheckout;

class Lang
{
    const STRINGS = [
        'pay_now' => 'Pay Now',
        'back_to_invoice' => 'Back to invoice',
        'sandbox_notice' => 'Sandbox mode is active. Payments are processed with Stripe test keys and no money changes hands.',

        'error_gateway' => 'We could not start the payment. Please try again or contact support.',
        'error_not_configured' => 'Card payments are not available right now. Please contact support.',
        'error_storage' => 'The payment system is still being set up. Please contact support.',
        'error_exchange' => 'We could not get an exchange rate for this payment. Please try again shortly or contact support.',
        'error_conversion_disabled' => 'This invoice currency cannot be paid with this method. Please contact support.',
        'error_unsupported_currency' => 'Payments in {currency} are not supported. Please contact support.',
        'error_amount_too_small' => 'This amount is below the {currency} minimum of {minimum}. Please contact support.',
        'error_amount_too_large' => 'This amount is above the {currency} maximum of {maximum}. Please contact support to split the invoice.',
        'error_invoice_not_found' => 'We could not find that invoice. Please go back and try again.',
        'error_invoice_paid' => 'This invoice has nothing left to pay.',
        'error_invoice_not_payable' => 'This invoice cannot be paid online right now. Please contact support.',
        'error_bad_request' => 'That payment link is no longer valid. Please reopen the invoice and try again.',

        'payment_received' => 'Payment received. Your invoice has been marked as paid.',
        'payment_processing' => 'Your payment is being confirmed. The invoice updates automatically once it clears.',
        'payment_cancelled' => 'The payment was not completed. You can try again from the invoice.',
    ];

    /** @return string The module's only supported locale */
    public static function locale()
    {
        return 'en';
    }

    /**
     * @param string $key     String identifier
     * @param array  $context Placeholder values, e.g. ['currency' => 'USD']
     * @return string
     */
    public static function trans($key, array $context = [])
    {
        $text = self::STRINGS[$key] ?? self::STRINGS['error_gateway'];

        foreach ($context as $name => $value) {
            $text = str_replace('{' . $name . '}', (string) $value, $text);
        }

        return $text;
    }
}
