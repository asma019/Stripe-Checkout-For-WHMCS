<?php
/**
 * NovaStripe Checkout for WHMCS
 *
 * Durable, module-owned payment records and exchange-rate cache.
 *
 * A payment record binds the invoice terms that were current when the
 * Checkout Session was created to that specific Stripe session. Crediting an
 * invoice requires a matching record, so a Stripe event that this module did
 * not create can never apply a payment. The record state is also the
 * idempotency guard: exactly one process can move a payment to credited.
 *
 * Maintained by mehedims.com | https://mehedims.com
 * Source: https://github.com/asma019/Stripe-Checkout-For-WHMCS
 * Contact: hello@mehedims.com
 * @license MIT
 */

namespace NovaStripeCheckout;

use WHMCS\Database\Capsule;

class PaymentStore
{
    const PAYMENTS_TABLE = 'mod_novastripe_checkout_payments';
    const RATES_TABLE = 'mod_novastripe_checkout_rates';

    /** Payment lifecycle states. */
    const STATE_CREATED = 'created';
    const STATE_PENDING = 'pending';
    const STATE_CREDITING = 'crediting';
    const STATE_PAID = 'paid';
    const STATE_FAILED = 'failed';
    const STATE_EXPIRED = 'expired';

    /**
     * How long a crediting claim may be held before another process may take
     * it over. A claim is only held across one addInvoicePayment() call, so
     * anything older than this means the holder died part-way through.
     */
    const CREDITING_STALE_SECONDS = 900;

    /** @var array|null Schema probe result for this request */
    private static $schemaMemo;

    /**
     * Schema state, including partially migrated installations.
     *
     * The result is memoised per request: this is consulted on every invoice
     * render, every log write and every health check, and each call would
     * otherwise issue a query per table and column.
     *
     * @return array{ready:bool,missing:string[],message:string}
     */
    public static function schemaStatus()
    {
        if (self::$schemaMemo !== null) {
            return self::$schemaMemo;
        }

        return self::$schemaMemo = self::probeSchema();
    }

    /** Forget the memoised schema probe, after a create or repair. */
    public static function flushSchemaCache()
    {
        self::$schemaMemo = null;
        Meta::flush();
    }

    /**
     * @return array{ready:bool,missing:string[],message:string}
     */
    private static function probeSchema()
    {
        try {
            $schema = Capsule::schema();
            $missing = [];

            if (!$schema->hasTable(self::PAYMENTS_TABLE)) {
                $missing[] = self::PAYMENTS_TABLE;
            } else {
                foreach (self::paymentColumns() as $column) {
                    if (!$schema->hasColumn(self::PAYMENTS_TABLE, $column)) {
                        $missing[] = self::PAYMENTS_TABLE . '.' . $column;
                    }
                }
            }
            foreach ([self::RATES_TABLE, ModuleLog::TABLE, Meta::TABLE] as $table) {
                if (!$schema->hasTable($table)) {
                    $missing[] = $table;
                }
            }

            if ($missing) {
                return [
                    'ready' => false,
                    'missing' => $missing,
                    'message' => 'Database is not in sync. Missing: ' . implode(', ', $missing) . '.',
                ];
            }

            return ['ready' => true, 'missing' => [], 'message' => 'Database is in sync.'];
        } catch (\Throwable $e) {
            return [
                'ready' => false,
                'missing' => [self::PAYMENTS_TABLE, self::RATES_TABLE, ModuleLog::TABLE, Meta::TABLE],
                'message' => 'Unable to inspect the database: ' . $e->getMessage(),
            ];
        }
    }

    /** @return string[] Columns the payments table must have */
    private static function paymentColumns()
    {
        return [
            'id', 'token_hash', 'mode', 'invoice_id', 'client_id',
            'invoice_amount', 'invoice_currency', 'stripe_currency',
            'stripe_amount', 'exchange_rate', 'rate_source',
            'checkout_session_id', 'payment_intent_id', 'state',
            'credited_via', 'event_id', 'refund_id', 'refund_state',
            'last_error', 'credited_at', 'created_at', 'updated_at',
        ];
    }

    /** @return bool */
    public static function isReady()
    {
        return self::schemaStatus()['ready'];
    }

