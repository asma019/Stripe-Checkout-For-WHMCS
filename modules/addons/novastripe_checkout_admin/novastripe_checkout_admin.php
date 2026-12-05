<?php
/**
 * NovaStripe Checkout Admin
 *
 * WHMCS admin addon for the NovaStripe Checkout gateway: health check,
 * database create/repair, payment audit, activity log, and updates.
 *
 * Access is controlled by WHMCS administrator roles under
 * Setup, Addon Modules, so only the roles you choose can see it. Every
 * action is a POST carrying the WHMCS admin CSRF token.
 *
 * @see https://developers.whmcs.com/addon-modules/
 *
 * Maintained by mehedims.com | https://mehedims.com
 * Source: https://github.com/asma019/Stripe-Checkout-For-WHMCS
 * Contact: hello@mehedims.com
 * @license MIT
 */

use NovaStripeCheckout\Autoloader;
use NovaStripeCheckout\Config;
use NovaStripeCheckout\Diagnostics;
use NovaStripeCheckout\HealthCheck;
use NovaStripeCheckout\ModuleLog;
use NovaStripeCheckout\PaymentStore;
use NovaStripeCheckout\Reconciler;
use NovaStripeCheckout\Updater;
use NovaStripeCheckout\WebhookController;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

/**
 * @return array
 */
function novastripe_checkout_admin_config()
{
    return [
        // Named distinctly from the gateway so the two are never confused in
        // the admin module lists.
        'name' => 'NovaStripe Checkout Admin',
        'description' => 'Health check, database setup, activity log, payment audit and updates for the NovaStripe Checkout gateway. Keep this active: it also runs the cron job that reconciles payments a webhook missed.',
        'version' => '3.0.7',
        'author' => '<a href="https://mehedims.com" target="_blank" rel="noopener">mehedims.com</a>',
        'language' => 'english',
        'fields' => [],
    ];
}

/**
 * @return array
 */
function novastripe_checkout_admin_activate()
{
    if (!novastripe_checkout_admin_bootstrap()) {
        return ['status' => 'error', 'description' => 'The NovaStripe gateway files are missing from modules/gateways/.'];
    }

    try {
        $applied = PaymentStore::ensureSchema();

        return [
            'status' => 'success',
            'description' => $applied
                ? 'Database created: ' . implode('; ', $applied) . '.'
                : 'Database was already in sync.',
        ];
    } catch (\Throwable $e) {
        return [
            'status' => 'error',
            'description' => 'Could not create the database automatically: ' . $e->getMessage()
                . ' Open the addon page and use Create / Repair Database.',
        ];
    }
}

/**
 * @return array
 */
function novastripe_checkout_admin_deactivate()
{
    // Payment audit records are financial history, so they are kept. Removing
    // them is a deliberate database operation, never a side effect.
    return ['status' => 'success', 'description' => 'NovaStripe payment records and logs were kept.'];
}

/**
 * @return bool
 */
function novastripe_checkout_admin_bootstrap()
{
    $autoloader = dirname(__DIR__, 2) . '/gateways/novastripe_checkout/lib/Autoloader.php';
    if (!is_file($autoloader)) {
        return false;
    }

    require_once $autoloader;
    Autoloader::register();

    foreach (['gatewayfunctions.php', 'invoicefunctions.php'] as $include) {
        $path = dirname(__DIR__, 3) . '/includes/' . $include;
        if (is_file($path)) {
            require_once $path;
        }
    }

    return true;
}

/**
 * @param array $vars
 */
