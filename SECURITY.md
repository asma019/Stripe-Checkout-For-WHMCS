# Security Policy

NovaStripe Checkout takes money and marks invoices paid. A flaw here can cost a
merchant real revenue, so security reports are welcome and taken seriously.

Maintained by [mehedims.com](https://mehedims.com).

## Reporting a vulnerability

**Do not open a public issue.** Use one of these instead:

- [Open a private security advisory](https://github.com/asma019/Stripe-Checkout-For-WHMCS/security/advisories/new) (preferred)
- Email [hello@mehedims.com](mailto:hello@mehedims.com) with `NovaStripe security` in the subject

Please include:

- the module version, and the WHMCS and PHP versions
- what an attacker can achieve, and what access they need to start
- the steps to reproduce it
- any proof of concept, redacted of real keys and customer data

Please do not test against a live billing system that is not yours.

## What to expect

This is free software maintained in spare time, so there is no SLA. As a
guide: acknowledgement within a few days, an assessment and a plan after that,
and a fix released as soon as it is ready and tested. You will be credited in
the changelog unless you would rather not be.

## Supported versions

Only the latest release receives fixes. Older versions are not patched.

| Version | Supported |
| --- | --- |
| 3.0.x | Yes |
| Earlier | No |

## In scope

Anything that lets someone:

- credit a WHMCS invoice without a matching, verified Stripe payment
- change the amount a customer is charged
- cause an invoice to be credited twice, or a refund to be issued twice
- read Stripe keys, webhook secrets, or another client's data
- reach an administrator action without the WHMCS admin session and CSRF token
- have the one-click updater install code from anywhere other than this project's GitHub releases
- write files outside this module's own directories through the updater

## Out of scope

- Vulnerabilities in WHMCS, Stripe, PHP or the server, which belong to their vendors
- A site that pasted its own secret key somewhere public
- Missing hardening that the health check already reports, such as a non-HTTPS callback URL
- Social engineering, physical access, or denial of service by traffic volume
- Enabling **Allow One-Click Update** and then being affected by writable module directories. That setting is off by default and documented as a trade-off.

## How the module defends itself

Useful background when assessing a report:

- Card data never reaches the server. Payment happens on Stripe's hosted page.
- Webhook payloads are verified with the official Stripe library against the raw request body before anything is read from them.
- A payment is credited only when the signed event matches a Checkout Session this module created, for the amount and currency stored with it, so another integration on the same Stripe account cannot credit your invoices.
- Crediting is single-shot: an atomic database claim means the return page, the webhook and the cron reconciler cannot double-credit.
- Test-mode and live-mode events cannot cross, in either direction.
- The charged amount is always re-read from the current WHMCS invoice balance, never accepted from client input.
- Stripe keys are stored encrypted by WHMCS and stripped from both the WHMCS logs and the module's own activity log, including keys quoted back inside a Stripe error message.
- Admin actions require the WHMCS admin CSRF token, and addon access is restricted by WHMCS administrator roles.
- One-click updates are off by default. When enabled, archives are accepted only from this project's GitHub repository over HTTPS, checked against the checksum GitHub publishes, verified to contain this module, restricted to writing the module's own files, and rolled back on failure.
- The diagnostics attached to a bug report are built from an allowlist and then scrubbed, so no site URL, key, customer detail, invoice number or amount can leave the server.