    /**
     * Create every missing table and column. Existing payment rows are never
     * dropped or rewritten, so this is also the repair action offered in the
     * admin area.
     *
     * @return string[] Human readable list of what was created
     */
    public static function ensureSchema()
    {
        $schema = Capsule::schema();
        $applied = [];

        if (!$schema->hasTable(self::PAYMENTS_TABLE)) {
            $schema->create(self::PAYMENTS_TABLE, static function ($table) {
                /** @var \Illuminate\Database\Schema\Blueprint $table */
                $table->increments('id');
                $table->string('token_hash', 64)->unique();
                $table->string('mode', 8)->default('live');
                $table->integer('invoice_id')->unsigned()->index();
                $table->integer('client_id')->unsigned()->default(0);
                $table->decimal('invoice_amount', 16, 2)->default(0);
                $table->string('invoice_currency', 3)->default('');
                $table->string('stripe_currency', 3)->default('');
                $table->bigInteger('stripe_amount')->default(0);
                $table->decimal('exchange_rate', 24, 10)->default(0);
                $table->string('rate_source', 32)->default('');
                $table->string('checkout_session_id', 191)->nullable()->unique();
                $table->string('payment_intent_id', 191)->nullable()->index();
                $table->string('state', 16)->default(self::STATE_CREATED)->index();
                $table->string('credited_via', 16)->nullable();
                $table->string('event_id', 191)->nullable();
                $table->string('refund_id', 191)->nullable();
                $table->string('refund_state', 16)->nullable();
                $table->text('last_error')->nullable();
                $table->dateTime('credited_at')->nullable();
                $table->dateTime('created_at')->index();
                $table->dateTime('updated_at');
            });
            $applied[] = 'Created table ' . self::PAYMENTS_TABLE;
        } else {
            $applied = array_merge($applied, self::upgradePaymentsTable($schema));
        }

        if (!$schema->hasTable(self::RATES_TABLE)) {
            $schema->create(self::RATES_TABLE, static function ($table) {
                /** @var \Illuminate\Database\Schema\Blueprint $table */
                $table->increments('id');
                $table->string('source', 32)->unique();
                $table->longText('payload');
                $table->dateTime('fetched_at');
            });
            $applied[] = 'Created table ' . self::RATES_TABLE;
        }

        if (!$schema->hasTable(ModuleLog::TABLE)) {
            $schema->create(ModuleLog::TABLE, static function ($table) {
                /** @var \Illuminate\Database\Schema\Blueprint $table */
                $table->increments('id');
                $table->dateTime('created_at')->index();
                $table->string('level', 8)->index();
                $table->string('event', 64)->index();
                $table->text('message');
                $table->integer('invoice_id')->unsigned()->default(0)->index();
                $table->integer('payment_id')->unsigned()->default(0);
                $table->text('context')->nullable();
                $table->string('mode', 8)->default('live');
            });
            $applied[] = 'Created table ' . ModuleLog::TABLE;
        }

        if (!$schema->hasTable(Meta::TABLE)) {
            $schema->create(Meta::TABLE, static function ($table) {
                /** @var \Illuminate\Database\Schema\Blueprint $table */
                $table->increments('id');
                $table->string('name', 64)->unique();
                $table->longText('value');
                $table->dateTime('updated_at');
            });
            $applied[] = 'Created table ' . Meta::TABLE;
        }

        self::flushSchemaCache();

        return $applied;
    }

    /**
     * Add columns introduced after a table was first created.
     *
     * @param \Illuminate\Database\Schema\Builder $schema
     * @return string[]
     */
    private static function upgradePaymentsTable($schema)
    {
        $additions = [
            'mode' => static function ($table) {
                $table->string('mode', 8)->default('live');
            },
            'client_id' => static function ($table) {
                $table->integer('client_id')->unsigned()->default(0);
            },
            'credited_via' => static function ($table) {
                $table->string('credited_via', 16)->nullable();
            },
            'last_error' => static function ($table) {
                $table->text('last_error')->nullable();
            },
            'credited_at' => static function ($table) {
                $table->dateTime('credited_at')->nullable();
            },
        ];

        $applied = [];
        foreach ($additions as $column => $definition) {
            if (!$schema->hasColumn(self::PAYMENTS_TABLE, $column)) {
                $schema->table(self::PAYMENTS_TABLE, $definition);
                $applied[] = 'Added column ' . self::PAYMENTS_TABLE . '.' . $column;
            }
        }

        return $applied;
    }