function novastripe_checkout_admin_output($vars)
{
    if (!novastripe_checkout_admin_bootstrap()) {
        echo '<div class="errorbox">The NovaStripe gateway files are missing from modules/gateways/.</div>';

        return;
    }

    $moduleLink = (string) ($vars['modulelink'] ?? 'addonmodules.php?module=novastripe_checkout_admin');
    $config = Config::load();
    $notices = novastripe_checkout_admin_handlePost($config, $moduleLink);

    // Settings may have changed during an action, so read them again.
    Config::flush();
    $config = Config::load();

    $tabs = [
        'health' => 'Health Check',
        'payments' => 'Payments',
        'logs' => 'Logs',
        'updates' => 'Updates',
        'report' => 'Report Issue',
    ];
    // A query parameter can arrive as an array, and an array used as an array
    // key is a TypeError on PHP 8, so every one is narrowed to a string first.
    $requested = novastripe_checkout_admin_query('nsctab');
    $tab = isset($tabs[$requested]) ? $requested : 'health';

    echo '<!-- NovaStripe Checkout for WHMCS by mehedims.com -->';
    foreach ($notices as $notice) {
        echo $notice;
    }

    $update = Updater::notice($config);
    if ($update['available'] && $tab !== 'updates') {
        echo '<div class="infobox"><strong>Version ' . novastripe_checkout_admin_e($update['latest'])
            . ' is available.</strong> You are running ' . novastripe_checkout_admin_e($update['current'])
            . '. <a href="' . novastripe_checkout_admin_e($moduleLink . '&nsctab=updates') . '">See what changed</a>.</div>';
    }

    echo '<ul class="nav nav-tabs" style="margin-bottom:15px">';
    foreach ($tabs as $key => $label) {
        if ($key === 'updates' && $update['available']) {
            $label .= ' <span class="label label-info">1</span>';
        }
        $active = $tab === $key ? ' class="active"' : '';
        echo '<li' . $active . '><a href="' . novastripe_checkout_admin_e($moduleLink . '&nsctab=' . $key) . '">' . $label . '</a></li>';
    }
    echo '</ul>';

    switch ($tab) {
        case 'payments':
            novastripe_checkout_admin_renderPayments();
            break;
        case 'logs':
            novastripe_checkout_admin_renderLogs($config, $moduleLink);
            break;
        case 'updates':
            novastripe_checkout_admin_renderUpdates($config, $moduleLink);
            break;
        case 'report':
            novastripe_checkout_admin_renderReport($config);
            break;
        default:
            novastripe_checkout_admin_renderHealth($config, $moduleLink);
    }

    echo '<p style="margin-top:20px;color:#777">NovaStripe Checkout ' . Config::VERSION
        . ' &middot; <a href="https://mehedims.com" target="_blank" rel="noopener">mehedims.com</a>'
        . ' &middot; <a href="mailto:hello@mehedims.com">hello@mehedims.com</a>'
        . ' &middot; <a href="https://github.com/asma019/Stripe-Checkout-For-WHMCS" target="_blank" rel="noopener">Source</a></p>';
}

/**
 * Handle the admin actions. Every action requires the WHMCS admin CSRF token,
 * so a crafted link alone can never trigger one.
 *
 * @param Config $config
 * @param string $moduleLink
 * @return string[] HTML notices
 */
