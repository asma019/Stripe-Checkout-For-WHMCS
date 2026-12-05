<?php
/**
 * NovaStripe Checkout for WHMCS
 *
 * Read-only diagnostics for the admin area. Every check answers one
 * question an operator needs before trusting the gateway with real money,
 * and none of them change payment state.
 *
 * Maintained by mehedims.com | https://mehedims.com
 * Source: https://github.com/asma019/Stripe-Checkout-For-WHMCS
 * Contact: hello@mehedims.com
 * @license MIT
 */

namespace NovaStripeCheckout;

class HealthCheck
{
    const OK = 'ok';
    const WARN = 'warn';
    const FAIL = 'fail';

    /** @var Config */
    private $config;

    /** @var array<int,array{group:string,label:string,status:string,detail:string}> */
    private $checks = [];

    public function __construct(Config $config)
    {
        $this->config = $config;
    }

    /**
     * @param bool $includeApiCalls Whether to contact Stripe and the rate source
     * @return array{checks:array,summary:array{ok:int,warn:int,fail:int},healthy:bool}
     */
    public function run($includeApiCalls = true)
    {
        $this->checks = [];

        $this->checkEnvironment();
        $this->checkStorage();
        $this->checkConfiguration();
        $this->checkUrls();

        if ($includeApiCalls) {
            $this->checkStripe();
            $this->checkRates();
        }

        $this->checkPaymentActivity();
        $this->checkLogging();

        if ($includeApiCalls) {
            $this->checkUpdates();
        }

        $summary = [self::OK => 0, self::WARN => 0, self::FAIL => 0];
        foreach ($this->checks as $check) {
            $summary[$check['status']]++;
        }

        return [
            'checks' => $this->checks,
            'summary' => $summary,
            'healthy' => $summary[self::FAIL] === 0,
        ];
    }

    private function checkEnvironment()
    {
        $group = 'Environment';

        $this->add(
            $group,
            'PHP version',
            version_compare(PHP_VERSION, '7.4.0', '>=') ? self::OK : self::FAIL,
            PHP_VERSION . (version_compare(PHP_VERSION, '7.4.0', '>=') ? ' meets the 7.4 minimum.' : ' is below the required 7.4.')
        );

        $this->add(
            $group,
            'cURL extension',
            function_exists('curl_init') ? self::OK : self::FAIL,
            function_exists('curl_init') ? 'Available.' : 'Missing. Exchange-rate lookups cannot run.'
        );

        $this->add(
            $group,
            'JSON extension',
            function_exists('json_decode') ? self::OK : self::FAIL,
            function_exists('json_decode') ? 'Available.' : 'Missing.'
        );

        try {
            Autoloader::ensureStripeSdk();
            $version = class_exists('\\Stripe\\Stripe') && defined('\\Stripe\\Stripe::VERSION')
                ? \Stripe\Stripe::VERSION
                : 'unknown version';
            $this->add($group, 'Stripe PHP SDK', self::OK, 'Loaded (' . $version . ').');
        } catch (\Throwable $e) {
            $this->add($group, 'Stripe PHP SDK', self::FAIL, $e->getMessage());
        }

        $this->add(
            $group,
            'Zip extension',
            class_exists('\\ZipArchive') ? self::OK : self::WARN,
            class_exists('\\ZipArchive') ? 'Available, so one-click updates can be installed.' : 'Missing. Updates must be installed by uploading files.'
        );

        $this->add($group, 'Module version', self::OK, 'NovaStripe Checkout ' . Config::VERSION . ' by mehedims.com.');
    }

    private function checkStorage()
    {
        $status = PaymentStore::schemaStatus();
        $this->add(
            'Database',
            'Payment audit storage',
            $status['ready'] ? self::OK : self::FAIL,
            $status['message'] . ($status['ready'] ? '' : ' Use Create / Repair Database below.')
        );
    }