    /**
     * Record the invoice terms for a payment about to be created on Stripe.
     *
     * @param array $payment
     * @return array{token:string,id:int}
     * @throws GatewayException
     */
    public function create(array $payment)
    {
        if (!self::isReady()) {
            throw new GatewayException('Payment audit storage is not ready.', 'error_storage');
        }

        $token = bin2hex(random_bytes(32));
        $now = gmdate('Y-m-d H:i:s');
        $id = Capsule::table(self::PAYMENTS_TABLE)->insertGetId([
            'token_hash' => hash('sha256', $token),
            'mode' => (string) $payment['mode'],
            'invoice_id' => (int) $payment['invoice_id'],
            'client_id' => (int) ($payment['client_id'] ?? 0),
            'invoice_amount' => (string) $payment['invoice_amount'],
            'invoice_currency' => strtoupper((string) $payment['invoice_currency']),
            'stripe_currency' => strtoupper((string) $payment['stripe_currency']),
            'stripe_amount' => (int) $payment['stripe_amount'],
            'exchange_rate' => (string) $payment['exchange_rate'],
            'rate_source' => (string) $payment['rate_source'],
            'state' => self::STATE_CREATED,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return ['token' => $token, 'id' => (int) $id];
    }

    /**
     * Bind the created Stripe session to its record.
     *
     * @param string $token
     * @param string $sessionId
     * @throws GatewayException
     */
    public function attachSession($token, $sessionId)
    {
        $updated = Capsule::table(self::PAYMENTS_TABLE)
            ->where('token_hash', hash('sha256', (string) $token))
            ->where('state', self::STATE_CREATED)
            ->update([
                'checkout_session_id' => (string) $sessionId,
                'state' => self::STATE_PENDING,
                'updated_at' => gmdate('Y-m-d H:i:s'),
            ]);

        if ($updated !== 1) {
            throw new GatewayException('Unable to bind the Checkout Session to its payment record.');
        }
    }

    /**
     * Find the record for a Stripe session, requiring the module-issued token
     * carried in the session metadata.
     *
     * @param string $token
     * @param string $sessionId
     * @return object|null
     */
    public function findForSession($token, $sessionId)
    {
        if (!self::isReady() || (string) $token === '' || (string) $sessionId === '') {
            return null;
        }

        return Capsule::table(self::PAYMENTS_TABLE)
            ->where('token_hash', hash('sha256', (string) $token))
            ->where('checkout_session_id', (string) $sessionId)
            ->first();
    }

    /**
     * Atomically take ownership of crediting a payment. Only the caller that
     * receives true may apply the payment to WHMCS, so concurrent webhook,
     * return-page and cron deliveries cannot double-credit an invoice.
     *
     * A claim is normally released within the same request. If the process
     * holding one dies first, for example on a PHP timeout between the claim
     * and the payment being recorded, the claim is taken over once it is
     * older than CREDITING_STALE_SECONDS. Without that, a payment Stripe had
     * already collected would stay uncredited forever and every later
     * delivery would report it as already handled.
     *
     * @param int $id
     * @return bool
     */
    public function claimForCrediting($id)
    {
        $now = gmdate('Y-m-d H:i:s');

        $claimed = Capsule::table(self::PAYMENTS_TABLE)
            ->where('id', (int) $id)
            ->whereIn('state', [self::STATE_CREATED, self::STATE_PENDING, self::STATE_FAILED])
            ->update(['state' => self::STATE_CREDITING, 'updated_at' => $now]);

        if ($claimed === 1) {
            return true;
        }

        // Take over an abandoned claim. The row lock on this statement makes
        // the takeover itself single-winner: a second caller finds the
        // timestamp already moved and matches nothing.
        $reclaimed = Capsule::table(self::PAYMENTS_TABLE)
            ->where('id', (int) $id)
            ->where('state', self::STATE_CREDITING)
            ->where('updated_at', '<', gmdate('Y-m-d H:i:s', time() - self::CREDITING_STALE_SECONDS))
            ->update(['state' => self::STATE_CREDITING, 'updated_at' => $now]);

        return $reclaimed === 1;
    }

    /**
     * @param int    $id
     * @param string $paymentIntentId
     * @param string $eventId
     * @param string $via webhook|return|reconcile
     */
    public function markPaid($id, $paymentIntentId, $eventId, $via)
    {
        $now = gmdate('Y-m-d H:i:s');
        Capsule::table(self::PAYMENTS_TABLE)
            ->where('id', (int) $id)
            ->update([
                'payment_intent_id' => (string) $paymentIntentId,
                'event_id' => (string) $eventId,
                'state' => self::STATE_PAID,
                'credited_via' => (string) $via,
                'last_error' => null,
                'credited_at' => $now,
                'updated_at' => $now,
            ]);
    }

    /**
     * Release a claim so a later Stripe retry or reconciliation can try again.
     *
     * @param int    $id
     * @param string $error
     */
    public function release($id, $error = '')
    {
        Capsule::table(self::PAYMENTS_TABLE)
            ->where('id', (int) $id)
            ->where('state', self::STATE_CREDITING)
            ->update([
                'state' => self::STATE_PENDING,
                'last_error' => $error !== '' ? substr($error, 0, 2000) : null,
                'updated_at' => gmdate('Y-m-d H:i:s'),
            ]);
    }

    /**
     * @param int    $id
     * @param string $state
     * @param string $error
     */
    public function markState($id, $state, $error = '')
    {
        Capsule::table(self::PAYMENTS_TABLE)
            ->where('id', (int) $id)
            ->whereNotIn('state', [self::STATE_PAID])
            ->update([
                'state' => (string) $state,
                'last_error' => $error !== '' ? substr($error, 0, 2000) : null,
                'updated_at' => gmdate('Y-m-d H:i:s'),
            ]);
    }

    /**
     * @param string $paymentIntentId
     * @param string $refundId
     * @param string $refundState
     */
    public static function recordRefund($paymentIntentId, $refundId, $refundState)
    {
        if (!self::isReady() || (string) $paymentIntentId === '') {
            return;
        }

        Capsule::table(self::PAYMENTS_TABLE)
            ->where('payment_intent_id', (string) $paymentIntentId)
            ->update([
                'refund_id' => (string) $refundId,
                'refund_state' => (string) $refundState,
                'updated_at' => gmdate('Y-m-d H:i:s'),
            ]);
    }

    /**
     * Payments that left Checkout without a confirmed outcome.
     *
     * @param string $mode
     * @param int    $limit
     * @return array
     */
    public static function unresolved($mode, $limit = 50)
    {
        if (!self::isReady()) {
            return [];
        }

        return Capsule::table(self::PAYMENTS_TABLE)
            ->where('mode', $mode)
            ->whereIn('state', [self::STATE_CREATED, self::STATE_PENDING, self::STATE_CREDITING, self::STATE_FAILED])
            ->whereNotNull('checkout_session_id')
            ->orderBy('id', 'asc')
            ->limit(max(1, min(200, (int) $limit)))
            ->get()
            ->all();
    }

    /** @return array<string,int> Count of payments by state */
    public static function stateCounts()
    {
        if (!self::isReady()) {
            return [];
        }

        $counts = [];
        $rows = Capsule::table(self::PAYMENTS_TABLE)
            ->selectRaw('state, COUNT(*) AS total')
            ->groupBy('state')
            ->get();
        foreach ($rows as $row) {
            $counts[(string) $row->state] = (int) $row->total;
        }

        return $counts;
    }

    /**
     * @param int $hours
     * @return int Payments stuck without an outcome for longer than $hours
     */
    public static function stalledCount($hours = 24)
    {
        if (!self::isReady()) {
            return 0;
        }

        return (int) Capsule::table(self::PAYMENTS_TABLE)
            ->whereIn('state', [self::STATE_PENDING, self::STATE_CREDITING, self::STATE_FAILED])
            ->where('created_at', '<', gmdate('Y-m-d H:i:s', time() - (int) $hours * 3600))
            ->count();
    }

    /** @return int Refunds Stripe has not finished processing */
    public static function pendingRefundCount()
    {
        if (!self::isReady()) {
            return 0;
        }

        return (int) Capsule::table(self::PAYMENTS_TABLE)
            ->where('refund_state', 'pending')
            ->count();
    }

    /**
     * @param int $limit
     * @return array
     */
    public static function recent($limit = 50)
    {
        if (!self::isReady()) {
            return [];
        }

        return Capsule::table(self::PAYMENTS_TABLE)
            ->orderBy('id', 'desc')
            ->limit(max(1, min(500, (int) $limit)))
            ->get()
            ->all();
    }

    /**
     * @param string $source
     * @return array{data:array,fetched_at:int}|null
     */
    public static function cachedRates($source)
    {
        if (!self::isReady()) {
            return null;
        }

        $row = Capsule::table(self::RATES_TABLE)->where('source', (string) $source)->first();
        if (!$row) {
            return null;
        }

        $data = json_decode((string) $row->payload, true);
        if (!is_array($data) || !$data) {
            return null;
        }

        return ['data' => $data, 'fetched_at' => (int) strtotime((string) $row->fetched_at . ' UTC')];
    }

    /**
     * @param string $source
     * @param array  $data
     */
    public static function storeRates($source, array $data)
    {
        if (!self::isReady() || !$data) {
            return;
        }

        $row = [
            'source' => (string) $source,
            'payload' => json_encode($data),
            'fetched_at' => gmdate('Y-m-d H:i:s'),
        ];

        $exists = Capsule::table(self::RATES_TABLE)->where('source', (string) $source)->exists();
        if ($exists) {
            Capsule::table(self::RATES_TABLE)->where('source', (string) $source)->update($row);
        } else {
            Capsule::table(self::RATES_TABLE)->insert($row);
        }
    }

    /** @return array<string,int> Rate source => age in seconds */
    public static function rateCacheAges()
    {
        if (!self::isReady()) {
            return [];
        }

        $ages = [];
        foreach (Capsule::table(self::RATES_TABLE)->get() as $row) {
            $ages[(string) $row->source] = time() - (int) strtotime((string) $row->fetched_at . ' UTC');
        }

        return $ages;
    }
}