function novastripe_checkout_admin_handlePost(Config $config, $moduleLink)
{
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        return [];
    }

    $action = (string) ($_POST['nsc_action'] ?? '');
    if ($action === '') {
        return [];
    }

    try {
        if (!function_exists('check_token')) {
            throw new \RuntimeException('WHMCS CSRF protection is unavailable.');
        }
        check_token('WHMCS.admin.default');
    } catch (\Throwable $e) {
        return ['<div class="errorbox">Request rejected: ' . novastripe_checkout_admin_e($e->getMessage()) . '</div>'];
    }

    try {
        switch ($action) {
            case 'repair_database':
                $applied = PaymentStore::ensureSchema();

                return ['<div class="infobox">' . ($applied
                    ? 'Database updated: ' . novastripe_checkout_admin_e(implode('; ', $applied)) . '.'
                    : 'Database was already in sync.') . '</div>'];

            case 'reconcile':
                $report = (new Reconciler($config))->run(100);
                $notices = ['<div class="infobox">' . novastripe_checkout_admin_e(sprintf(
                    'Checked %d payment(s): %d credited, %d still pending, %d expired.',
                    $report['checked'],
                    $report['credited'],
                    $report['pending'],
                    $report['expired']
                )) . '</div>'];
                if ($report['errors']) {
                    $notices[] = '<div class="errorbox">' . novastripe_checkout_admin_e(implode(' | ', array_slice($report['errors'], 0, 10))) . '</div>';
                }

                return $notices;

            case 'clear_logs':
                $removed = ModuleLog::clear();

                return ['<div class="infobox">Removed ' . (int) $removed . ' log entr' . ($removed === 1 ? 'y' : 'ies') . '.</div>'];

            case 'prune_logs':
                $removed = ModuleLog::prune($config);

                return ['<div class="infobox">' . ($removed > 0
                    ? 'Trimmed ' . (int) $removed . ' entr' . ($removed === 1 ? 'y' : 'ies') . ' beyond the retention limit.'
                    : 'Nothing to trim: the log is within its retention limit.') . '</div>'];

            case 'check_updates':
                $status = Updater::status($config, true);
                if ($status['error'] !== '') {
                    return ['<div class="errorbox">Update check: ' . novastripe_checkout_admin_e($status['error']) . '</div>'];
                }

                return ['<div class="infobox">' . novastripe_checkout_admin_e($status['available']
                    ? 'Version ' . $status['latest'] . ' is available.'
                    : 'You are running the latest release (' . $status['current'] . ').') . '</div>'];

            case 'apply_update':
                $result = Updater::apply($config, novastripe_checkout_admin_query('nsc_version', $_POST));
                $notices = [];
                if ($result['steps']) {
                    $notices[] = '<div class="infobox"><ul style="margin:0 0 0 18px">'
                        . implode('', array_map(static function ($step) {
                            return '<li>' . novastripe_checkout_admin_e($step) . '</li>';
                        }, $result['steps']))
                        . '</ul></div>';
                }
                $notices[] = $result['ok']
                    ? '<div class="successbox">' . novastripe_checkout_admin_e($result['message'])
                        . ' Reload this page, then re-run the health check.</div>'
                    : '<div class="errorbox">Update failed: ' . novastripe_checkout_admin_e($result['message']) . '</div>';

                return $notices;
        }
    } catch (\Throwable $e) {
        return ['<div class="errorbox">Action failed: ' . novastripe_checkout_admin_e($e->getMessage()) . '</div>'];
    }

    return [];
}

/**
 * @param Config $config
 * @param string $moduleLink
 */
function novastripe_checkout_admin_renderHealth(Config $config, $moduleLink)
{
    $storage = PaymentStore::schemaStatus();

    if (!$storage['ready']) {
        echo '<div class="errorbox"><strong>Database not in sync.</strong> '
            . novastripe_checkout_admin_e($storage['message'])
            . ' Nothing can be charged until this is fixed.</div>';
    }

    echo novastripe_checkout_admin_form($moduleLink, 'health', [
        ['repair_database', $storage['ready'] ? 'Verify / Repair Database' : 'Create / Repair Database', 'btn-primary', ''],
        ['reconcile', 'Reconcile Payments Now', 'btn-default', ''],
    ], '<a class="btn btn-default" href="' . novastripe_checkout_admin_e($moduleLink . '&nsctab=health') . '">Re-run Health Check</a> '
        . '<a class="btn btn-default" href="configgateways.php">Gateway Settings</a>');

    $result = (new HealthCheck($config))->run(true);
    $summary = $result['summary'];

    $boxClass = $result['healthy'] ? ($summary[HealthCheck::WARN] > 0 ? 'infobox' : 'successbox') : 'errorbox';
    echo '<div class="' . $boxClass . '"><strong>'
        . ($result['healthy'] ? 'Ready to take payments.' : 'Not ready to take payments.')
        . '</strong> ' . (int) $summary[HealthCheck::OK] . ' passed, '
        . (int) $summary[HealthCheck::WARN] . ' warning(s), '
        . (int) $summary[HealthCheck::FAIL] . ' failure(s).</div>';

    $currentGroup = '';
    echo '<table class="table table-bordered" style="background:#fff">';
    foreach ($result['checks'] as $check) {
        if ($check['group'] !== $currentGroup) {
            $currentGroup = $check['group'];
            echo '<tr><th colspan="3" style="background:#f5f5f5">' . novastripe_checkout_admin_e($currentGroup) . '</th></tr>';
        }
        echo '<tr>';
        echo novastripe_checkout_admin_statusCell($check['status']);
        echo '<td style="width:230px">' . novastripe_checkout_admin_e($check['label']) . '</td>';
        echo '<td>' . novastripe_checkout_admin_e($check['detail']) . '</td>';
        echo '</tr>';
    }
    echo '</table>';

    echo '<h3>Stripe webhook setup</h3>';
    echo '<p>Create a webhook endpoint in the Stripe Dashboard pointing at:</p>';
    echo '<pre>' . novastripe_checkout_admin_e($config->callbackUrl()) . '</pre>';
    echo '<p>Subscribe to these events:</p><pre>'
        . novastripe_checkout_admin_e(implode("\n", WebhookController::REQUIRED_EVENTS))
        . "\n\n# optional, for logging and reconciliation\n"
        . novastripe_checkout_admin_e(implode("\n", WebhookController::OPTIONAL_EVENTS))
        . '</pre>';
}

