<?php
/**
 * NovaStripe Checkout - Admin dashboard widget
 *
 * Puts the gateway's state on the WHMCS admin home page: the installed
 * version and whether an update is waiting, whether the database is in sync,
 * the Stripe mode, health check totals, payment counts and recent errors.
 *
 * The dashboard loads on every admin visit, so this is deliberately cheap:
 * the health check runs without contacting Stripe, the release check reads
 * the cache the cron refreshes, and the whole thing is cached by WHMCS for a
 * few minutes. Nothing here can throw: a widget must never take down the
 * admin home page.
 *
 * @see https://developers.whmcs.com/addon-modules/admin-dashboard-widgets/
 *
 * Maintained by mehedims.com | https://mehedims.com
 * Source: https://github.com/asma019/Stripe-Checkout-For-WHMCS
 * Contact: hello@mehedims.com
 * @license MIT
 */

use NovaStripeCheckout\Config;
use NovaStripeCheckout\HealthCheck;
use NovaStripeCheckout\ModuleLog;
use NovaStripeCheckout\PaymentStore;
use NovaStripeCheckout\Updater;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

// Only declare the widget where WHMCS provides the base class, and never twice.
if (!class_exists('\\WHMCS\\Module\\AbstractWidget') || class_exists('NovaStripeCheckoutWidget', false)) {
    return;
}

class NovaStripeCheckoutWidget extends \WHMCS\Module\AbstractWidget
{
    const ADDON_LINK = 'addonmodules.php?module=novastripe_checkout_admin';

    protected $title = 'NovaStripe Checkout';
    protected $description = 'Gateway status, payments and available updates';
    protected $weight = 60;
    protected $columns = 1;
    protected $cache = true;
    protected $cacheExpiry = 300;

    /**
     * @return array
     */
    public function getData()
    {
        try {
            if (!novastripe_checkout_hooks_bootstrap()) {
                return ['state' => 'missing'];
            }

            $config = Config::load();
            if (!$config->isActivated()) {
                return ['state' => 'inactive'];
            }

            $storage = PaymentStore::schemaStatus();
            if (!$storage['ready']) {
                return ['state' => 'out_of_sync', 'message' => $storage['message']];
            }

            // No Stripe calls: the dashboard must not wait on a third party.
            $health = (new HealthCheck($config))->run(false);
            // Cache only: the dashboard must never block on GitHub.
            $update = Updater::cachedNotice($config);
            $payments = PaymentStore::stateCounts();
            $levels = ModuleLog::levelCounts();

            return [
                'state' => 'ok',
                'version' => Config::VERSION,
                'latest' => $update['latest'],
                'update' => $update['available'],
                'sandbox' => $config->isSandbox(),
                'pass' => (int) $health['summary'][HealthCheck::OK],
                'warn' => (int) $health['summary'][HealthCheck::WARN],
                'fail' => (int) $health['summary'][HealthCheck::FAIL],
                'paid' => (int) ($payments[PaymentStore::STATE_PAID] ?? 0),
                'pending' => (int) ($payments[PaymentStore::STATE_PENDING] ?? 0)
                    + (int) ($payments[PaymentStore::STATE_CREDITING] ?? 0),
                'failed' => (int) ($payments[PaymentStore::STATE_FAILED] ?? 0),
                'stalled' => PaymentStore::stalledCount(24),
                'refunds' => PaymentStore::pendingRefundCount(),
                'errors' => (int) ($levels[ModuleLog::ERROR] ?? 0),
            ];
        } catch (\Throwable $e) {
            return ['state' => 'error'];
        }
    }

    /**
     * @param array $data
     * @return string
     */
    public function generateOutput($data)
    {
        try {
            switch ($data['state'] ?? 'error') {
                case 'missing':
                    return $this->wrap($this->alert('danger', 'The NovaStripe gateway files are missing from modules/gateways/.'));

                case 'inactive':
                    return $this->wrap($this->alert(
                        'info',
                        'The gateway is not activated. '
                        . $this->link('configgateways.php', 'Activate it under Payment Gateways') . '.'
                    ));

                case 'out_of_sync':
                    return $this->wrap($this->alert(
                        'danger',
                        '<strong>Payments are disabled:</strong> '
                        . $this->escape((string) ($data['message'] ?? 'the database is not in sync.')) . ' '
                        . $this->link(self::ADDON_LINK, 'Create / Repair Database') . '.'
                    ));

                case 'ok':
                    return $this->wrap($this->renderStatus($data));

                default:
                    return $this->wrap($this->alert('info', 'Status unavailable. ' . $this->link(self::ADDON_LINK, 'Open the health check') . '.'));
            }
        } catch (\Throwable $e) {
            return $this->wrap('<p>Status unavailable.</p>');
        }
    }

