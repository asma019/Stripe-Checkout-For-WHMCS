<?php
/**
 * NovaStripe Checkout - CI entry point check
 *
 * WHMCS calls a gateway's _config() and _MetaData() with no arguments, and
 * loads the addon and its dashboard widget on admin page loads. `php -l`
 * cannot see a variable that only exists in another function, so a fatal
 * error on the Payment Gateways page can pass a syntax check and still take
 * that page down in production. This calls the entry points the way WHMCS
 * calls them and checks the shape of what comes back.
 *
 * It lives under .github/ so it is never part of the shipped module.
 *
 * Run: php .github/ci/entrypoints.php
 *
 * Maintained by mehedims.com | https://mehedims.com
 * Source: https://github.com/asma019/Stripe-Checkout-For-WHMCS
 * Contact: hello@mehedims.com
 * @license MIT
 */

namespace WHMCS\Database {

    /** Enough of Capsule for the entry points to run without a database. */
    class Capsule
    {
        public static function table($table)
        {
            return new Query($table);
        }

        public static function schema()
        {
            return new Schema();
        }

        public static function connection()
        {
            throw new \Exception('no database in CI');
        }
    }

    class Query
    {
        private $table;

        public function __construct($table)
        {
            $this->table = $table;
        }

        public function __call($method, $arguments)
        {
            return $this;
        }

        public function get()
        {
            return new Collection($this->rows());
        }

        public function first()
        {
            $rows = $this->rows();

            return $rows ? $rows[0] : null;
        }

        public function value($column)
        {
            $row = $this->first();

            return $row && isset($row->{$column}) ? $row->{$column} : '';
        }

        public function count()
        {
            return 0;
        }

        public function max($column)
        {
            return 0;
        }

        public function exists()
        {
            return false;
        }

        public function sum($column)
        {
            return 0;
        }

        public function insertGetId($values)
        {
            return 1;
        }

        public function insert($values)
        {
            return true;
        }

        public function update($values)
        {
            return 0;
        }

        public function delete()
        {
            return 0;
        }

        private function rows()
        {
            if ($this->table === 'tblpaymentgateways') {
                return [
                    (object) ['setting' => 'type', 'value' => 'third'],
                    (object) ['setting' => 'UpdateCheck', 'value' => ''],
                    (object) ['setting' => 'StripeCurrency', 'value' => 'USD'],
                ];
            }

            return [];
        }
    }

    class Collection implements \IteratorAggregate
    {
        private $items;

        public function __construct(array $items)
        {
            $this->items = $items;
        }

        public function all()
        {
            return $this->items;
        }

        public function getIterator(): \Traversable
        {
            return new \ArrayIterator($this->items);
        }
    }

    class Schema
    {
        public function hasTable($table)
        {
            return true;
        }

        public function hasColumn($table, $column)
        {
            return true;
        }
    }
}

namespace WHMCS\Module {

    /** Stand-in for the dashboard widget base class. */
    abstract class AbstractWidget
    {
        abstract public function getData();

        abstract public function generateOutput($data);
    }
}

namespace {

    define('WHMCS', true);

    function getGatewayVariables($module)
    {
        return ['type' => 'third', 'name' => 'NovaStripe Checkout', 'paymentmethod' => $module];
    }

    function logModuleCall(...$arguments)
    {
    }

    function logTransaction(...$arguments)
    {
    }

    function logActivity($message)
    {
    }

    function generate_token($type = '')
    {
        return 'ci-token';
    }

    function check_token($type)
    {
        return true;
    }

    $failed = 0;

    $check = function ($label, callable $body) use (&$failed) {
        try {
            $result = $body();
            echo "  ok    {$label}\n";

            return $result;
        } catch (\Throwable $e) {
            echo '::error::' . $label . ': ' . get_class($e) . ': ' . $e->getMessage() . "\n";
            $failed++;

            return null;
        }
    };

    require __DIR__ . '/../../modules/gateways/novastripe_checkout.php';

    $check('gateway _MetaData() with no arguments', function () {
        $meta = novastripe_checkout_MetaData();
        if (!is_array($meta) || empty($meta['DisplayName'])) {
            throw new \Exception('MetaData must return an array with a DisplayName');
        }

        return $meta;
    });

    $config = $check('gateway _config() with no arguments', function () {
        $config = novastripe_checkout_config();
        if (!is_array($config) || !$config) {
            throw new \Exception('config must return a non-empty array');
        }

        return $config;
    });