function novastripe_checkout_admin_renderPayments()
{
    if (!PaymentStore::isReady()) {
        echo '<div class="errorbox">The database is not in sync yet. Use Create / Repair Database on the Health Check tab.</div>';

        return;
    }

    $rows = PaymentStore::recent(100);
    if (!$rows) {
        echo '<div class="infobox">No payments have been recorded yet.</div>';

        return;
    }

    echo '<p>The 100 most recent NovaStripe payment records. Card details and Stripe keys are never stored or shown.</p>';
    echo '<table class="datatable table table-bordered table-striped" style="background:#fff"><thead><tr>';
    foreach (['Invoice', 'Mode', 'State', 'Invoice Amount', 'Charged', 'Rate', 'PaymentIntent', 'Credited Via', 'Updated'] as $heading) {
        echo '<th>' . $heading . '</th>';
    }
    echo '</tr></thead><tbody>';

    foreach ($rows as $row) {
        $stateColour = [
            PaymentStore::STATE_PAID => '#3c763d',
            PaymentStore::STATE_FAILED => '#a94442',
            PaymentStore::STATE_EXPIRED => '#777',
        ][$row->state] ?? '#8a6d3b';

        echo '<tr>';
        echo '<td><a href="invoices.php?action=edit&id=' . (int) $row->invoice_id . '">#' . (int) $row->invoice_id . '</a></td>';
        echo '<td>' . novastripe_checkout_admin_e((string) $row->mode) . '</td>';
        echo '<td style="color:' . $stateColour . ';font-weight:bold">' . novastripe_checkout_admin_e((string) $row->state) . '</td>';
        echo '<td>' . novastripe_checkout_admin_e($row->invoice_amount . ' ' . $row->invoice_currency) . '</td>';
        echo '<td>' . novastripe_checkout_admin_e($row->stripe_amount . ' ' . $row->stripe_currency) . '</td>';
        echo '<td>' . novastripe_checkout_admin_e(rtrim(rtrim((string) $row->exchange_rate, '0'), '.') . ' (' . $row->rate_source . ')') . '</td>';
        echo '<td><code>' . novastripe_checkout_admin_e((string) $row->payment_intent_id) . '</code></td>';
        echo '<td>' . novastripe_checkout_admin_e((string) $row->credited_via) . '</td>';
        echo '<td>' . novastripe_checkout_admin_e((string) $row->updated_at) . '</td>';
        echo '</tr>';
        if (!empty($row->last_error)) {
            echo '<tr><td colspan="9" style="color:#a94442">' . novastripe_checkout_admin_e((string) $row->last_error) . '</td></tr>';
        }
    }

    echo '</tbody></table>';
}

/**
 * @param Config $config
 * @param string $moduleLink
 */