    /**
     * @param array $data
     * @return string
     */
    private function renderStatus(array $data)
    {
        $html = '';

        if (!empty($data['update'])) {
            $html .= $this->alert(
                'info',
                '<strong>Version ' . $this->escape($data['latest']) . ' is available.</strong> '
                . 'You are running ' . $this->escape($data['version']) . '. '
                . $this->link(self::ADDON_LINK . '&nsctab=updates', 'See what changed and install it') . '.'
            );
        }

        if (!empty($data['sandbox'])) {
            $html .= $this->alert('warning', '<strong>Sandbox mode is on.</strong> Real customers cannot pay.');
        }

        if ((int) $data['fail'] > 0) {
            $html .= $this->alert(
                'danger',
                '<strong>' . (int) $data['fail'] . ' health check failure(s).</strong> '
                . $this->link(self::ADDON_LINK, 'Review them') . '.'
            );
        }

        if ((int) $data['stalled'] > 0) {
            $html .= $this->alert(
                'warning',
                (int) $data['stalled'] . ' payment(s) have been unresolved for over 24 hours. '
                . $this->link(self::ADDON_LINK, 'Reconcile now') . '.'
            );
        }

        $rows = [
            'Version' => $this->escape($data['version'])
                . (empty($data['update']) && $data['latest'] !== '' ? ' <span style="color:#3c763d">latest</span>' : ''),
            'Mode' => !empty($data['sandbox'])
                ? '<span style="color:#8a6d3b">sandbox</span>'
                : '<span style="color:#3c763d">live</span>',
            'Health' => (int) $data['pass'] . ' passing'
                . ((int) $data['warn'] > 0 ? ', <span style="color:#8a6d3b">' . (int) $data['warn'] . ' warning(s)</span>' : '')
                . ((int) $data['fail'] > 0 ? ', <span style="color:#a94442">' . (int) $data['fail'] . ' failing</span>' : ''),
            'Payments' => (int) $data['paid'] . ' paid'
                . ((int) $data['pending'] > 0 ? ', ' . (int) $data['pending'] . ' in progress' : '')
                . ((int) $data['failed'] > 0 ? ', <span style="color:#a94442">' . (int) $data['failed'] . ' failed</span>' : ''),
        ];

        if ((int) $data['refunds'] > 0) {
            $rows['Refunds'] = (int) $data['refunds'] . ' awaiting settlement at Stripe';
        }
        if ((int) $data['errors'] > 0) {
            $rows['Log'] = '<span style="color:#a94442">' . (int) $data['errors'] . ' error(s)</span> in the retained log';
        }

        $html .= '<table class="table table-condensed" style="margin-bottom:8px">';
        foreach ($rows as $label => $value) {
            $html .= '<tr><td style="width:90px;color:#777;border-top:0;padding:3px 0">' . $label . '</td>'
                . '<td style="border-top:0;padding:3px 0">' . $value . '</td></tr>';
        }
        $html .= '</table>';

        $html .= '<p style="margin:0">'
            . $this->link(self::ADDON_LINK, 'Health check') . ' &middot; '
            . $this->link(self::ADDON_LINK . '&nsctab=payments', 'Payments') . ' &middot; '
            . $this->link(self::ADDON_LINK . '&nsctab=logs', 'Logs') . ' &middot; '
            . $this->link(self::ADDON_LINK . '&nsctab=updates', 'Updates') . ' &middot; '
            . $this->link('configgateways.php', 'Settings')
            . '</p>';

        return $html;
    }

    /**
     * @param string $body
     * @return string
     */
    private function wrap($body)
    {
        return '<div class="widget-content-padded">' . $body . '</div>';
    }

    /**
     * @param string $level
     * @param string $message Already-escaped markup
     * @return string
     */
    private function alert($level, $message)
    {
        return '<div class="alert alert-' . $level . '" style="margin-bottom:10px;padding:8px 12px">' . $message . '</div>';
    }

    /**
     * @param string $url
     * @param string $label
     * @return string
     */
    private function link($url, $label)
    {
        return '<a href="' . $this->escape($url) . '">' . $this->escape($label) . '</a>';
    }

    /**
     * @param string $value
     * @return string
     */
    private function escape($value)
    {
        return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
    }
}
