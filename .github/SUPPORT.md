# Support

Maintained by [mehedims.com](https://mehedims.com) &middot; [hello@mehedims.com](mailto:hello@mehedims.com)

This is free software maintained in spare time. There is no SLA and no
guaranteed response time.

## Try these first

1. **Run the health check.** Addons, NovaStripe Checkout. It names most problems outright: a missing key, a key that does not match the mode, a webhook endpoint that is not subscribed to the right events, an out-of-sync database.
2. **Read the Logs tab.** The module records what it did and why, including rejected webhooks and refused payments.
3. **A payment that was taken but not credited?** Click **Reconcile Payments Now**. It re-checks every unconfirmed payment against Stripe and credits anything that succeeded.
4. **Check the [README](https://github.com/asma019/Stripe-Checkout-For-WHMCS#readme).** It documents every setting, the webhook events, sandbox testing, going live, refunds and troubleshooting.

## Then open an issue

Use **Addons, NovaStripe Checkout, Report Issue**. It generates a diagnostics
block and opens a prefilled issue form. The diagnostics are built from an
allowlist and contain no site URL, key, customer detail, invoice number or
amount.

- [Payment taken but invoice not marked paid](https://github.com/asma019/Stripe-Checkout-For-WHMCS/issues/new?template=payment_not_credited.yml)
- [Bug report](https://github.com/asma019/Stripe-Checkout-For-WHMCS/issues/new?template=bug_report.yml)
- [Feature request](https://github.com/asma019/Stripe-Checkout-For-WHMCS/issues/new?template=feature_request.yml)
- [Question](https://github.com/asma019/Stripe-Checkout-For-WHMCS/issues/new?template=question.yml)

Issues are public. Never paste Stripe keys, webhook signing secrets, customer
details or your site URL.

## Security

Do not use the issue tracker. See [SECURITY.md](../SECURITY.md).

## Not supported

- WHMCS itself, your server, or your Stripe account configuration
- Custom modifications to the module
- Versions older than the latest release
