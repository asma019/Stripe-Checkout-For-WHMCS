<?php
/**
 * NovaStripe Checkout for WHMCS
 *
 * Authoritative read of what an invoice currently owes.
 *
 * The amount charged on Stripe always comes from here, never from the
 * payment form, so an invoice that was adjusted, part-paid or credited after
 * its payment page was rendered can never be charged at the old price.
 *
 * Maintained by mehedims.com | https://mehedims.com
 * Source: https://github.com/asma019/Stripe-Checkout-For-WHMCS
 * Contact: hello@mehedims.com
 * @license MIT
 */

namespace NovaStripeCheckout;

use WHMCS\Database\Capsule;

class Invoice
{
    /**
     * @param int $invoiceId
     * @return array{found:bool,status:string,settled:bool,payable:bool,amount:string,currency:string,client_id:int,email:string}
     */
    /**
     * WHMCS invoice statuses that still carry a collectable balance. An
     * overdue invoice moved to Collections, or one waiting on a slow payment
     * method, must stay payable.
     */
    const PAYABLE_STATUSES = ['Unpaid', 'Payment Pending', 'Collections'];

    public static function snapshot($invoiceId)
    {
        $empty = [
            'found' => false,
            'status' => '',
            'settled' => false,
            'payable' => false,
            'amount' => '0.00',
            'currency' => '',
            'client_id' => 0,
            'email' => '',
        ];

        $invoiceId = (int) $invoiceId;
        if ($invoiceId <= 0) {
            return $empty;
        }

        $invoice = Capsule::table('tblinvoices')->where('id', $invoiceId)->first();
        if (!$invoice) {
            return $empty;
        }

        // WHMCS derives an invoice balance the same way: the invoice total,
        // less any credit applied, less the net of recorded transactions.
        // Both sums come from one aggregate so this stays a single query.
        $totals = Capsule::table('tblaccounts')
            ->where('invoiceid', $invoiceId)
            ->selectRaw('COALESCE(SUM(amountin), 0) AS paid_in, COALESCE(SUM(amountout), 0) AS paid_out')
            ->first();
        $paid = (float) ($totals->paid_in ?? 0) - (float) ($totals->paid_out ?? 0);
        $balance = round((float) $invoice->total - (float) $invoice->credit - $paid, 2);

        $currency = strtoupper((string) Capsule::table('tblcurrencies')
            ->where('id', (int) $invoice->currency)
            ->value('code'));

        $clientId = (int) $invoice->userid;
        $email = '';
        if ($clientId > 0) {
            $email = (string) Capsule::table('tblclients')->where('id', $clientId)->value('email');
        }

        return [
            'found' => true,
            'status' => (string) $invoice->status,
            'settled' => $balance <= 0,
            'payable' => in_array((string) $invoice->status, self::PAYABLE_STATUSES, true)
                && $balance > 0
                && $currency !== '',
            'amount' => number_format(max(0, $balance), 2, '.', ''),
            'currency' => $currency,
            'client_id' => $clientId,
            'email' => $email,
        ];
    }

    /**
     * Confirm the signed-in client owns the invoice. Returns true when no
     * client session is present, because an invoice can legitimately be paid
     * from an emailed link without logging in; the HMAC on the payment form
     * is what proves the request came from this module in that case.
     *
     * @param int $clientId
     * @return bool
     */
    public static function sessionMayPay($clientId)
    {
        $sessionClient = 0;
        if (isset($_SESSION['uid'])) {
            $sessionClient = (int) $_SESSION['uid'];
        }
        if ($sessionClient <= 0) {
            return true;
        }

        return $sessionClient === (int) $clientId;
    }
}
