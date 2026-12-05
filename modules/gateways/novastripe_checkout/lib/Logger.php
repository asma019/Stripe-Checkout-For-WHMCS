<?php
/**
 * NovaStripe Checkout for WHMCS
 *
 * Thin wrapper over the WHMCS logging helpers so calls are safe in any
 * context and credentials are always redacted.
 *
 * Module log entries appear under Configuration > System Logs > Module Log
 * once debug logging is enabled there.
 *
 * Maintained by mehedims.com | https://mehedims.com
 * Source: https://github.com/asma019/Stripe-Checkout-For-WHMCS
 * Contact: hello@mehedims.com
 * @license MIT
 */

namespace NovaStripeCheckout;

class Logger
{
    /**
     * @param Config $config
     * @param string $action   Short action name, e.g. "Checkout Session Create"
     * @param mixed  $request
     * @param mixed  $response
     */
    public static function module(Config $config, $action, $request, $response)
    {
        if (!function_exists('logModuleCall')) {
            return;
        }

        // Every configured credential is redacted, not just the active one,
        // so switching between sandbox and live cannot leak the idle key pair.
        $raw = $config->raw();
        $redact = array_values(array_unique(array_filter([
            $config->secretKey(),
            trim((string) ($raw['StripeSkLive'] ?? '')),
            trim((string) ($raw['StripeSkTest'] ?? '')),
            trim((string) ($raw['StripeWebhookKey'] ?? '')),
            trim((string) ($raw['StripeWebhookKeyTest'] ?? '')),
        ])));

        logModuleCall(
            Config::MODULE_NAME,
            $action,
            $request,
            $response,
            '',
            $redact
        );
    }

    /**
     * Gateway transaction log (Billing > Gateway Log).
     *
     * @param Config $config
     * @param mixed  $data
     * @param string $status e.g. "Successful", "Failure"
     */
    public static function transaction(Config $config, $data, $status)
    {
        if (!function_exists('logTransaction')) {
            return;
        }

        logTransaction($config->displayName(), $data, $status);
    }
}
