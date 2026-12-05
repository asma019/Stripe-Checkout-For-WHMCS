<?php
/**
 * NovaStripe Checkout for WHMCS
 *
 * Converts the WHMCS invoice currency into the currency charged on Stripe.
 *
 * Because the result sets the amount a customer is charged, the remote rate
 * table is treated as untrusted input: every table is validated, cached in
 * the module's own storage, and a fresh rate that moves further than the
 * configured tolerance is rejected in favour of the last good value. An
 * administrator can also pin a fixed rate and skip the remote source.
 *
 * @see https://github.com/DyAxy/NewExchangeRatesTable
 *
 * Maintained by mehedims.com | https://mehedims.com
 * Source: https://github.com/asma019/Stripe-Checkout-For-WHMCS
 * Contact: hello@mehedims.com
 * @license MIT
 */

namespace NovaStripeCheckout;

class ExchangeRates
{
    const BASE_URL = 'https://raw.githubusercontent.com/DyAxy/NewExchangeRatesTable/main/data/';

    /** Longest a stale cached table may be used when the source is down. */
    const STALE_GRACE_SECONDS = 86400;

    /** @var array<string,array> Tables already resolved during this request */
    private static $memo = [];

    /**
     * @param Config $config
     * @param string $from Invoice currency
     * @param string $to   Stripe presentment currency
     * @return array{rate:float,source:string,age:int}
     * @throws GatewayException
     */
    public static function resolve(Config $config, $from, $to)
    {
        $from = strtoupper(trim((string) $from));
        $to = strtoupper(trim((string) $to));

        if ($from === '' || $to === '') {
            throw new GatewayException('Missing currency code for exchange rate lookup.', 'error_exchange');
        }
        if ($from === $to) {
            return ['rate' => 1.0, 'source' => 'same_currency', 'age' => 0];
        }

        $fixed = $config->fixedExchangeRate();
        if ($fixed > 0) {
            return ['rate' => $fixed, 'source' => 'fixed', 'age' => 0];
        }

        if (!$config->allowCurrencyConversion()) {
            throw new GatewayException(
                sprintf('Currency conversion from %s to %s is disabled in the gateway settings.', $from, $to),
                'error_conversion_disabled'
            );
        }

        $source = $config->exchangeSource();
        $cached = PaymentStore::cachedRates($source);
        $cachedRate = $cached ? self::derive($cached['data'], $from, $to, $source, false) : 0.0;
        $cacheAge = $cached ? max(0, time() - $cached['fetched_at']) : PHP_INT_MAX;

        if ($cachedRate > 0 && $cacheAge <= $config->rateCacheMinutes() * 60) {
            return ['rate' => $cachedRate, 'source' => $source . ':cache', 'age' => $cacheAge];
        }

        try {
            $table = self::fetch($source);
        } catch (GatewayException $e) {
            if ($cachedRate > 0 && $cacheAge <= self::STALE_GRACE_SECONDS) {
                Logger::module(
                    $config,
                    'Exchange Rate Fallback',
                    ['source' => $source, 'cache_age_seconds' => $cacheAge],
                    'WARNING: using cached rate, refresh failed: ' . $e->getMessage()
                );

                Logger::event($config, ModuleLog::WARNING, 'rate.stale_cache', sprintf('Using a cached %s/%s rate: the source could not be refreshed.', $from, $to), [
                    'source' => $source,
                    'cache_age_minutes' => (int) round($cacheAge / 60),
                    'error' => $e->getMessage(),
                ]);

                return ['rate' => $cachedRate, 'source' => $source . ':stale-cache', 'age' => $cacheAge];
            }

            throw $e;
        }

        $freshRate = self::derive($table, $from, $to, $source, true);

        $tolerance = $config->rateMaxDeviationPercent();
        if ($cachedRate > 0 && $tolerance > 0) {
            $deviation = abs($freshRate - $cachedRate) / $cachedRate * 100;
            if ($deviation > $tolerance) {
                Logger::module(
                    $config,
                    'Exchange Rate Rejected',
                    ['source' => $source, 'pair' => $from . '/' . $to, 'cached' => $cachedRate, 'fetched' => $freshRate],
                    sprintf('WARNING: rate moved %.2f%% (limit %.2f%%); keeping the cached rate.', $deviation, $tolerance)
                );

                Logger::event($config, ModuleLog::WARNING, 'rate.rejected', sprintf('Rejected a %s/%s rate that moved %.2f%%, keeping the cached rate.', $from, $to, $deviation), [
                    'source' => $source,
                    'cached' => $cachedRate,
                    'fetched' => $freshRate,
                    'limit_percent' => $tolerance,
                ]);

                return ['rate' => $cachedRate, 'source' => $source . ':bounded', 'age' => $cacheAge];
            }
        }

        PaymentStore::storeRates($source, $table);

        return ['rate' => $freshRate, 'source' => $source, 'age' => 0];
    }

