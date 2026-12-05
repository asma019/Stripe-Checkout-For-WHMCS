<?php
/**
 * NovaStripe Checkout Admin
 *
 * WHMCS admin addon providing the health check, the database create/repair
 * action and payment visibility for the NovaStripe Checkout gateway.
 *
 * Access is controlled by WHMCS administrator roles under
 * Setup, Addon Modules, so only the roles you choose can see it.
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
use NovaStripeCheckout\HealthCheck;
use NovaStripeCheckout\PaymentStore;
use NovaStripeCheckout\Reconciler;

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
        'description' => 'Health check, database setup and payment audit for the NovaStripe Checkout gateway. Keep this active: it also runs the cron job that reconciles payments a webhook missed.',
        'version' => '3.0.0',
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
    return ['status' => 'success', 'description' => 'NovaStripe payment audit records were kept.'];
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
    $notices = novastripe_checkout_admin_handlePost($config);

    $tab = in_array($_GET['nsctab'] ?? 'health', ['health', 'payments'], true) ? $_GET['nsctab'] : 'health';

    echo '<!-- NovaStripe Checkout for WHMCS by mehedims.com -->';
    foreach ($notices as $notice) {
        echo $notice;
    }

    echo '<ul class="nav nav-tabs" style="margin-bottom:15px">';
    foreach (['health' => 'Health Check', 'payments' => 'Payments'] as $key => $label) {
        $active = $tab === $key ? ' class="active"' : '';
        echo '<li' . $active . '><a href="' . novastripe_checkout_admin_e($moduleLink . '&nsctab=' . $key) . '">' . $label . '</a></li>';
    }
    echo '</ul>';

    if ($tab === 'payments') {
        novastripe_checkout_admin_renderPayments();
    } else {
        novastripe_checkout_admin_renderHealth($config, $moduleLink);
    }

    echo '<p style="margin-top:20px;color:#777">NovaStripe Checkout ' . Config::VERSION
        . ' &middot; <a href="https://mehedims.com" target="_blank" rel="noopener">mehedims.com</a>'
        . ' &middot; <a href="mailto:hello@mehedims.com">hello@mehedims.com</a>'
        . ' &middot; <a href="https://github.com/asma019/Stripe-Checkout-For-WHMCS" target="_blank" rel="noopener">Source</a></p>';
}

/**
 * Handle the admin actions. Every action is a POST carrying the WHMCS admin
 * CSRF token, so a link alone can never trigger one.
 *
 * @param Config $config
 * @return string[] HTML notices
 */
function novastripe_checkout_admin_handlePost(Config $config)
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
        if ($action === 'repair_database') {
            $applied = PaymentStore::ensureSchema();

            return ['<div class="infobox">' . ($applied
                ? 'Database updated: ' . novastripe_checkout_admin_e(implode('; ', $applied)) . '.'
                : 'Database was already in sync.') . '</div>'];
        }

        if ($action === 'reconcile') {
            $report = (new Reconciler($config))->run(100);
            $summary = sprintf(
                'Checked %d payment(s): %d credited, %d still pending, %d expired.',
                $report['checked'],
                $report['credited'],
                $report['pending'],
                $report['expired']
            );
            $notices = ['<div class="infobox">' . novastripe_checkout_admin_e($summary) . '</div>'];
            if ($report['errors']) {
                $notices[] = '<div class="errorbox">' . novastripe_checkout_admin_e(implode(' | ', array_slice($report['errors'], 0, 10))) . '</div>';
            }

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
    $token = function_exists('generate_token') ? generate_token('plain') : '';

    if (!$storage['ready']) {
        echo '<div class="errorbox"><strong>Database not in sync.</strong> '
            . novastripe_checkout_admin_e($storage['message'])
            . ' Nothing can be charged until this is fixed.</div>';
    }

    echo '<form method="post" action="' . novastripe_checkout_admin_e($moduleLink . '&nsctab=health') . '" style="margin-bottom:18px">';
    echo '<input type="hidden" name="token" value="' . novastripe_checkout_admin_e($token) . '">';
    echo '<button class="btn btn-primary" type="submit" name="nsc_action" value="repair_database">'
        . ($storage['ready'] ? 'Verify / Repair Database' : 'Create / Repair Database') . '</button> ';
    echo '<button class="btn btn-default" type="submit" name="nsc_action" value="reconcile">Reconcile Payments Now</button> ';
    echo '<a class="btn btn-default" href="' . novastripe_checkout_admin_e($moduleLink . '&nsctab=health') . '">Re-run Health Check</a>';
    echo '</form>';

    $result = (new HealthCheck($config))->run(true);
    $summary = $result['summary'];

    $boxClass = $result['healthy'] ? ($summary[HealthCheck::WARN] > 0 ? 'infobox' : 'successbox') : 'errorbox';
    echo '<div class="' . $boxClass . '"><strong>'
        . ($result['healthy'] ? 'Ready to take payments.' : 'Not ready to take payments.')
        . '</strong> ' . (int) $summary[HealthCheck::OK] . ' passed, '
        . (int) $summary[HealthCheck::WARN] . ' warning(s), '
        . (int) $summary[HealthCheck::FAIL] . ' failure(s).</div>';

    $labels = [
        HealthCheck::OK => ['Pass', '#3c763d', '#dff0d8'],
        HealthCheck::WARN => ['Warning', '#8a6d3b', '#fcf8e3'],
        HealthCheck::FAIL => ['Fail', '#a94442', '#f2dede'],
    ];

    $currentGroup = '';
    echo '<table class="table table-bordered" style="background:#fff">';
    foreach ($result['checks'] as $check) {
        if ($check['group'] !== $currentGroup) {
            $currentGroup = $check['group'];
            echo '<tr><th colspan="3" style="background:#f5f5f5">' . novastripe_checkout_admin_e($currentGroup) . '</th></tr>';
        }
        [$label, $colour, $background] = $labels[$check['status']];
        echo '<tr>';
        echo '<td style="width:150px;color:' . $colour . ';background:' . $background . ';font-weight:bold">' . $label . '</td>';
        echo '<td style="width:230px">' . novastripe_checkout_admin_e($check['label']) . '</td>';
        echo '<td>' . novastripe_checkout_admin_e($check['detail']) . '</td>';
        echo '</tr>';
    }
    echo '</table>';

    echo '<h3>Stripe webhook setup</h3>';
    echo '<p>Create a webhook endpoint in the Stripe Dashboard pointing at:</p>';
    echo '<pre>' . novastripe_checkout_admin_e($config->callbackUrl()) . '</pre>';
    echo '<p>Subscribe to these events:</p><pre>'
        . novastripe_checkout_admin_e(implode("\n", \NovaStripeCheckout\WebhookController::REQUIRED_EVENTS))
        . "\n\n# optional, for logging and reconciliation\n"
        . novastripe_checkout_admin_e(implode("\n", \NovaStripeCheckout\WebhookController::OPTIONAL_EVENTS))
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
 * @param string $value
 * @return string
 */
function novastripe_checkout_admin_e($value)
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}
