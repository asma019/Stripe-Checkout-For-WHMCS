<?php
/**
 * NovaStripe Checkout for WHMCS
 *
 * Builds the diagnostics block an administrator attaches to a public bug
 * report, and the prefilled issue link that carries it.
 *
 * A GitHub issue is public, so this is written as an allowlist: it collects
 * named values one at a time and never copies free-form text out of the
 * module, the health check details, the logs or the database. Nothing here
 * can reach the report unless it is listed below.
 *
 * Deliberately never collected:
 *   - the site URL, hostname, callback or return URLs
 *   - Stripe secret keys, webhook signing secrets, account identifiers
 *   - client names, email addresses, invoice numbers, payment amounts
 *   - Stripe session, PaymentIntent or refund identifiers
 *   - server paths, IP addresses, administrator identities
 *
 * As a second line of defence, the finished text is scrubbed of anything
 * shaped like a URL, host, email address, IP address or key, so a value that
 * ever changed shape upstream still cannot leak.
 *
 * Maintained by mehedims.com | https://mehedims.com
 * Source: https://github.com/asma019/Stripe-Checkout-For-WHMCS
 * Contact: hello@mehedims.com
 * @license MIT
 */

namespace NovaStripeCheckout;

use WHMCS\Database\Capsule;

class Diagnostics
{
    const ISSUE_BASE = 'https://github.com/' . Updater::REPOSITORY . '/issues/new';

    /**
     * Named, non-identifying facts about this installation.
     *
     * @param Config $config
     * @return array<string,array<string,string>> Section => label => value
     */
    public static function report(Config $config)
    {
        return [
            'Module' => self::moduleSection($config),
            'Environment' => self::environmentSection(),
            'Configuration' => self::configurationSection($config),
            'Database' => self::databaseSection(),
            'Payments' => self::paymentsSection(),
            'Activity log' => self::logSection($config),
            'Health check' => self::healthSection($config),
        ];
    }

    /**
     * @param Config $config
     * @return array<string,string>
     */
    private static function moduleSection(Config $config)
    {
        $update = Updater::notice($config);

        return [
            'Installed version' => Config::VERSION,
            'Latest release' => $update['latest'] !== '' ? $update['latest'] : 'unknown',
            'Update available' => self::yesNo($update['available']),
            'Gateway activated' => self::yesNo($config->isActivated()),
            'Stripe mode' => $config->mode(),
        ];
    }

    /** @return array<string,string> */
    private static function environmentSection()
    {
        $extensions = [];
        foreach (['curl', 'json', 'zip', 'openssl', 'mbstring'] as $extension) {
            $extensions[] = $extension . (extension_loaded($extension) ? ' yes' : ' NO');
        }

        return [
            'WHMCS version' => self::whmcsVersion(),
            'PHP version' => self::safeVersion(PHP_VERSION),
            'PHP interface' => preg_replace('/[^a-z\-]/', '', strtolower(PHP_SAPI)),
            'Operating system' => defined('PHP_OS_FAMILY') ? PHP_OS_FAMILY : 'unknown',
            'Database server' => self::databaseVersion(),
            'Extensions' => implode(', ', $extensions),
            'Stripe SDK' => self::stripeSdkVersion(),
        ];
    }

    /**
     * Settings only, as booleans, enumerations and numbers. No key, secret,
     * descriptor text or URL is read.
     *
     * @param Config $config
     * @return array<string,string>
     */
    private static function configurationSection(Config $config)
    {
        $methods = $config->allowedPaymentMethods();

        return [
            'Presentment currency' => preg_replace('/[^A-Z]/', '', $config->stripeCurrency()),
            'Secret key present' => self::yesNo($config->secretKey() !== ''),
            'Secret key matches mode' => self::yesNo($config->secretKeyMatchesMode()),
            'Webhook secret present' => self::yesNo($config->webhookSecret() !== ''),
            'Currency conversion' => self::yesNo($config->allowCurrencyConversion()),
            'Rate source' => $config->exchangeSource(),
            'Rate cache minutes' => (string) $config->rateCacheMinutes(),
            'Rate deviation limit' => $config->rateMaxDeviationPercent() . '%',
            'Fixed rate configured' => self::yesNo($config->fixedExchangeRate() > 0),
            'Credit on return' => self::yesNo($config->autoCreditOnReturn()),
            'Reconcile on cron' => self::yesNo($config->autoReconcile()),
            'Payment methods' => $methods === null ? 'Stripe Dashboard' : 'restricted: ' . implode(' ', $methods),
            'Checkout expiry minutes' => (string) $config->sessionExpiryMinutes(),
            'Checkout locale' => $config->checkoutLocale(),
            'Billing address' => $config->billingAddressCollection(),
            'Collect phone' => self::yesNo($config->collectPhoneNumber()),
            'Promotion codes' => self::yesNo($config->allowPromotionCodes()),
            'Prefill email' => self::yesNo($config->prefillEmail()),
            'Statement descriptor set' => self::yesNo($config->statementDescriptor(1) !== ''),
            'Refund fixed fee set' => self::yesNo($config->refundFixedFee() > 0),
            'Refund percent fee' => $config->refundPercentFee() . '%',
            'Log level' => $config->logThreshold(),
            'Log retention' => (string) $config->logRetention(),
            'Update check' => self::yesNo($config->updateCheckEnabled()),
            'One-click update' => self::yesNo($config->allowOneClickUpdate()),
            'Pre-releases offered' => self::yesNo($config->includePrereleases()),
        ];
    }