    /**
     * @param array  $table
     * @param string $from
     * @param string $to
     * @param string $source
     * @param bool   $throw Whether a missing or invalid pair is an error
     * @return float 0.0 when unusable and $throw is false
     * @throws GatewayException
     */
    private static function derive(array $table, $from, $to, $source, $throw)
    {
        $fromRate = $table[$from] ?? null;
        $toRate = $table[$to] ?? null;

        if (!is_numeric($fromRate) || !is_numeric($toRate) || (float) $fromRate <= 0 || (float) $toRate <= 0) {
            if (!$throw) {
                return 0.0;
            }

            throw new GatewayException(
                sprintf('The "%s" rate table has no usable rate for %s/%s.', $source, $from, $to),
                'error_exchange'
            );
        }

        $rate = (float) $toRate / (float) $fromRate;
        if (!is_finite($rate) || $rate <= 0) {
            if (!$throw) {
                return 0.0;
            }

            throw new GatewayException(
                sprintf('Computed an invalid %s/%s rate from the "%s" table.', $from, $to, $source),
                'error_exchange'
            );
        }

        return $rate;
    }

    /**
     * @param string $source
     * @return array<string,float>
     * @throws GatewayException
     */
    private static function fetch($source)
    {
        if (isset(self::$memo[$source])) {
            return self::$memo[$source];
        }
        if (!function_exists('curl_init')) {
            throw new GatewayException('The PHP cURL extension is required for exchange-rate lookups.', 'error_exchange');
        }

        $curl = curl_init();
        if ($curl === false) {
            throw new GatewayException('Unable to initialise the exchange-rate request.', 'error_exchange');
        }

        curl_setopt_array($curl, [
            CURLOPT_URL => self::BASE_URL . rawurlencode($source) . '.json',
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_ENCODING => '',
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT => 8,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_HTTPHEADER => ['Accept: application/json'],
            CURLOPT_USERAGENT => 'WHMCS-NovaStripeCheckout/' . Config::VERSION . ' (+https://mehedims.com)',
        ]);

        $body = curl_exec($curl);
        $error = curl_error($curl);
        $httpCode = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        // curl_close() is a no-op since PHP 8.0 and deprecated in 8.5; the
        // handle is released when $curl goes out of scope.
        unset($curl);

        if ($body === false || $body === '') {
            throw new GatewayException('Exchange rate request failed: ' . ($error ?: 'empty response'), 'error_exchange');
        }
        if ($httpCode < 200 || $httpCode >= 300) {
            throw new GatewayException('Exchange rate request returned HTTP ' . $httpCode, 'error_exchange');
        }

        $json = json_decode((string) $body, true);
        if (!is_array($json) || !isset($json['data']) || !is_array($json['data'])) {
            throw new GatewayException('The exchange rate response was malformed.', 'error_exchange');
        }

        return self::$memo[$source] = self::sanitise($json['data']);
    }

    /**
     * Keep only well-formed ISO code to positive rate pairs, so a partially
     * corrupted upstream table cannot reach the pricing maths.
     *
     * @param array $data
     * @return array<string,float>
     * @throws GatewayException
     */
    private static function sanitise(array $data)
    {
        $table = [];
        foreach ($data as $code => $rate) {
            if (is_string($code) && preg_match('/^[A-Za-z]{3}$/', $code) && is_numeric($rate) && (float) $rate > 0) {
                $table[strtoupper($code)] = (float) $rate;
            }
        }
        if (count($table) < 2) {
            throw new GatewayException('The exchange rate table contained no usable rates.', 'error_exchange');
        }

        return $table;
    }

    /**
     * Health-check probe: confirms the configured source is reachable and
     * usable without affecting any payment.
     *
     * @param Config $config
     * @return array{ok:bool,detail:string}
     */
    public static function probe(Config $config)
    {
        if ($config->fixedExchangeRate() > 0) {
            return ['ok' => true, 'detail' => sprintf('Fixed rate %.6f is in use; no remote source needed.', $config->fixedExchangeRate())];
        }
        if (!$config->allowCurrencyConversion()) {
            return ['ok' => true, 'detail' => 'Currency conversion is disabled; only same-currency invoices are charged.'];
        }

        try {
            $table = self::fetch($config->exchangeSource());
            PaymentStore::storeRates($config->exchangeSource(), $table);

            return ['ok' => true, 'detail' => sprintf('Source "%s" returned %d currencies.', $config->exchangeSource(), count($table))];
        } catch (\Throwable $e) {
            $cached = PaymentStore::cachedRates($config->exchangeSource());
            if ($cached) {
                return ['ok' => false, 'detail' => 'Refresh failed, a cached table is still available: ' . $e->getMessage()];
            }

            return ['ok' => false, 'detail' => $e->getMessage()];
        }
    }
}