    private function checkConfiguration()
    {
        $group = 'Configuration';

        $this->add(
            $group,
            'Gateway activated',
            $this->config->isActivated() ? self::OK : self::FAIL,
            $this->config->isActivated()
                ? 'Active as "' . $this->config->displayName() . '".'
                : 'Activate it under System Settings, Payment Gateways.'
        );

        $this->add(
            $group,
            'Operating mode',
            $this->config->isSandbox() ? self::WARN : self::OK,
            $this->config->isSandbox()
                ? 'Sandbox (Stripe test mode). Real customers cannot pay while this is on.'
                : 'Live mode. Real payments are accepted.'
        );

        if ($this->config->secretKey() === '') {
            $this->add($group, 'Secret key', self::FAIL, 'No secret key is configured for ' . $this->config->mode() . ' mode.');
        } elseif (!$this->config->secretKeyMatchesMode()) {
            $this->add($group, 'Secret key', self::FAIL, 'The configured key does not belong to ' . $this->config->mode() . ' mode.');
        } else {
            $this->add($group, 'Secret key', self::OK, 'Present and matches ' . $this->config->mode() . ' mode.');
        }

        $this->add(
            $group,
            'Webhook signing secret',
            $this->config->webhookSecret() !== '' ? self::OK : self::FAIL,
            $this->config->webhookSecret() !== ''
                ? 'Configured for ' . $this->config->mode() . ' mode.'
                : 'Missing. Invoices cannot be credited automatically without it.'
        );

        $currency = $this->config->stripeCurrency();
        $this->add(
            $group,
            'Presentment currency',
            Currency::isSupported($currency) ? self::OK : self::FAIL,
            Currency::isSupported($currency) ? $currency . ' is supported.' : 'Currency "' . $currency . '" is not supported.'
        );

        if ($this->config->fixedExchangeRate() > 0) {
            $this->add($group, 'Currency conversion', self::WARN, sprintf('Pinned to the fixed rate %.6f. Review it regularly.', $this->config->fixedExchangeRate()));
        } elseif ($this->config->allowCurrencyConversion()) {
            $this->add($group, 'Currency conversion', self::OK, sprintf(
                'Enabled via "%s", cached for %d minutes, moves over %.2f%% rejected.',
                $this->config->exchangeSource(),
                $this->config->rateCacheMinutes(),
                $this->config->rateMaxDeviationPercent()
            ));
        } else {
            $this->add($group, 'Currency conversion', self::OK, 'Disabled. Only invoices already in ' . $currency . ' can be paid.');
        }

        $this->add(
            $group,
            'Immediate crediting',
            $this->config->autoCreditOnReturn() ? self::OK : self::WARN,
            $this->config->autoCreditOnReturn()
                ? 'Invoices are marked paid the moment the customer returns, with the webhook as backup.'
                : 'Disabled. Invoices are marked paid only when the Stripe webhook arrives.'
        );

        // The cron hook ships with the admin addon, so reconciliation only
        // runs while that addon is active. Reporting the setting alone would
        // claim an automation that is not actually scheduled.
        $addonActive = self::adminAddonActive();
        if (!$this->config->autoReconcile()) {
            $this->add($group, 'Automatic reconciliation', self::WARN, 'Disabled. Missed payments need the manual Reconcile Payments Now action.');
        } elseif ($addonActive) {
            $this->add($group, 'Automatic reconciliation', self::OK, 'Unresolved payments are re-checked on every WHMCS cron run.');
        } else {
            $this->add(
                $group,
                'Automatic reconciliation',
                self::WARN,
                'Enabled in the gateway settings but not scheduled: activate the NovaStripe Checkout addon under Setup, Addon Modules so the cron hook loads.'
            );
        }
    }

    /**
     * @return bool Whether the admin addon that carries the cron hook is active
     */
    private static function adminAddonActive()
    {
        try {
            return \WHMCS\Database\Capsule::table('tbladdonmodules')
                ->where('module', 'novastripe_checkout_admin')
                ->exists();
        } catch (\Throwable $e) {
            return false;
        }
    }

