<?php
/**
 * NovaStripe Checkout for WHMCS
 *
 * The module's own activity log, shown on the Logs tab of the admin addon.
 *
 * It exists because the WHMCS gateway log is per-transaction and the module
 * log is per-API-call, so neither gives an operator one readable timeline of
 * what the gateway did and why. This one does, with a retention limit the
 * administrator sets.
 *
 * Writing a log line must never affect a payment, so every method here
 * swallows storage failures. Pruning is amortised: it runs on a fraction of
 * writes and deletes by id, so the table stays within the configured limit
 * without a COUNT on every insert.
 *
 * Maintained by mehedims.com | https://mehedims.com
 * Source: https://github.com/asma019/Stripe-Checkout-For-WHMCS
 * Contact: hello@mehedims.com
 * @license MIT
 */

namespace NovaStripeCheckout;

use WHMCS\Database\Capsule;

class ModuleLog
{
    const TABLE = 'mod_novastripe_checkout_log';

    const DEBUG = 'debug';
    const INFO = 'info';
    const WARNING = 'warning';
    const ERROR = 'error';

    /** Severity ranking used for the configured threshold. */
    const SEVERITY = [
        self::DEBUG => 10,
        self::INFO => 20,
        self::WARNING => 30,
        self::ERROR => 40,
    ];

    /** Prune runs on one write in this many, keeping writes cheap. */
    const PRUNE_EVERY = 10;

    /** Longest message and context kept, to bound row size. */
    const MAX_MESSAGE = 1000;
    const MAX_CONTEXT = 4000;

    /**
     * @param Config $config
     * @param string $level   One of the level constants
     * @param string $event   Short machine-ish label, e.g. "payment.credited"
     * @param string $message Human readable summary
     * @param array  $context Extra detail; keys are shown verbatim in the UI
     */
    public static function write(Config $config, $level, $event, $message, array $context = [])
    {
        try {
            $level = isset(self::SEVERITY[$level]) ? $level : self::INFO;
            if (self::SEVERITY[$level] < self::SEVERITY[$config->logThreshold()]) {
                return;
            }
            if (!PaymentStore::isReady()) {
                return;
            }

            $invoiceId = (int) ($context['invoice_id'] ?? 0);
            $paymentId = (int) ($context['payment_id'] ?? 0);
            unset($context['payment_id']);

            $id = Capsule::table(self::TABLE)->insertGetId([
                'created_at' => gmdate('Y-m-d H:i:s'),
                'level' => $level,
                'event' => substr((string) $event, 0, 64),
                'message' => substr(self::scrub($config, (string) $message), 0, self::MAX_MESSAGE),
                'invoice_id' => $invoiceId,
                'payment_id' => $paymentId,
                'context' => self::encodeContext($config, $context),
                'mode' => $config->mode(),
            ]);

            if ($id > 0 && $id % self::PRUNE_EVERY === 0) {
                self::prune($config, $id);
            }
        } catch (\Throwable $e) {
            // Logging must never break the caller.
        }
    }