    /** @return array<string,string> */
    private static function databaseSection()
    {
        $status = PaymentStore::schemaStatus();

        // The only names reported are this module's own table names.
        return [
            'Schema in sync' => self::yesNo($status['ready']),
            'Missing objects' => $status['missing'] ? implode(', ', $status['missing']) : 'none',
        ];
    }

    /** @return array<string,string> Counts only, never an invoice or payment id */
    private static function paymentsSection()
    {
        $counts = PaymentStore::stateCounts();
        $total = 0;
        $parts = [];
        foreach ($counts as $state => $count) {
            $total += (int) $count;
            $parts[] = preg_replace('/[^a-z_]/', '', (string) $state) . ' ' . (int) $count;
        }

        return [
            'Records total' => (string) $total,
            'By state' => $parts ? implode(', ', $parts) : 'none',
            'Unresolved over 24h' => (string) PaymentStore::stalledCount(24),
            'Refunds pending' => (string) PaymentStore::pendingRefundCount(),
        ];
    }

    /**
     * Event labels and counts. Log messages are never included, because they
     * carry invoice numbers and amounts.
     *
     * @param Config $config
     * @return array<string,string>
     */
    private static function logSection(Config $config)
    {
        $levels = ModuleLog::levelCounts();
        $parts = [];
        foreach ([ModuleLog::ERROR, ModuleLog::WARNING, ModuleLog::INFO, ModuleLog::DEBUG] as $level) {
            $parts[] = $level . ' ' . (int) ($levels[$level] ?? 0);
        }

        $events = [];
        foreach (ModuleLog::recent(['level' => ModuleLog::WARNING], 200) as $row) {
            $event = preg_replace('/[^a-z0-9._]/', '', (string) $row->event);
            if ($event !== '') {
                $events[$event] = ($events[$event] ?? 0) + 1;
            }
        }
        arsort($events);
        $recent = [];
        foreach (array_slice($events, 0, 12, true) as $event => $count) {
            $recent[] = $event . ' x' . $count;
        }

        $lastReconcile = Meta::timestamp(Meta::LAST_RECONCILE);

        return [
            'Entries stored' => (string) ModuleLog::total(),
            'By level' => implode(', ', $parts),
            'Recent problem events' => $recent ? implode(', ', $recent) : 'none',
            'Last reconciliation' => $lastReconcile > 0
                ? (int) round((time() - $lastReconcile) / 60) . ' minutes ago'
                : 'never',
        ];
    }

    /**
     * Check labels and their status. The detail text is deliberately dropped,
     * because it contains the callback and return URLs.
     *
     * @param Config $config
     * @return array<string,string>
     */
    private static function healthSection(Config $config)
    {
        try {
            // No API calls: a bug report should not depend on Stripe being
            // reachable, and the result is about this installation's own state.
            $result = (new HealthCheck($config))->run(false);
        } catch (\Throwable $e) {
            return ['Result' => 'could not run'];
        }

        $failing = [];
        $warning = [];
        foreach ($result['checks'] as $check) {
            if ($check['status'] === HealthCheck::FAIL) {
                $failing[] = $check['label'];
            } elseif ($check['status'] === HealthCheck::WARN) {
                $warning[] = $check['label'];
            }
        }

        return [
            'Passing' => (string) $result['summary'][HealthCheck::OK],
            'Failing' => $failing ? implode(', ', $failing) : 'none',
            'Warnings' => $warning ? implode(', ', $warning) : 'none',
        ];
    }

    /**
     * The report as plain text, ready to paste into an issue.
     *
     * @param Config $config
     * @return string
     */
    public static function text(Config $config)
    {
        $lines = [];
        foreach (self::report($config) as $section => $values) {
            $lines[] = '[' . $section . ']';
            foreach ($values as $label => $value) {
                $lines[] = '  ' . str_pad($label, 26) . ' ' . $value;
            }
            $lines[] = '';
        }
        $lines[] = 'Collected by NovaStripe Checkout ' . Config::VERSION . '. No site URL, key,';
        $lines[] = 'customer detail, invoice number or amount is included.';

        return self::scrub($config, implode("\n", $lines));
    }

