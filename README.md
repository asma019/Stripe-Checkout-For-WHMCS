# NovaStripe Checkout for WHMCS

A production-ready WHMCS payment gateway that collects payments on the Stripe-hosted Checkout page and marks the invoice paid automatically.

Clicking **Pay Now** on an invoice sends the customer to Stripe Checkout with every payment method your Stripe account has enabled: cards, Apple Pay and Google Pay, PayPal, bank debits, and local methods. The moment the payment succeeds the invoice is marked paid, first from the Stripe return, then from the signed webhook, and finally from a cron reconciliation pass, so one missed delivery never leaves a paid invoice sitting open.

Built and maintained by [mehedims.com](https://mehedims.com) &middot; [hello@mehedims.com](mailto:hello@mehedims.com)

> **No warranty.** This module is provided free of charge, "as is", without warranty or guarantee of any kind. You run it on your own system, at your own risk, and you are responsible for testing it in sandbox mode before accepting real payments and for the correctness of your own billing. The author accepts no liability for lost, duplicated, mis-charged or unreconciled payments, for chargebacks or Stripe fees, or for any other direct or indirect loss arising from its use. See [LICENSE](LICENSE).

---

## Contents

- [Features](#features)
- [Requirements](#requirements)
- [Installation](#installation)
- [Stripe webhook setup](#stripe-webhook-setup)
- [Settings reference](#settings-reference)
- [Admin area: health check, logs and database](#admin-area-health-check-logs-and-database)
- [Activity log](#activity-log)
- [Reporting a problem](#reporting-a-problem)
- [Updates](#updates)
- [Testing in sandbox mode](#testing-in-sandbox-mode)
- [Going live](#going-live)
- [How a payment is credited](#how-a-payment-is-credited)
- [Refunds](#refunds)
- [Currency conversion](#currency-conversion)
- [Troubleshooting](#troubleshooting)
- [Security notes](#security-notes)
- [Known limitations](#known-limitations)
- [Support](#support)
- [License](#license)

---

## Features

**Payments**

- Stripe-hosted Checkout page, so card data never touches your server and PCI scope stays minimal.
- Every payment method enabled in your Stripe Dashboard, or an explicit allow-list you control.
- Delayed methods such as bank debits and vouchers are supported and credited when they settle.
- Correct handling of zero-decimal currencies (JPY, KRW and similar), with Stripe minimum and maximum validation.

**Automatic invoice payment**

- Invoices are marked paid through three independent paths: the Stripe return, the signed webhook, and a cron reconciliation pass.
- An atomic database claim makes crediting single-shot, so duplicate, out-of-order or concurrent deliveries can never double-credit an invoice.
- The amount credited always comes from the terms recorded when the Checkout Session was created, never from anything the browser or Stripe metadata supplied.

**Sandbox mode**

- Separate live and test key pairs with a single switch.
- The module refuses to run if a key does not match the active mode.
- A test-mode Stripe event can never credit an invoice while the gateway is live, and a live event can never credit while it is in sandbox.
- One callback URL serves both Stripe webhook endpoints.

**Admin dashboard widget**

- The WHMCS admin home page shows the version and any available update, the Stripe mode, health totals, payment counts, pending refunds and recent errors, with links into each tab.
- It makes no Stripe calls and is cached, so it does not slow the dashboard down.

**Admin health check**

- Checks PHP version and extensions, the Stripe SDK, database sync, gateway state and mode, the key pair and whether it matches the mode, the webhook signing secret, live Stripe connectivity, whether a Stripe webhook endpoint for your site exists with the required events subscribed, the exchange-rate source, payment counts, payments left unresolved, and refunds Stripe has not settled.
- One-click **Create / Repair Database** and **Reconcile Payments Now**.

**Self-healing database**

- The gateway settings page reports when its tables are out of sync, an admin banner warns while they are, and payments stay disabled until the problem is fixed.
- Repair only adds missing tables and columns. It never deletes or rewrites payment data, so it is safe to re-run.

**Activity log**

- The module keeps its own readable timeline of what the gateway did and why, separate from the WHMCS gateway and module logs.
- Filter by severity, event or invoice, and click straight through to the invoice.
- You choose how many entries to keep, from 100 to 10,000, with 500 as the default. Anything older is deleted automatically, so the table can never grow without bound.
- You choose the detail level: errors only, warnings and errors, normal activity, or everything.
- Stripe keys are stripped from entries before they are stored, so the log is safe to read and to paste into a bug report.

**Reporting a problem**

- A **Report Issue** tab gathers a diagnostics report about your installation and opens a prefilled GitHub issue form.
- The report is built from an allowlist and then scrubbed, so it carries no site address, key, customer detail, invoice number or amount. You see the exact text before anything is sent.

**Updates**

- Checks the project's GitHub releases and shows a notice on the admin home page, in the gateway settings, on the addon tabs, and in the health check.
- Lists recent releases with their notes, and marks which one you are running.
- Optional one-click install, off by default, with archive verification, a backup, and automatic rollback if anything fails.

**Payment audit trail**

- Every attempt records the invoice terms, the amount charged, the exchange rate and its source, the Stripe session and PaymentIntent, the refund state, and how the payment was credited.
- Card details and Stripe keys are never stored or displayed.

**Refunds**

- Partial refunds with configurable fixed and percentage fees, refunded in proportion to the captured charge.
- Refunds Stripe has not settled yet are flagged in the health check instead of being silently reported as final.

**Administrator controls**

Payment methods, Checkout language, Checkout expiry, billing address and phone collection, Stripe promotion codes, customer email pre-fill, statement descriptor, refund fees, currency conversion policy, rate cache lifetime, implausible-rate rejection threshold, fixed exchange rate, immediate crediting, and cron reconciliation.

---

## What gets installed

NovaStripe ships as **two WHMCS modules, and both must be active**:

| Module | Where | What it does |
| --- | --- | --- |
| **NovaStripe Checkout** | System Settings, Payment Gateways | The payment gateway. Renders the Pay button, creates the Stripe Checkout Session, receives the webhook, and processes refunds. |
| **NovaStripe Checkout Admin** | Setup, Addon Modules | The companion addon. Creates and repairs the database tables, provides the health check and the payment audit trail, and runs the cron job that reconciles payments a webhook missed. |

Seeing two entries when you search the WHMCS module list is expected. Activate the addon first, because it creates the database tables the gateway needs.

## Requirements

| Requirement | Notes |
| --- | --- |
| WHMCS | 8.0 or later |
| PHP | 7.4 or later |
| PHP extensions | `curl` and `json` |
| Stripe PHP SDK | Bundled with WHMCS. If your install lacks it, run `composer install` inside `modules/gateways/novastripe_checkout/` |
| HTTPS | Required: Stripe will not deliver webhooks to a plain HTTP endpoint |
| Stripe account | With Checkout enabled, which is the default |

A WHMCS cron job is needed for the reconciliation safety net. Most installations already have one.

---

## Installation

**1. Upload the files**

Download the latest release from [Releases](https://github.com/asma019/Stripe-Checkout-For-WHMCS/releases) and merge its `modules/` directory into your WHMCS root. You should end up with:

```
modules/gateways/novastripe_checkout.php
modules/gateways/callback/novastripe_checkout.php
modules/gateways/novastripe_checkout/
modules/addons/novastripe_checkout_admin/
```

**2. Activate the addon**

Go to **Setup → Addon Modules**, find **NovaStripe Checkout**, and click **Activate**. This creates the module's database tables.

Then click **Configure** and tick only the administrator roles that should see payment data.

> The addon is required, not optional. It creates the database tables, carries the health check, and runs the cron hook that reconciles missed payments. The gateway refuses to take payments until its tables exist.

**3. Activate the gateway**

Go to **System Settings → Payment Gateways → All Payment Gateways**, choose **NovaStripe Checkout**, then open **Manage Existing Gateways**.

**4. Enter your Stripe keys**

Leave **Sandbox Mode** on for now and paste your test keys from the [Stripe Dashboard](https://dashboard.stripe.com/test/apikeys):

- **Sandbox Secret Key** — your `sk_test_...` key
- **Sandbox Webhook Signing Secret** — filled in at step 5

Set **Presentment Currency** to the currency you want Stripe to charge in, then save.

**5. Add the Stripe webhook**

See [Stripe webhook setup](#stripe-webhook-setup) below, then come back and paste the signing secret.

**6. Run the health check**

Go to **Addons → NovaStripe Checkout** and work through anything that is not green. You are ready once there are no failures.

---

## Stripe webhook setup

In the [Stripe Dashboard](https://dashboard.stripe.com/webhooks), click **Add endpoint** and use this URL:

```
https://your-domain.com/modules/gateways/callback/novastripe_checkout.php
```

Subscribe to these two events, which are required:

```
checkout.session.completed
checkout.session.async_payment_succeeded
```

Also subscribe to these, which improve logging and reconciliation:

```
checkout.session.async_payment_failed
checkout.session.expired
charge.refunded
refund.updated
```

Copy the endpoint's **Signing secret** (`whsec_...`) into the matching field in the gateway settings.

Create the endpoint **twice**: once in Stripe test mode and once in live mode. Paste each signing secret into its own field. Both endpoints can use the same URL, because the module verifies against either secret and then checks that the event's mode matches the gateway's mode.

The health check verifies that an endpoint for your site exists, is enabled, and has the required events subscribed.

---

## Settings reference

All of these live in **System Settings → Payment Gateways → Manage Existing Gateways → NovaStripe Checkout**. The addon's Health Check tab has a **Gateway Settings** button that takes you straight there.

### Mode and credentials

| Setting | Description |
| --- | --- |
| **Sandbox Mode** | Use Stripe test keys. Turn this off for production. Nothing can cross between sandbox and live. |
| **Live Secret Key** | Your `sk_live_...` key. Used when Sandbox Mode is off. |
| **Live Webhook Signing Secret** | The `whsec_...` of your live webhook endpoint. |
| **Sandbox Secret Key** | Your `sk_test_...` key. Used when Sandbox Mode is on. |
| **Sandbox Webhook Signing Secret** | The `whsec_...` of your test-mode webhook endpoint. |

Keys are stored encrypted by WHMCS and are redacted from every log entry.

### Currency

| Setting | Description |
| --- | --- |
| **Presentment Currency** | The currency Stripe charges in. It must be supported by your Stripe account. |
| **Allow Currency Conversion** | Required when an invoice currency differs from the presentment currency. Leave off to accept same-currency invoices only, which is the safest setting. |
| **Exchange-Rate Source** | Which [community rate table](https://github.com/DyAxy/NewExchangeRatesTable/tree/main/data) to use: Neutrino, Wise, Visa, UnionPay or Coinbase. |
| **Rate Cache Lifetime** | How long a fetched table is reused before refreshing. 15 minutes to 24 hours. |
| **Reject Rate Moves Above** | Percent. A refreshed rate that jumps further than this keeps the cached value instead, which protects you from bad upstream data. Set `0` to disable. |
| **Fixed Exchange Rate** | Optional multiplier from invoice currency to presentment currency. When set, no remote rate source is used at all. |

### Automation

| Setting | Description |
| --- | --- |
| **Mark Invoices Paid Immediately** | Confirms the payment with the Stripe API and credits the invoice the moment the customer returns, instead of waiting for the webhook. Recommended. |
| **Reconcile On Cron** | Re-checks unconfirmed payments on every WHMCS cron run, so a missed webhook still marks the invoice paid. Requires the NovaStripe Checkout addon to be active, which the health check verifies. Recommended. |

### Checkout experience

| Setting | Description |
| --- | --- |
| **Payment Method Control** | Use your Stripe Dashboard settings, which is recommended, or restrict to an explicit list. |
| **Allowed Payment Methods** | Used only in restricted mode. Comma separated, for example `card, paypal, ideal, sepa_debit`. Unknown values are ignored. |
| **Checkout Expiry** | How long the Stripe Checkout page stays valid. 30 minutes to 24 hours. |
| **Checkout Language** | The Stripe Checkout locale, or the customer's browser default. |
| **Billing Address** | Collect only when required, or always. |
| **Collect Phone Number** | Ask for a phone number on the Checkout page. |
| **Allow Stripe Promotion Codes** | Lets customers enter a Stripe promotion code. Read the note in [Known limitations](#known-limitations) first. |
| **Pre-fill Customer Email** | Pre-fills Checkout with the client's email address. |
| **Statement Descriptor** | Optional override of your account default, for example `Invoice #{invoice}`. 5 to 22 ASCII characters including at least one letter. Newer Stripe accounts reject this for card payments, so test with a test card before relying on it. |

### Logging

| Setting | Description |
| --- | --- |
| **Activity Log Detail** | What the module records: errors only, warnings and errors, normal activity (recommended), or everything including ignored events. |
| **Activity Log Entries To Keep** | 100 to 10,000, default 500. Once exceeded, the oldest entries are deleted automatically. |

### Updates

| Setting | Description |
| --- | --- |
| **Check For Updates** | Check GitHub releases and show a notice when a newer version is published. On by default. |
| **Update Check Interval** | How long a check result is reused: hourly to weekly, default every 12 hours. |
| **Allow One-Click Update** | Lets an administrator install a release from the addon page. **Off by default**, because it overwrites live payment files. Read [Updates](#updates) before enabling it. |
| **Offer Pre-releases** | Treat pre-release versions as available updates. Leave off on a production billing system. |

### Refunds

| Setting | Description |
| --- | --- |
| **Fixed Refund Fee** | Withheld from each refund, in the invoice currency. |
| **Percentage Refund Fee** | Withheld from each refund, in percent. |

---

## Admin area: health check, logs and database

Open **Addons → NovaStripe Checkout**. It has five tabs: **Health Check**, **Payments**, **Logs**, **Updates** and **Report Issue**.

### Health Check tab

Each row is a pass, a warning, or a failure, grouped into Environment, Database, Configuration, Endpoints, Stripe API, Exchange rates, Payments, Logging, and Updates. A warning is informational, such as sandbox mode being on. A failure means payments will not work correctly and is worth fixing before you take money.

Two actions are available:

- **Create / Repair Database** — creates any missing table or column. It never deletes payment data, so it is safe to run at any time, including after an update.
- **Reconcile Payments Now** — re-checks every unconfirmed payment against Stripe and credits any that succeeded. Use this if you discover a webhook was misconfigured while customers were paying.

### Payments tab

The most recent payment records: invoice, mode, state, invoice amount, amount charged, exchange rate and source, PaymentIntent, how it was credited, and any error. States are `created`, `pending`, `crediting`, `paid`, `failed` and `expired`.

### Database out of sync

If the tables are missing or incomplete you will see it in three places: the gateway settings page, a banner on the admin home page, and the health check. Payments stay disabled until you run **Create / Repair Database**.

The module owns four tables, all prefixed `mod_novastripe_checkout_`: `payments`, `rates`, `log` and `meta`. It never alters a WHMCS table.

---

## Activity log

The **Logs** tab is the module's own timeline. It answers "what happened to this payment, and why", which neither the WHMCS gateway log nor the module log does on its own.

Recorded events include:

| Event | Meaning |
| --- | --- |
| `payment.started` | Checkout was opened, with the amount, currency, rate and rate source |
| `payment.credited` | The invoice was marked paid, and by which path |
| `payment.expired` | Checkout expired before the customer paid |
| `payment.failed` | A delayed payment failed at Stripe |
| `payment.mode_mismatch` | An event from the other Stripe mode was discarded |
| `payment.unknown_session` | A payment with no matching record was refused |
| `payment.amount_mismatch` | A payment whose amount did not match the record was refused |
| `payment.credit_failed` | Crediting failed and will be retried |
| `webhook.bad_signature` | A webhook signature matched no configured secret, usually a wrong signing secret |
| `webhook.ignored` | A Checkout Session from another integration was ignored |
| `refund.created`, `refund.notice`, `refund.failed` | Refund activity |
| `rate.stale_cache`, `rate.rejected` | The exchange rate source was unreachable, or returned an implausible rate |
| `reconcile.run` | A reconciliation pass and what it credited |
| `update.available`, `update.applied`, `update.failed` | Update activity |

Filter by severity (a level means "this and worse"), by event, or by invoice ID.

**Retention.** Set **Activity Log Entries To Keep** in the gateway settings; the default is 500. Pruning is automatic: it runs on a fraction of writes and again on every cron run, deleting by row id, so the table stays at the limit without a counting query on every write. **Trim To Retention Limit** forces it now, and **Clear All Logs** empties the table.

**Secrets.** Keys are removed before an entry is stored, including a key quoted back inside a Stripe error message.

---

## Reporting a problem

The **Report Issue** tab does the tedious part of a bug report for you.

It collects a diagnostics report about this installation: the module, WHMCS, PHP and database versions, which PHP extensions are present, the Stripe mode, every setting that is a switch, a number or a choice, whether the database is in sync, payment counts by state, log counts by level, which health checks fail or warn, and which problem events appear in the log.

Then it opens a prefilled GitHub issue form with that report and your versions already filled in, in a new tab, so you can review and edit before submitting.

### What it will not send

The report is assembled from a fixed list of named values, so nothing can reach it unless it is on that list. It is then scrubbed a second time for anything shaped like a URL, hostname, email address, IP address or credential. It never contains:

- your site address, or the callback and return URLs
- Stripe secret keys, webhook signing secrets or account identifiers
- client names, email addresses, invoice numbers or payment amounts
- Stripe session, PaymentIntent or refund identifiers
- server paths or IP addresses

The full text is shown in the tab before you send it, and there is a copy button if you would rather paste it yourself.

**Security problems do not belong in a public issue.** Use a [private advisory](https://github.com/asma019/Stripe-Checkout-For-WHMCS/security/advisories/new) or email [hello@mehedims.com](mailto:hello@mehedims.com). See [SECURITY.md](SECURITY.md).

---

## Updates

The module checks [GitHub Releases](https://github.com/asma019/Stripe-Checkout-For-WHMCS/releases) on the interval you choose and surfaces a new version in four places: the admin home page, the gateway settings page, the addon tabs, and the health check. The check is cached and refreshed by the WHMCS cron, so no admin page ever waits on GitHub.

The **Updates** tab shows the installed version, the latest release, and a changelog of recent releases with the installed one marked.

### Installing an update

**By hand, which is the default.** Download the release and upload its `modules/` directory over your existing one, then open the addon page and run **Verify / Repair Database** followed by the health check.

**One click.** Turn it on first, because it is off by default:

1. Open **System Settings → Payment Gateways → Manage Existing Gateways → NovaStripe Checkout**
2. Tick **Allow One-Click Update** and press **Save Changes**
3. Go back to **Addons → NovaStripe Checkout → Updates**, where the install button will now appear

It is off by default on purpose: it overwrites live payment code. When you use it, the module:

- refuses unless an administrator posts the request with the WHMCS admin token,
- refuses unless the archive URL belongs to this project's GitHub repository, over HTTPS, including after redirects,
- refuses an archive that does not contain this module's files,
- writes only the module's own files and rejects any archive entry that points outside them,
- backs up the current files to `modules/addons/novastripe_checkout_admin/backups/<timestamp>/` first, keeps the newest three backups, and restores them if any step fails,
- repairs the database afterwards and logs every step.

Do not run it while customers are paying, and take your own backup of a production system first. If your module directories are not writable, which is a reasonable hardening choice, the health check says so and you should update by hand.

---

## Testing in sandbox mode

1. Turn **Sandbox Mode** on, enter your `sk_test_...` key and your test webhook signing secret, and save.
2. Run the health check until there are no failures.
3. Create a test invoice for a client and open it in the client area.
4. Pay it with Stripe's test card:

   ```
   Card number  4242 4242 4242 4242
   Expiry       any future date
   CVC          any 3 digits
   Postcode     any value
   ```

5. Confirm the invoice flips to **Paid** as soon as you return, and that a `paid` record appears on the Payments tab.
6. Try a partial refund from the invoice in the admin area and confirm it appears in Stripe.
7. Optionally use card `4000 0000 0000 0002` to confirm a declined payment leaves the invoice unpaid.

---

## Going live

1. Turn **Sandbox Mode** off.
2. Enter your **Live Secret Key** and **Live Webhook Signing Secret**.
3. Save, then re-run the health check. It must show no failures, and the mode rows should report live.
4. Take one small real payment and confirm the invoice is marked paid.
5. Keep an eye on the Payments tab and **Billing → Gateway Log** for the first few days.

Rotate your test keys afterwards if you shared them with anyone during setup.

---

## How a payment is credited

1. The invoice page renders a signed Pay button. No Stripe or exchange-rate call happens while a customer is simply viewing an invoice, so invoice pages stay fast.
2. `pay.php` verifies the signature, re-reads the invoice balance and currency from WHMCS, stores a payment record with a single-use token, creates the Checkout Session, and redirects to Stripe.
3. Stripe collects the payment and returns the customer to `return.php`, which reads the session back from the Stripe API and credits the invoice.
4. The webhook arrives and credits the invoice if the return did not.
5. The WHMCS cron reconciles anything still unresolved, including delayed payment methods that settle hours later. This step runs from the addon's hook, so keep the addon active.

An invoice is credited only when the signed Stripe event matches a Checkout Session this module created, for the amount and currency stored alongside it. Only one of those paths can win the claim, so the invoice is never credited twice.

Because the balance is re-read at payment time, an invoice that was adjusted, part-paid or credited after its payment page was rendered can never be charged at the old price.

---

## Refunds

Refund from WHMCS, not from the Stripe Dashboard, so both systems stay aligned.

Open the invoice in the admin area, choose **Refund**, and enter the amount. The fixed and percentage fees are withheld from that amount and the remainder is refunded on Stripe in proportion to the captured charge, which keeps partial refunds correct even on converted payments.

For example, with a 10.00 fixed fee and a 10% fee, refunding 110.00 withholds 19.09 and returns 90.91 to the customer.

If Stripe reports the refund as pending, it is recorded and flagged under **Refunds awaiting settlement** in the health check until Stripe confirms it.

---

## Currency conversion

If every invoice is already in your presentment currency, leave **Allow Currency Conversion** off. Nothing is fetched and nothing can go wrong.

If you do need conversion, the module fetches a community rate table, caches it in its own database table, and reuses it for the configured lifetime. A refreshed rate that moves further than your threshold is rejected in favour of the cached value, and a malformed table is refused outright. If the source is unreachable, a cached table up to 24 hours old still carries payments; beyond that, conversion fails closed rather than guessing. Every payment record stores the exact rate and source used, so a charge can always be explained.

For full control, set a **Fixed Exchange Rate** and review it on your own schedule.

---

## Troubleshooting

**The invoice is not marked paid**

1. Open **Addons → NovaStripe Checkout** and check the Payments tab for the payment's state and any error.
2. Click **Reconcile Payments Now**. This credits anything Stripe has already collected.
3. Run the health check and look at the **Webhook endpoint** row.
4. In Stripe, open the webhook endpoint and check recent deliveries for non-200 responses.

**Stripe reports "Invalid signature"**

The signing secret does not match the endpoint, or you pasted the live secret into the sandbox field. Copy it again from the endpoint you actually created. The Logs tab records this as `webhook.bad_signature`.

**The update check says the rate limit was reached**

GitHub limits unauthenticated requests per IP address. The module caches results and retries on its own, so this clears itself. Increase **Update Check Interval** if you see it often.

**Stripe reports 503 "Module Not Activated"**

The gateway is not active under **System Settings → Payment Gateways**.

**The Pay button shows a warning instead**

The health check will name the reason: a missing key, a key that does not match the mode, a missing webhook secret, an unsupported currency, or an out-of-sync database.

**"That payment link is no longer valid"**

The invoice page was rendered before the keys or the mode changed. Reload the invoice.

**Where to look**

- **Addons → NovaStripe Checkout → Logs** — the module's own timeline, which is usually the fastest answer.
- **Billing → Gateway Log** — crediting, rejected events, failed and pending refunds.
- **Configuration → System Logs → Module Log**, with debug logging enabled — a summary of every Stripe API call, with all configured keys redacted.
- **Addons → NovaStripe Checkout** — health check and payment audit trail.

---

## Security notes

- Card data is entered on Stripe's own page and never reaches your server.
- Stripe keys are stored encrypted by WHMCS and redacted from every log entry, including the key pair for the mode you are not using.
- Webhook payloads are verified with the official Stripe library against the raw request body before anything is read from them.
- A Stripe event can only credit an invoice if it matches a Checkout Session this module created, so another integration on the same Stripe account cannot credit your invoices.
- The payment amount is always re-read from WHMCS, never accepted from the browser.
- Customer-facing errors are deliberately generic; the detail goes to the WHMCS logs.
- Admin actions require the WHMCS admin CSRF token, and addon access is restricted by WHMCS administrator roles.
- Stripe keys are stripped from the activity log before entries are stored.
- One-click updates are off by default. When enabled, archives are accepted only from this project's GitHub repository over HTTPS, are checked for the expected contents, may write only the module's own files, and are rolled back on failure.

---

## Known limitations

- **Refunds started in the Stripe Dashboard** are recorded in the Gateway Log and the payment audit trail, but are not written to WHMCS as refund transactions. Refund from WHMCS instead.
- **Stripe promotion codes** discount the Stripe charge, not the WHMCS invoice, which is still credited its full balance. Only enable them if that is what you intend.
- **Stripe fees** are not written to the WHMCS transaction, so the fee column shows zero. Reconcile fees from your Stripe payouts.
- **Statement descriptors** are rejected for card payments on newer Stripe accounts. Test with a test card before relying on the setting.
- **Payment methods** shown on Checkout come from your Stripe Dashboard settings unless you restrict them in the gateway settings.
- **Subscriptions** are not used. Each payment is a one-time Checkout Session against a WHMCS invoice.
- **One-click updates** need the module directories to be writable and the PHP zip extension. On a hardened server, update by hand instead.
- **The activity log is capped** by your retention setting. It is an operational timeline, not a permanent audit record; the Payments tab keeps one row per payment indefinitely.

---

## Support

This is free software maintained in spare time. There is no SLA and no guaranteed response time.

The fastest route is **Addons → NovaStripe Checkout → Report Issue**, which fills in the diagnostics for you.

- [Payment taken but invoice not marked paid](https://github.com/asma019/Stripe-Checkout-For-WHMCS/issues/new?template=payment_not_credited.yml)
- [Bug report](https://github.com/asma019/Stripe-Checkout-For-WHMCS/issues/new?template=bug_report.yml)
- [Feature request](https://github.com/asma019/Stripe-Checkout-For-WHMCS/issues/new?template=feature_request.yml)
- [Question](https://github.com/asma019/Stripe-Checkout-For-WHMCS/issues/new?template=question.yml)
- Security: [private advisory](https://github.com/asma019/Stripe-Checkout-For-WHMCS/security/advisories/new) or [hello@mehedims.com](mailto:hello@mehedims.com)

Also see [SUPPORT.md](.github/SUPPORT.md), [CONTRIBUTING.md](CONTRIBUTING.md) and [SECURITY.md](SECURITY.md).

Website: [mehedims.com](https://mehedims.com) &middot; Contact: [hello@mehedims.com](mailto:hello@mehedims.com)

---

## License

[MIT](LICENSE) &copy; [mehedims.com](https://mehedims.com)

The software is provided "as is", without warranty of any kind, express or implied, including but not limited to the warranties of merchantability, fitness for a particular purpose and non-infringement. In no event shall the author be liable for any claim, damages or other liability arising from, out of or in connection with the software or its use.

NovaStripe Checkout is an independent project. It is not affiliated with, endorsed by, or supported by Stripe, Inc. or WHMCS Limited.

<!-- protection check, reverted immediately -->