    private function checkUrls()
    {
        $group = 'Endpoints';
        $callback = $this->config->callbackUrl();

        $this->add(
            $group,
            'Callback URL',
            strpos($callback, 'https://') === 0 ? self::OK : self::FAIL,
            strpos($callback, 'https://') === 0
                ? $callback
                : $callback . ' is not HTTPS. Stripe requires HTTPS for webhook endpoints.'
        );

        $this->add(
            $group,
            'Return URL',
            self::OK,
            $this->config->returnUrl()
        );

        $files = [
            'Gateway entry' => dirname(__DIR__, 2) . '/' . Config::MODULE_NAME . '.php',
            'Webhook endpoint' => dirname(__DIR__, 3) . '/gateways/callback/' . Config::MODULE_NAME . '.php',
            'Payment handler' => dirname(__DIR__) . '/pay.php',
            'Return handler' => dirname(__DIR__) . '/return.php',
        ];
        foreach ($files as $label => $path) {
            $this->add($group, $label, is_file($path) ? self::OK : self::FAIL, is_file($path) ? 'Installed.' : 'Missing: ' . $path);
        }
    }

    private function checkStripe()
    {
        $group = 'Stripe API';

        if ($this->config->secretKey() === '') {
            $this->add($group, 'Connectivity', self::FAIL, 'Skipped: no secret key configured.');

            return;
        }

        $gateway = new StripeGateway($this->config);
        $account = $gateway->probeAccount();
        $this->add($group, 'Connectivity', $account['ok'] ? self::OK : self::FAIL, $account['detail']);

        if ($account['ok'] && $account['livemode'] !== null) {
            $matches = $account['livemode'] === !$this->config->isSandbox();
            $this->add(
                $group,
                'Key mode agreement',
                $matches ? self::OK : self::FAIL,
                $matches
                    ? 'The key Stripe answered with matches ' . $this->config->mode() . ' mode.'
                    : 'Stripe answered in ' . ($account['livemode'] ? 'live' : 'test') . ' mode but the gateway is set to ' . $this->config->mode() . '.'
            );
        }

        if (!$account['ok']) {
            return;
        }

        $webhook = $gateway->probeWebhookEndpoint(WebhookController::REQUIRED_EVENTS);
        $this->add($group, 'Webhook endpoint', $webhook['ok'] ? self::OK : self::WARN, $webhook['detail']);
    }

    private function checkRates()
    {
        $probe = ExchangeRates::probe($this->config);
        $this->add('Exchange rates', 'Rate source', $probe['ok'] ? self::OK : self::WARN, $probe['detail']);

        foreach (PaymentStore::rateCacheAges() as $source => $age) {
            $this->add('Exchange rates', 'Cached table: ' . $source, self::OK, 'Refreshed ' . $this->humanAge($age) . ' ago.');
        }
    }

    private function checkPaymentActivity()
    {
        $group = 'Payments';

        if (!PaymentStore::isReady()) {
            $this->add($group, 'Activity', self::WARN, 'Skipped: storage is not ready.');

            return;
        }

        $counts = PaymentStore::stateCounts();
        $parts = [];
        foreach ($counts as $state => $total) {
            $parts[] = $total . ' ' . $state;
        }
        $this->add($group, 'Recorded payments', self::OK, $parts ? implode(', ', $parts) . '.' : 'No payments recorded yet.');

        $stalled = PaymentStore::stalledCount(24);
        $this->add(
            $group,
            'Unresolved over 24h',
            $stalled === 0 ? self::OK : self::WARN,
            $stalled === 0
                ? 'None. Every payment reached a final state.'
                : $stalled . ' payment(s) never confirmed. Run Reconcile Now and check the webhook endpoint.'
        );

        $pendingRefunds = PaymentStore::pendingRefundCount();
        $this->add(
            $group,
            'Refunds awaiting settlement',
            $pendingRefunds === 0 ? self::OK : self::WARN,
            $pendingRefunds === 0 ? 'None.' : $pendingRefunds . ' refund(s) are still pending at Stripe.'
        );
    }