function novastripe_checkout_admin_renderLogs(Config $config, $moduleLink)
{
    if (!PaymentStore::isReady()) {
        echo '<div class="errorbox">The database is not in sync yet. Use Create / Repair Database on the Health Check tab.</div>';

        return;
    }

    $level = novastripe_checkout_admin_query('nsclevel');
    $level = isset(ModuleLog::SEVERITY[$level]) ? $level : '';
    $event = substr(novastripe_checkout_admin_query('nscevent'), 0, 64);
    $invoiceId = (int) novastripe_checkout_admin_query('nscinvoice');

    $total = ModuleLog::total();
    $counts = ModuleLog::levelCounts();
    $retention = $config->logRetention();

    echo '<p>' . (int) $total . ' of a maximum ' . (int) $retention . ' entries stored, recording <strong>'
        . novastripe_checkout_admin_e($config->logThreshold()) . '</strong> and above. '
        . 'Entries beyond the limit are deleted automatically. Change the limit and detail level in the '
        . novastripe_checkout_admin_settingsLink() . '.</p>';

    $badges = [];
    foreach ([ModuleLog::ERROR, ModuleLog::WARNING, ModuleLog::INFO, ModuleLog::DEBUG] as $name) {
        $badges[] = novastripe_checkout_admin_e(ucfirst($name)) . ': ' . (int) ($counts[$name] ?? 0);
    }
    echo '<p>' . implode(' &middot; ', $badges) . '</p>';

    echo '<form method="get" action="addonmodules.php" class="form-inline" style="margin-bottom:12px">';
    echo '<input type="hidden" name="module" value="novastripe_checkout_admin">';
    echo '<input type="hidden" name="nsctab" value="logs">';
    echo '<select name="nsclevel" class="form-control"><option value="">All levels</option>';
    foreach (array_keys(ModuleLog::SEVERITY) as $name) {
        $selected = $level === $name ? ' selected' : '';
        echo '<option value="' . novastripe_checkout_admin_e($name) . '"' . $selected . '>'
            . novastripe_checkout_admin_e(ucfirst($name)) . ' and worse</option>';
    }
    echo '</select> ';
    echo '<select name="nscevent" class="form-control"><option value="">All events</option>';
    foreach (ModuleLog::events() as $name) {
        $selected = $event === $name ? ' selected' : '';
        echo '<option value="' . novastripe_checkout_admin_e($name) . '"' . $selected . '>' . novastripe_checkout_admin_e($name) . '</option>';
    }
    echo '</select> ';
    echo '<input type="text" name="nscinvoice" class="form-control" style="width:140px" placeholder="Invoice ID" value="'
        . ($invoiceId > 0 ? (int) $invoiceId : '') . '"> ';
    echo '<button class="btn btn-default" type="submit">Filter</button> ';
    echo '<a class="btn btn-link" href="' . novastripe_checkout_admin_e($moduleLink . '&nsctab=logs') . '">Reset</a>';
    echo '</form>';

    echo novastripe_checkout_admin_form($moduleLink, 'logs', [
        ['prune_logs', 'Trim To Retention Limit', 'btn-default', ''],
        ['clear_logs', 'Clear All Logs', 'btn-danger', 'This permanently deletes every NovaStripe log entry. Continue?'],
    ]);

    $rows = ModuleLog::recent(['level' => $level, 'event' => $event, 'invoice_id' => $invoiceId], 300);
    if (!$rows) {
        echo '<div class="infobox">No log entries match.</div>';

        return;
    }

    echo '<table class="table table-bordered table-striped" style="background:#fff"><thead><tr>';
    foreach (['Time (UTC)', 'Level', 'Event', 'Invoice', 'Message'] as $heading) {
        echo '<th>' . $heading . '</th>';
    }
    echo '</tr></thead><tbody>';

    foreach ($rows as $row) {
        $colours = [
            ModuleLog::ERROR => ['#a94442', '#f2dede'],
            ModuleLog::WARNING => ['#8a6d3b', '#fcf8e3'],
            ModuleLog::INFO => ['#31708f', '#d9edf7'],
            ModuleLog::DEBUG => ['#777', '#f5f5f5'],
        ];
        [$colour, $background] = $colours[$row->level] ?? ['#333', '#fff'];

        echo '<tr>';
        echo '<td style="white-space:nowrap">' . novastripe_checkout_admin_e((string) $row->created_at) . '</td>';
        echo '<td style="color:' . $colour . ';background:' . $background . ';font-weight:bold">'
            . novastripe_checkout_admin_e(ucfirst((string) $row->level)) . '</td>';
        echo '<td><code>' . novastripe_checkout_admin_e((string) $row->event) . '</code></td>';
        echo '<td>' . ((int) $row->invoice_id > 0
            ? '<a href="invoices.php?action=edit&id=' . (int) $row->invoice_id . '">#' . (int) $row->invoice_id . '</a>'
            : '&mdash;') . '</td>';
        echo '<td>' . novastripe_checkout_admin_e((string) $row->message);
        if (!empty($row->context)) {
            $context = json_decode((string) $row->context, true);
            if (is_array($context) && $context) {
                $parts = [];
                foreach ($context as $key => $value) {
                    if ($key === 'invoice_id' || $value === '' || $value === null) {
                        continue;
                    }
                    $parts[] = novastripe_checkout_admin_e($key . ': ' . $value);
                }
                if ($parts) {
                    echo '<div style="color:#777;font-size:11px;margin-top:3px">' . implode(' &middot; ', $parts) . '</div>';
                }
            }
        }
        echo '</td></tr>';
    }

    echo '</tbody></table>';
}