    if (is_array($config)) {
        $check('every setting uses a documented field type', function () use ($config) {
            // WHMCS documents these. System is documented for FriendlyName
            // alone, and an unrecognised type can be dropped together with
            // every field after it, which has hidden real settings before.
            $allowed = ['text', 'password', 'yesno', 'dropdown', 'radio', 'textarea'];

            if (!isset($config['FriendlyName'])) {
                throw new \Exception('FriendlyName is required');
            }
            if ($config['FriendlyName']['Type'] !== 'System') {
                throw new \Exception('FriendlyName must be type System');
            }

            foreach ($config as $name => $field) {
                if ($name === 'FriendlyName') {
                    continue;
                }
                if (!is_array($field) || !isset($field['Type'])) {
                    throw new \Exception("setting '{$name}' has no Type");
                }
                if (!in_array($field['Type'], $allowed, true)) {
                    throw new \Exception("setting '{$name}' uses undocumented Type '{$field['Type']}'");
                }
                if (empty($field['FriendlyName'])) {
                    throw new \Exception("setting '{$name}' has no FriendlyName");
                }
                if ($field['Type'] === 'dropdown' && empty($field['Options'])) {
                    throw new \Exception("dropdown '{$name}' has no Options");
                }
                if ($field['Type'] === 'dropdown'
                    && isset($field['Default'])
                    && !array_key_exists((string) $field['Default'], (array) $field['Options'])) {
                    throw new \Exception("dropdown '{$name}' default is not one of its options");
                }
            }

            return count($config);
        });

        $check('no duplicate setting labels', function () use ($config) {
            $seen = [];
            foreach ($config as $name => $field) {
                $label = $field['FriendlyName'] ?? '';
                if ($label !== '' && isset($seen[$label])) {
                    throw new \Exception("'{$label}' is used by both {$seen[$label]} and {$name}");
                }
                $seen[$label] = $name;
            }

            return true;
        });
    }

    require __DIR__ . '/../../modules/addons/novastripe_checkout_admin/novastripe_checkout_admin.php';

    $check('addon _config() with no arguments', function () {
        $config = novastripe_checkout_admin_config();
        foreach (['name', 'description', 'version', 'author'] as $key) {
            if (empty($config[$key])) {
                throw new \Exception("addon config is missing {$key}");
            }
        }

        return $config;
    });

    $check('addon request values are narrowed', function () {
        // An array used as an array key is a TypeError on PHP 8.
        $_GET = ['nsctab' => ['x'], 'nscinvoice' => ['9']];
        foreach (['nsctab', 'nscinvoice'] as $name) {
            if (novastripe_checkout_admin_query($name) !== '') {
                throw new \Exception("{$name} was not narrowed to a string");
            }
        }
        $_GET = ['nsctab' => ' logs '];
        if (novastripe_checkout_admin_query('nsctab') !== 'logs') {
            throw new \Exception('a normal value was not read');
        }

        return true;
    });

    require __DIR__ . '/../../modules/addons/novastripe_checkout_admin/widget.php';

    $check('dashboard widget renders every state', function () {
        if (!class_exists('NovaStripeCheckoutWidget')) {
            throw new \Exception('widget class was not declared');
        }
        $widget = new NovaStripeCheckoutWidget();
        $states = [
            ['state' => 'missing'],
            ['state' => 'inactive'],
            ['state' => 'error'],
            ['state' => 'out_of_sync', 'message' => '<img src=x onerror=alert(1)>'],
        ];
        foreach ($states as $state) {
            $html = $widget->generateOutput($state);
            if (!is_string($html) || $html === '') {
                throw new \Exception('widget produced no output for ' . $state['state']);
            }
            if (strpos($html, '<img') !== false) {
                throw new \Exception('widget did not escape its input');
            }
        }

        return true;
    });

    $check('diagnostics leak nothing identifying', function () {
        $config = new \NovaStripeCheckout\Config([
            'type' => 'third',
            'systemurl' => 'https://billing.example-merchant.com/whmcs/',
            'StripeSkLive' => 'sk_live_CIEXAMPLEKEY1234567',
            'StripeWebhookKey' => 'whsec_CIEXAMPLESECRET12345',
            'StatementDescriptor' => 'EXAMPLEBRAND',
            'StripeCurrency' => 'USD',
        ]);
        $text = \NovaStripeCheckout\Diagnostics::text($config);

        foreach (['example-merchant', '/whmcs/', 'sk_live_', 'whsec_', 'EXAMPLEBRAND', 'https://'] as $needle) {
            if (stripos($text, $needle) !== false) {
                throw new \Exception("diagnostics leaked '{$needle}'");
            }
        }
        if (strpos($text, 'Installed version') === false) {
            throw new \Exception('diagnostics lost their useful content');
        }

        return true;
    });

    echo $failed === 0
        ? "All entry points callable.\n"
        : "{$failed} failure(s).\n";

    exit($failed === 0 ? 0 : 1);
}