    /**
     * Final defence in depth: strip anything shaped like a URL, host, email
     * address, IP address or credential, plus this site's own hostname.
     *
     * @param Config $config
     * @param string $text
     * @return string
     */
    private static function scrub(Config $config, $text)
    {
        $host = (string) parse_url($config->systemUrl(), PHP_URL_HOST);
        if ($host !== '') {
            $text = str_ireplace($host, '[site]', $text);
        }

        $patterns = [
            '#https?://\S+#i' => '[url]',
            '/\b(sk|pk|rk|whsec|acct|cs|pi|re|ch)_[A-Za-z0-9_]{6,}/' => '[redacted]',
            '/[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}/' => '[email]',
            '/\b\d{1,3}(?:\.\d{1,3}){3}\b/' => '[ip]',
            // Any surviving dotted hostname, e.g. one pasted into a setting.
            '/\b(?:[a-z0-9](?:[a-z0-9-]*[a-z0-9])?\.)+(?:com|net|org|io|co|dev|app|shop|site|online|xyz|info|biz|me|cloud|host)\b/i' => '[host]',
        ];

        foreach ($patterns as $pattern => $replacement) {
            $text = (string) preg_replace($pattern, $replacement, $text);
        }

        // Keep the project's own references readable in the footer.
        return str_replace(['[host]', '[email]'], ['[host]', '[email]'], $text);
    }

    /**
     * Link to a prefilled GitHub issue form.
     *
     * @param Config $config
     * @param string $template Issue form file name
     * @return string
     */
    public static function issueUrl(Config $config, $template = 'bug_report.yml')
    {
        $allowed = ['bug_report.yml', 'payment_not_credited.yml', 'feature_request.yml', 'question.yml'];
        $template = in_array($template, $allowed, true) ? $template : 'bug_report.yml';

        $fields = [
            'template' => $template,
            'module-version' => Config::VERSION,
            'whmcs-version' => self::whmcsVersion(),
            'php-version' => self::safeVersion(PHP_VERSION),
            'stripe-mode' => $config->isSandbox() ? 'Sandbox' : 'Live',
            'diagnostics' => self::text($config),
        ];

        if ($template === 'feature_request.yml' || $template === 'question.yml') {
            unset($fields['diagnostics'], $fields['php-version'], $fields['whmcs-version'], $fields['stripe-mode']);
        }

        return self::ISSUE_BASE . '?' . http_build_query($fields);
    }

    /** @return string Major.minor.patch only */
    private static function whmcsVersion()
    {
        $candidates = [];

        try {
            if (class_exists('\\WHMCS\\Application') && method_exists('\\WHMCS\\Application', 'getInstance')) {
                $candidates[] = (string) \WHMCS\Application::getInstance()->getVersion();
            }
        } catch (\Throwable $e) {
            // Fall through to the other sources.
        }
        if (isset($GLOBALS['CONFIG']['Version'])) {
            $candidates[] = (string) $GLOBALS['CONFIG']['Version'];
        }

        try {
            $candidates[] = (string) Capsule::table('tblconfiguration')->where('setting', 'Version')->value('value');
        } catch (\Throwable $e) {
            // Unavailable outside a WHMCS request.
        }

        foreach ($candidates as $candidate) {
            $version = self::safeVersion($candidate);
            if ($version !== 'unknown') {
                return $version;
            }
        }

        return 'unknown';
    }

    /**
     * @param string $version
     * @return string
     */
    private static function safeVersion($version)
    {
        return preg_match('/\d+(?:\.\d+){0,3}/', (string) $version, $matches) ? $matches[0] : 'unknown';
    }

    /** @return string */
    private static function databaseVersion()
    {
        try {
            $pdo = Capsule::connection()->getPdo();
            $driver = (string) $pdo->getAttribute(\PDO::ATTR_DRIVER_NAME);
            $version = self::safeVersion((string) $pdo->getAttribute(\PDO::ATTR_SERVER_VERSION));

            return preg_replace('/[^a-z]/', '', strtolower($driver)) . ' ' . $version;
        } catch (\Throwable $e) {
            return 'unknown';
        }
    }

    /** @return string */
    private static function stripeSdkVersion()
    {
        try {
            Autoloader::ensureStripeSdk();
        } catch (\Throwable $e) {
            return 'not installed';
        }

        return defined('\\Stripe\\Stripe::VERSION') ? self::safeVersion(\Stripe\Stripe::VERSION) : 'unknown version';
    }

    /**
     * @param bool $value
     * @return string
     */
    private static function yesNo($value)
    {
        return $value ? 'yes' : 'no';
    }
}