    /**
     * Delete anything beyond the configured retention limit.
     *
     * @param Config   $config
     * @param int|null $newestId Known newest id, or null to look it up
     * @return int Rows removed
     */
    public static function prune(Config $config, $newestId = null)
    {
        try {
            if (!PaymentStore::isReady()) {
                return 0;
            }
            if ($newestId === null) {
                $newestId = (int) Capsule::table(self::TABLE)->max('id');
            }
            $cutoff = (int) $newestId - $config->logRetention();
            if ($cutoff <= 0) {
                return 0;
            }

            $removed = (int) Capsule::table(self::TABLE)->where('id', '<=', $cutoff)->delete();
            if ($removed > 0) {
                Meta::touch(Meta::LAST_LOG_PRUNE);
            }

            return $removed;
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /**
     * @param array $filters level|event|invoice_id|search
     * @param int   $limit
     * @return array
     */
    public static function recent(array $filters = [], $limit = 200)
    {
        try {
            if (!PaymentStore::isReady()) {
                return [];
            }

            $query = Capsule::table(self::TABLE);

            if (!empty($filters['level']) && isset(self::SEVERITY[$filters['level']])) {
                // A chosen level means "this and worse", which is what an
                // operator actually wants from a level filter.
                $wanted = [];
                foreach (self::SEVERITY as $name => $weight) {
                    if ($weight >= self::SEVERITY[$filters['level']]) {
                        $wanted[] = $name;
                    }
                }
                $query->whereIn('level', $wanted);
            }
            if (!empty($filters['invoice_id'])) {
                $query->where('invoice_id', (int) $filters['invoice_id']);
            }
            if (!empty($filters['event'])) {
                $query->where('event', (string) $filters['event']);
            }

            return $query->orderBy('id', 'desc')
                ->limit(max(1, min(1000, (int) $limit)))
                ->get()
                ->all();
        } catch (\Throwable $e) {
            return [];
        }
    }

    /** @return int */
    public static function total()
    {
        try {
            return PaymentStore::isReady() ? (int) Capsule::table(self::TABLE)->count() : 0;
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /** @return array<string,int> level => count */
    public static function levelCounts()
    {
        try {
            if (!PaymentStore::isReady()) {
                return [];
            }

            $counts = [];
            $rows = Capsule::table(self::TABLE)->selectRaw('level, COUNT(*) AS total')->groupBy('level')->get();
            foreach ($rows as $row) {
                $counts[(string) $row->level] = (int) $row->total;
            }

            return $counts;
        } catch (\Throwable $e) {
            return [];
        }
    }

    /** @return string[] Distinct event labels, for the filter dropdown */
    public static function events()
    {
        try {
            if (!PaymentStore::isReady()) {
                return [];
            }

            $events = [];
            foreach (Capsule::table(self::TABLE)->selectRaw('event, COUNT(*) AS total')->groupBy('event')->get() as $row) {
                $events[] = (string) $row->event;
            }
            sort($events);

            return $events;
        } catch (\Throwable $e) {
            return [];
        }
    }

    /** @return int Rows removed */
    public static function clear()
    {
        try {
            return PaymentStore::isReady() ? (int) Capsule::table(self::TABLE)->delete() : 0;
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /**
     * @param Config $config
     * @param array  $context
     * @return string|null
     */
    private static function encodeContext(Config $config, array $context)
    {
        if (!$context) {
            return null;
        }

        $clean = [];
        foreach ($context as $key => $value) {
            if (is_scalar($value) || $value === null) {
                $clean[$key] = $value === null ? '' : (string) $value;
            } else {
                $encoded = json_encode($value);
                $clean[$key] = $encoded === false ? '[unencodable]' : $encoded;
            }
        }

        $json = json_encode($clean);
        if ($json === false) {
            return null;
        }

        return substr(self::scrub($config, $json), 0, self::MAX_CONTEXT);
    }

    /**
     * Strip anything secret before it reaches storage, so the log is safe to
     * read, export and paste into a bug report.
     *
     * @param Config $config
     * @param string $text
     * @return string
     */
    private static function scrub(Config $config, $text)
    {
        $raw = $config->raw();
        $secrets = array_filter([
            trim((string) ($raw['StripeSkLive'] ?? '')),
            trim((string) ($raw['StripeSkTest'] ?? '')),
            trim((string) ($raw['StripeWebhookKey'] ?? '')),
            trim((string) ($raw['StripeWebhookKeyTest'] ?? '')),
        ]);
        if ($secrets) {
            $text = str_replace($secrets, '[redacted]', $text);
        }

        // Catch any key-shaped string that was never in the settings, such as
        // one quoted back inside a Stripe error message.
        return (string) preg_replace('/\b(sk|rk|whsec)_[A-Za-z0-9_]{8,}/', '[redacted]', $text);
    }
}