/**
 * @param Config $config
 * @param string $moduleLink
 */
function novastripe_checkout_admin_renderUpdates(Config $config, $moduleLink)
{
    $status = Updater::status($config, false);

    if (!$config->updateCheckEnabled()) {
        echo '<div class="infobox">Update checks are off. Turn on <strong>Check For Updates</strong> in the '
            . novastripe_checkout_admin_settingsLink() . ' to be told about new versions.</div>';
    }

    if ($status['available']) {
        echo '<div class="infobox"><strong>Version ' . novastripe_checkout_admin_e($status['latest'])
            . ' is available.</strong> You are running ' . novastripe_checkout_admin_e($status['current']) . '.</div>';
    } elseif ($status['latest'] !== '') {
        echo '<div class="successbox">You are running the latest release, ' . novastripe_checkout_admin_e($status['current']) . '.</div>';
    }
    if ($status['error'] !== '') {
        echo '<div class="errorbox">' . novastripe_checkout_admin_e($status['error']) . '</div>';
    }

    $buttons = [['check_updates', 'Check Now', 'btn-default', '']];
    if ($status['available'] && $config->allowOneClickUpdate()) {
        $buttons[] = [
            'apply_update',
            'Install ' . $status['latest'],
            'btn-primary',
            'This replaces the NovaStripe module files with version ' . $status['latest']
                . '. The current files are backed up first. Do not run it while customers are paying. Continue?',
        ];
    }
    echo novastripe_checkout_admin_form($moduleLink, 'updates', $buttons, '', ['nsc_version' => $status['latest']]);

    if ($status['available'] && !$config->allowOneClickUpdate()) {
        echo '<div class="infobox">'
            . '<p style="margin:0 0 8px"><strong>One-click updates are off</strong>, which is the default for a payment module, '
            . 'because installing an update overwrites live payment files.</p>'
            . '<p style="margin:0 0 4px"><strong>To turn it on:</strong></p>'
            . '<ol style="margin:0 0 8px 20px">'
            . '<li>Open ' . novastripe_checkout_admin_settingsLink('System Settings, Payment Gateways') . '</li>'
            . '<li>Select the <strong>Manage Existing Gateways</strong> tab, then <strong>NovaStripe Checkout</strong></li>'
            . '<li>Tick <strong>Allow One-Click Update</strong> and press <strong>Save Changes</strong></li>'
            . '<li>Come back here and the install button will appear</li>'
            . '</ol>'
            . '<p style="margin:0">Prefer to do it by hand? '
            . '<a href="' . novastripe_checkout_admin_e($status['url']) . '" target="_blank" rel="noopener">Download '
            . novastripe_checkout_admin_e($status['latest']) . '</a>, upload its <code>modules/</code> directory over your existing one, '
            . 'then run <strong>Verify / Repair Database</strong> and the health check. '
            . 'Either way, back up first and avoid doing it while customers are paying.</p>'
            . '</div>';
    }

    echo '<p style="color:#777">'
        . ($status['checked'] > 0
            ? 'Last checked ' . novastripe_checkout_admin_e(gmdate('Y-m-d H:i', $status['checked'])) . ' UTC. '
            : '')
        . 'Checked every ' . (int) $config->updateCheckHours() . ' hour(s) against '
        . '<a href="' . novastripe_checkout_admin_e(Updater::RELEASES_PAGE) . '" target="_blank" rel="noopener">GitHub Releases</a>.</p>';

    echo '<h3>Changelog</h3>';
    if (!$status['releases']) {
        echo '<div class="infobox">No release notes are available right now.</div>';

        return;
    }

    foreach ($status['releases'] as $release) {
        $version = (string) $release['version'];
        $isCurrent = version_compare($version, $status['current'], '==');
        $isNewer = version_compare($version, $status['current'], '>');

        $badge = '';
        if ($isCurrent) {
            $badge = ' <span class="label label-success">installed</span>';
        } elseif ($isNewer) {
            $badge = ' <span class="label label-info">new</span>';
        }
        if (!empty($release['prerelease'])) {
            $badge .= ' <span class="label label-warning">pre-release</span>';
        }

        echo '<div style="background:#fff;border:1px solid #ddd;border-radius:4px;padding:12px 16px;margin-bottom:10px">';
        echo '<h4 style="margin:0 0 6px"><a href="' . novastripe_checkout_admin_e((string) $release['url'])
            . '" target="_blank" rel="noopener">' . novastripe_checkout_admin_e((string) $release['name']) . '</a>' . $badge . '</h4>';
        if (!empty($release['published'])) {
            echo '<p style="color:#777;margin:0 0 8px">Released ' . novastripe_checkout_admin_e(substr((string) $release['published'], 0, 10)) . '</p>';
        }
        $notes = trim((string) $release['notes']);
        echo $notes !== ''
            ? '<pre style="white-space:pre-wrap;background:#f7f7f7;border:0;margin:0">' . novastripe_checkout_admin_e($notes) . '</pre>'
            : '<p style="color:#777;margin:0">No notes were published for this release.</p>';
        echo '</div>';
    }
}

