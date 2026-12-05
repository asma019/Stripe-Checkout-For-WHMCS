<?php
/**
 * NovaStripe Checkout for WHMCS
 *
 * Catch-up pass over payments that left Checkout without a confirmed
 * outcome. Webhooks and the return page normally credit an invoice within
 * seconds; this exists for the cases they cannot cover, such as a webhook
 * endpoint that was misconfigured while payments were being taken, or a
 * customer who closed the browser on a delayed payment method.
 *
 * It runs from the WHMCS cron and from a button in the admin area, and it
 * credits through PaymentProcessor, so the same single-shot guarantees apply.
 *
 * Maintained by mehedims.com | https://mehedims.com
 * Source: https://github.com/asma019/Stripe-Checkout-For-WHMCS
 * Contact: hello@mehedims.com
 * @license MIT
 */

namespace NovaStripeCheckout;

class Reconciler
{
    /** @var Config */
    private $config;

    public function __construct(Config $config)
    {
        $this->config = $config;
    }

    /**
     * @param int $limit Maximum payments to inspect in one pass
     * @return array{checked:int,credited:int,expired:int,pending:int,errors:string[],invoices:int[]}
     */
    public function run($limit = 50)
    {
        $report = ['checked' => 0, 'credited' => 0, 'expired' => 0, 'pending' => 0, 'errors' => [], 'invoices' => []];

        if (!$this->config->isActivated() || !PaymentStore::isReady()) {
            $report['errors'][] = 'The gateway is not activated or its storage is not ready.';

            return $report;
        }

        try {
            $this->config->assertUsable();
        } catch (\Throwable $e) {
            $report['errors'][] = $e->getMessage();

            return $report;
        }

        $gateway = new StripeGateway($this->config);
        $processor = new PaymentProcessor($this->config);

        foreach (PaymentStore::unresolved($this->config->mode(), $limit) as $payment) {
            $report['checked']++;

            try {
                $session = $gateway->retrieveSession((string) $payment->checkout_session_id);
            } catch (\Throwable $e) {
                $report['errors'][] = 'Session ' . $payment->checkout_session_id . ': ' . $e->getMessage();
                continue;
            }

            try {
                $result = $processor->creditFromSession($session, '', 'reconcile');
            } catch (\Throwable $e) {
                $report['errors'][] = 'Invoice ' . (int) $payment->invoice_id . ': ' . $e->getMessage();
                continue;
            }

            switch ($result['outcome']) {
                case PaymentProcessor::CREDITED:
                    $report['credited']++;
                    $report['invoices'][] = (int) $payment->invoice_id;
                    break;
                case PaymentProcessor::EXPIRED:
                    $report['expired']++;
                    break;
                case PaymentProcessor::AWAITING_PAYMENT:
                case PaymentProcessor::RETRY:
                case PaymentProcessor::IN_PROGRESS:
                    $report['pending']++;
                    break;
                case PaymentProcessor::REJECTED:
                    $report['errors'][] = 'Invoice ' . (int) $payment->invoice_id . ': ' . $result['message'];
                    break;
            }
        }

        Meta::touch(Meta::LAST_RECONCILE);

        if ($report['credited'] > 0 || $report['errors']) {
            Logger::module($this->config, 'Reconciliation', ['mode' => $this->config->mode(), 'limit' => $limit], $report);
            Logger::event(
                $this->config,
                $report['errors'] ? ModuleLog::WARNING : ModuleLog::INFO,
                'reconcile.run',
                sprintf(
                    'Reconciliation checked %d payment(s): %d credited, %d pending, %d expired.',
                    $report['checked'],
                    $report['credited'],
                    $report['pending'],
                    $report['expired']
                ),
                [
                    'invoices_credited' => implode(', ', $report['invoices']),
                    'errors' => implode(' | ', array_slice($report['errors'], 0, 5)),
                ]
            );
        } elseif ($report['checked'] > 0) {
            Logger::event($this->config, ModuleLog::DEBUG, 'reconcile.run', sprintf('Reconciliation checked %d payment(s), nothing to credit.', $report['checked']));
        }

        return $report;
    }
}
