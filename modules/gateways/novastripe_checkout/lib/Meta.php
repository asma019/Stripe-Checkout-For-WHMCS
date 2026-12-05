<?php
/**
 * NovaStripe Checkout for WHMCS
 *
 * Small key/value store for the module's own operational state: the cached
 * update check, the last reconciliation run, and the version recorded after
 * an update.
 *
 * Every method is non-throwing. None of this data is worth failing a payment
 * over, so a storage problem degrades to "unknown" instead of an exception.
 *
 * Maintained by mehedims.com | https://mehedims.com
 * Source: https://github.com/asma019/Stripe-Checkout-For-WHMCS
 * Contact: hello@mehedims.com
 * @license MIT
 */

namespace NovaStripeCheckout;

use WHMCS\Database\Capsule;

class Meta
{
    const TABLE = 'mod_novastripe_checkout_meta';

    /** Keys in use. */
    const UPDATE_CACHE = 'update_cache';
    const LAST_RECONCILE = 'last_reconcile';
    const LAST_LOG_PRUNE = 'last_log_prune';
    const INSTALLED_VERSION = 'installed_version';

    /** @var array<string,string|null> Values already read this request */
    private static $memo = [];

    /**
     * @param string $name
     * @param string $default
     * @return string
     */
    public static function get($name, $default = '')
    {
        if (array_key_exists($name, self::$memo)) {
            $value = self::$memo[$name];

            return $value === null ? $default : $value;
        }

        try {
            $value = Capsule::table(self::TABLE)->where('name', (string) $name)->value('value');
        } catch (\Throwable $e) {
            return $default;
        }

        self::$memo[$name] = $value === null ? null : (string) $value;

        return $value === null ? $default : (string) $value;
    }

    /**
     * @param string $name
     * @param string $value
     * @return bool Whether the value was stored
     */
    public static function set($name, $value)
    {
        $row = ['value' => (string) $value, 'updated_at' => gmdate('Y-m-d H:i:s')];

        try {
            $updated = Capsule::table(self::TABLE)->where('name', (string) $name)->update($row);
            if ($updated < 1) {
                Capsule::table(self::TABLE)->insert($row + ['name' => (string) $name]);
            }
        } catch (\Throwable $e) {
            return false;
        }

        self::$memo[$name] = (string) $value;

        return true;
    }

    /**
     * @param string $name
     * @param mixed  $default
     * @return mixed
     */
    public static function getJson($name, $default = null)
    {
        $raw = self::get($name, '');
        if ($raw === '') {
            return $default;
        }

        $decoded = json_decode($raw, true);

        return json_last_error() === JSON_ERROR_NONE ? $decoded : $default;
    }

    /**
     * @param string $name
     * @param mixed  $value
     * @return bool
     */
    public static function setJson($name, $value)
    {
        $encoded = json_encode($value);

        return $encoded === false ? false : self::set($name, $encoded);
    }

    /**
     * @param string $name
     * @return int Unix timestamp, or 0 when never recorded
     */
    public static function timestamp($name)
    {
        $value = self::get($name, '');

        return $value === '' ? 0 : (int) $value;
    }

    /**
     * @param string $name
     */
    public static function touch($name)
    {
        self::set($name, (string) time());
    }

    /** Drop the request-level cache; used after a schema repair. */
    public static function flush()
    {
        self::$memo = [];
    }
}