/**
 * Report Issue tab: shows exactly what would be sent, then links to a
 * prefilled GitHub issue form carrying it.
 *
 * The diagnostics are assembled from an allowlist in Diagnostics and then
 * scrubbed, so no site URL, Stripe key, customer detail, invoice number or
 * amount can leave the server. The administrator sees the full text before
 * anything is sent, and can edit or shorten it in the issue form.
 *
 * @param Config $config
 */
function novastripe_checkout_admin_renderReport(Config $config)
{
    $diagnostics = Diagnostics::text($config);

    echo '<div class="infobox"><strong>Issues are public.</strong> The report below is built from a fixed list of '
        . 'non-identifying values and then scrubbed. It contains no site address, Stripe key, webhook secret, '
        . 'customer detail, invoice number or payment amount. Read it before you send it.</div>';

    $templates = [
        'payment_not_credited.yml' => ['Payment taken but invoice not marked paid', 'btn-primary'],
        'bug_report.yml' => ['Something else is broken', 'btn-default'],
        'feature_request.yml' => ['Request a feature', 'btn-default'],
        'question.yml' => ['Ask a question', 'btn-default'],
    ];

    echo '<h3>Open an issue</h3><p>';
    foreach ($templates as $template => $meta) {
        [$label, $class] = $meta;
        echo '<a class="btn ' . $class . '" style="margin:0 6px 6px 0" target="_blank" rel="noopener" href="'
            . novastripe_checkout_admin_e(Diagnostics::issueUrl($config, $template)) . '">'
            . novastripe_checkout_admin_e($label) . '</a> ';
    }
    echo '</p><p style="color:#777">The first two carry the report below, plus your module, WHMCS and PHP versions '
        . 'and the Stripe mode, already filled in. It opens in a new tab so you can review and edit before submitting.</p>';

    echo '<h3>What would be sent</h3>';
    echo '<textarea id="nsc-diagnostics" class="form-control" rows="26" readonly '
        . 'style="font-family:Menlo,Consolas,monospace;font-size:12px;background:#fff">'
        . novastripe_checkout_admin_e($diagnostics)
        . '</textarea>';
    echo '<p style="margin-top:8px">'
        . '<button type="button" class="btn btn-default" onclick="novastripeCopyDiagnostics(this)">Copy to clipboard</button> '
        . '<span style="color:#777">' . number_format(strlen($diagnostics)) . ' characters</span></p>';

    echo '<script>function novastripeCopyDiagnostics(button){'
        . 'var box=document.getElementById("nsc-diagnostics");'
        . 'box.select();box.setSelectionRange(0,box.value.length);'
        . 'var done=function(){var old=button.innerHTML;button.innerHTML="Copied";'
        . 'setTimeout(function(){button.innerHTML=old;},1500);};'
        . 'if(navigator.clipboard&&navigator.clipboard.writeText){'
        . 'navigator.clipboard.writeText(box.value).then(done,function(){document.execCommand("copy");done();});'
        . '}else{document.execCommand("copy");done();}}</script>';

    echo '<h3>Never include</h3><ul>'
        . '<li>Stripe secret keys or webhook signing secrets</li>'
        . '<li>Your site address, or the callback and return URLs</li>'
        . '<li>Customer names, email addresses or payment details</li>'
        . '<li>Stripe session, PaymentIntent or refund identifiers, which identify a real payment</li>'
        . '</ul>'
        . '<p>Found a security problem? Do not open a public issue. '
        . '<a href="https://github.com/asma019/Stripe-Checkout-For-WHMCS/security/advisories/new" target="_blank" rel="noopener">'
        . 'Report it privately</a> or email <a href="mailto:hello@mehedims.com">hello@mehedims.com</a>.</p>';
}

