<?php
/**
 * NovaStripe Checkout for WHMCS
 *
 * Readers for Stripe API objects. The Stripe SDK returns StripeObject
 * instances, webhook payloads decode to nested objects, and reconciliation
 * works with plain arrays, so every field read goes through here instead of
 * assuming one shape.
 *
 * Maintained by mehedims.com | https://mehedims.com
 * Source: https://github.com/asma019/Stripe-Checkout-For-WHMCS
 * Contact: hello@mehedims.com
 * @license MIT
 */

namespace NovaStripeCheckout;

class StripeData
{
    /**
     * Read a scalar field. Expandable fields that arrived expanded collapse
     * back to their id, which is what this module stores.
     *
     * @param mixed  $object
     * @param string $key
     * @return string
     */
    public static function value($object, $key)
    {
        if (is_array($object)) {
            return array_key_exists($key, $object) ? self::scalar($object[$key]) : '';
        }
        if (!is_object($object)) {
            return '';
        }
        if (isset($object->{$key})) {
            return self::scalar($object->{$key});
        }
        if ($object instanceof \ArrayAccess && isset($object[$key])) {
            return self::scalar($object[$key]);
        }
        if (method_exists($object, 'toArray')) {
            $data = $object->toArray();

            return array_key_exists($key, $data) ? self::scalar($data[$key]) : '';
        }

        return '';
    }

    /**
     * @param mixed $value
     * @return string
     */
    private static function scalar($value)
    {
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }
        if (is_scalar($value)) {
            return (string) $value;
        }
        if (is_array($value)) {
            return isset($value['id']) ? (string) $value['id'] : '';
        }
        if (is_object($value)) {
            return self::value($value, 'id');
        }

        return '';
    }

    /**
     * @param mixed  $object
     * @param string $key
     * @return string
     */
    public static function metadata($object, $key)
    {
        $metadata = null;
        if (is_array($object)) {
            $metadata = $object['metadata'] ?? null;
        } elseif (is_object($object)) {
            if (isset($object->metadata)) {
                $metadata = $object->metadata;
            } elseif (method_exists($object, 'toArray')) {
                $metadata = $object->toArray()['metadata'] ?? null;
            }
        }
        if ($metadata === null) {
            return '';
        }

        if (is_array($metadata)) {
            return array_key_exists($key, $metadata) ? (string) $metadata[$key] : '';
        }
        if ($metadata instanceof \ArrayAccess && isset($metadata[$key])) {
            return (string) $metadata[$key];
        }
        if (is_object($metadata)) {
            if (isset($metadata->{$key})) {
                return (string) $metadata->{$key};
            }
            if (method_exists($metadata, 'toArray')) {
                $data = $metadata->toArray();

                return array_key_exists($key, $data) ? (string) $data[$key] : '';
            }
        }

        return '';
    }

    /**
     * @param mixed $object
     * @return bool Whether the object came from Stripe live mode
     */
    public static function isLiveMode($object)
    {
        return self::value($object, 'livemode') === '1';
    }

    /**
     * Compact representation for the WHMCS gateway and module logs.
     *
     * @param mixed  $object
     * @param string $label
     * @return array
     */
    public static function summary($object, $label = '')
    {
        $summary = [];
        if ($label !== '') {
            $summary['context'] = $label;
        }

        foreach (['id', 'object', 'status', 'payment_status', 'amount_total', 'amount', 'amount_received', 'currency', 'payment_intent', 'livemode', 'expires_at'] as $key) {
            $value = self::value($object, $key);
            if ($value !== '') {
                $summary[$key] = $value;
            }
        }

        $metadata = [];
        foreach ([StripeGateway::META_INVOICE_ID, StripeGateway::META_ORIGINAL_AMOUNT, StripeGateway::META_WHMCS_CURRENCY, StripeGateway::META_EXCHANGE_RATE] as $key) {
            $value = self::metadata($object, $key);
            if ($value !== '') {
                $metadata[$key] = $value;
            }
        }
        if ($metadata) {
            $summary['metadata'] = $metadata;
        }

        return $summary;
    }
}