    private function checkLogging()
    {
        $group = 'Logging';
        $retention = $this->config->logRetention();
        $total = ModuleLog::total();

        $this->add(
            $group,
            'Activity log',
            self::OK,
            sprintf(
                '%d of a maximum %d entries kept, recording %s and above. Older entries are deleted automatically.',
                $total,
                $retention,
                $this->config->logThreshold()
            )
        );

        $counts = ModuleLog::levelCounts();
        $errors = (int) ($counts[ModuleLog::ERROR] ?? 0);
        $warnings = (int) ($counts[ModuleLog::WARNING] ?? 0);
        $this->add(
            $group,
            'Recent problems',
            $errors > 0 ? self::WARN : self::OK,
            $errors > 0
                ? sprintf('%d error(s) and %d warning(s) in the retained log. Review the Logs tab.', $errors, $warnings)
                : sprintf('No errors in the retained log (%d warning(s)).', $warnings)
        );

        $lastReconcile = Meta::timestamp(Meta::LAST_RECONCILE);
        if (!$this->config->autoReconcile()) {
            $this->add($group, 'Last reconciliation', self::OK, 'Automatic reconciliation is off, so no scheduled run is expected.');
        } elseif ($lastReconcile === 0) {
            $this->add($group, 'Last reconciliation', self::WARN, 'Has never run. Confirm the WHMCS cron is working and the addon is active.');
        } else {
            $age = time() - $lastReconcile;
            $this->add(
                $group,
                'Last reconciliation',
                $age > 172800 ? self::WARN : self::OK,
                'Ran ' . $this->humanAge($age) . ' ago.'
            );
        }
    }

    private function checkUpdates()
    {
        $group = 'Updates';

        if (!$this->config->updateCheckEnabled()) {
            $this->add($group, 'Release check', self::WARN, 'Disabled. You will not be told when a new version is published.');

            return;
        }

        $status = Updater::status($this->config, false);

        if ($status['error'] !== '' && $status['latest'] === '') {
            $this->add($group, 'Release check', self::WARN, $status['error']);

            return;
        }

        $this->add(
            $group,
            'Installed version',
            $status['available'] ? self::WARN : self::OK,
            $status['available']
                ? sprintf('Running %s. Version %s is available.', $status['current'], $status['latest'])
                : sprintf('Running %s, which is the latest release.', $status['current'])
        );

        if ($status['error'] !== '') {
            $this->add($group, 'Release check', self::WARN, $status['error']);
        }

        $this->add(
            $group,
            'One-click update',
            self::OK,
            $this->config->allowOneClickUpdate()
                ? 'Enabled. An administrator can install updates from the Updates tab.'
                : 'Disabled, which is the default. To turn it on, tick "Allow One-Click Update" under System Settings, '
                    . 'Payment Gateways, Manage Existing Gateways, NovaStripe Checkout. Otherwise update by uploading files.'
        );
    }

    /**
     * @param int $seconds
     * @return string
     */
    private function humanAge($seconds)
    {
        if ($seconds < 120) {
            return $seconds . ' seconds';
        }
        if ($seconds < 7200) {
            return (int) round($seconds / 60) . ' minutes';
        }
        if ($seconds < 172800) {
            return (int) round($seconds / 3600) . ' hours';
        }

        return (int) round($seconds / 86400) . ' days';
    }

    /**
     * @param string $group
     * @param string $label
     * @param string $status
     * @param string $detail
     */
    private function add($group, $label, $status, $detail)
    {
        $this->checks[] = [
            'group' => $group,
            'label' => $label,
            'status' => $status,
            'detail' => $detail,
        ];
    }
}