/**
 * Link to the gateway's own settings page.
 *
 * Relative on purpose: the WHMCS admin directory is usually renamed, and this
 * page is already served from it, so a relative path lands in the right place
 * without the module needing to know the name.
 *
 * @param string $label
 * @return string
 */
function novastripe_checkout_admin_settingsLink($label = 'NovaStripe Checkout gateway settings')
{
    return '<a href="configgateways.php">' . novastripe_checkout_admin_e($label) . '</a>';
}

/**
 * Build an action form. Buttons post back to the module with the WHMCS admin
 * token, and may carry a confirmation prompt.
 *
 * @param string $moduleLink
 * @param string $tab
 * @param array  $buttons Each: [action, label, cssClass, confirmText]
 * @param string $extraHtml
 * @param array  $hidden
 * @return string
 */
function novastripe_checkout_admin_form($moduleLink, $tab, array $buttons, $extraHtml = '', array $hidden = [])
{
    $token = function_exists('generate_token') ? generate_token('plain') : '';

    $html = '<form method="post" action="' . novastripe_checkout_admin_e($moduleLink . '&nsctab=' . $tab) . '" style="margin-bottom:18px">';
    $html .= '<input type="hidden" name="token" value="' . novastripe_checkout_admin_e($token) . '">';
    foreach ($hidden as $name => $value) {
        $html .= '<input type="hidden" name="' . novastripe_checkout_admin_e($name) . '" value="' . novastripe_checkout_admin_e($value) . '">';
    }

    foreach ($buttons as $button) {
        [$action, $label, $class, $confirm] = $button;
        $onclick = $confirm !== ''
            ? ' onclick="return confirm(\'' . novastripe_checkout_admin_e(str_replace("'", '', $confirm)) . '\');"'
            : '';
        $html .= '<button class="btn ' . novastripe_checkout_admin_e($class) . '" type="submit" name="nsc_action" value="'
            . novastripe_checkout_admin_e($action) . '"' . $onclick . '>' . novastripe_checkout_admin_e($label) . '</button> ';
    }

    $html .= $extraHtml . '</form>';

    return $html;
}

/**
 * @param string $status
 * @return string
 */
function novastripe_checkout_admin_statusCell($status)
{
    $labels = [
        HealthCheck::OK => ['Pass', '#3c763d', '#dff0d8'],
        HealthCheck::WARN => ['Warning', '#8a6d3b', '#fcf8e3'],
        HealthCheck::FAIL => ['Fail', '#a94442', '#f2dede'],
    ];
    [$label, $colour, $background] = $labels[$status] ?? ['Unknown', '#333', '#fff'];

    return '<td style="width:150px;color:' . $colour . ';background:' . $background . ';font-weight:bold">' . $label . '</td>';
}

/**
 * Read one request value as a string.
 *
 * Anything that is not a scalar, such as the array produced by `?x[]=1`,
 * becomes an empty string rather than reaching code that would use it as an
 * array key or cast it.
 *
 * @param string     $name
 * @param array|null $source Defaults to the query string
 * @return string
 */
function novastripe_checkout_admin_query($name, ?array $source = null)
{
    $source = $source === null ? $_GET : $source;
    $value = $source[$name] ?? '';

    return is_scalar($value) ? trim((string) $value) : '';
}

/**
 * @param string $value
 * @return string
 */
function novastripe_checkout_admin_e($value)
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}
