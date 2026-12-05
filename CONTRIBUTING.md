# Contributing

Thanks for considering it. This module moves other people's money, so the bar
for changes on the payment path is higher than for most projects. Everything
else is easy.

Maintained by [mehedims.com](https://mehedims.com) &middot; [hello@mehedims.com](mailto:hello@mehedims.com)

## Before you write code

- **Bugs:** open an issue first with the diagnostics from **Addons, NovaStripe Checkout, Report Issue**. Half the time the answer is a setting.
- **Features:** open an issue describing the problem, not the patch. It saves you writing something that will not be merged.
- **Security:** do not open an issue. See [SECURITY.md](SECURITY.md).
- **Typos and docs:** just send the pull request.

## Ground rules for the payment path

These are not style preferences. A change that breaks one of them will not be
merged, however neat it is.

1. **An invoice is credited only against a verified, module-created payment.** A signed Stripe event is not enough on its own. It must match a Checkout Session this module created, carrying the token issued when the session was opened, for the amount and currency stored alongside it.
2. **Crediting is single-shot.** The return page, the webhook and the cron reconciler all race by design. Only the holder of the atomic claim in `mod_novastripe_checkout_payments` may call `addInvoicePayment`.
3. **The amount comes from WHMCS, now.** Never from a form field, a URL, or Stripe metadata. `Invoice::snapshot()` is the only source.
4. **Sandbox and live never cross.** The event's `livemode` must match the configured mode.
5. **Failures fail closed, and say why.** A customer sees a generic message; the operator gets the detail in the log.
6. **Nothing secret reaches a log.** Keys go through the redaction in `Logger` and `ModuleLog`.

## Layout

```
modules/gateways/novastripe_checkout.php          WHMCS entry points only
modules/gateways/callback/novastripe_checkout.php webhook endpoint
modules/gateways/novastripe_checkout/pay.php      Pay button target
modules/gateways/novastripe_checkout/return.php   Checkout return handler
modules/gateways/novastripe_checkout/lib/         all logic
modules/addons/novastripe_checkout_admin/         admin area and cron hook
```

Where things belong:

| Concern | File |
| --- | --- |
| Reading or validating a setting | `Config` |
| Crediting an invoice | `PaymentProcessor`, and nowhere else |
| Payment records, schema, rate cache | `PaymentStore` |
| Stripe API calls | `StripeGateway` |
| Reading a Stripe object | `StripeData` |
| What the invoice owes | `Invoice` |
| Currency maths and limits | `Currency` |
| Refund maths | `RefundCalculator` |
| Exchange rates and their guards | `ExchangeRates` |
| HTML | `View`, and nowhere else |
| Customer-facing text | `Lang` |
| Admin diagnostics | `HealthCheck`, `Diagnostics` |
| Release checks and updates | `Updater` |

## Style

The codebase follows PSR-12 loosely, with a few habits worth keeping:

- PHP 7.4 compatible. No typed properties, no constructor promotion, no enums, no `match`.
- Catch `\Throwable` at request boundaries, not `\Exception`.
- Comments explain *why*. The code already says what.
- Validate and clamp every setting in `Config`, with a safe default. Never trust an admin-entered number.
- New customer-facing strings go in `Lang`, generic by design.
- Schema changes are additive, and go in `PaymentStore::ensureSchema()` so **Create / Repair Database** applies them.

## Testing a change

There is no test suite in the repository. Payment behaviour depends on WHMCS
and Stripe, so testing means a real sandbox run.

Run the checks CI will run:

```bash
find modules -name '*.php' -print0 | xargs -0 -n1 php -l
php .github/ci/entrypoints.php
```

The second one calls the WHMCS entry points the way WHMCS calls them, which
catches a fatal error on an admin page that `php -l` cannot see.

Minimum for anything on the payment path:

1. Both commands above pass.
2. A sandbox payment, same currency, with the invoice reaching **Paid**.
3. A sandbox payment with conversion, if you touched currency handling.
4. A replayed webhook, confirming the invoice is credited once. Use **Resend** in the Stripe Dashboard.
5. A partial refund, if you touched refunds.
6. The health check, with no new failures.

Say in the pull request what you actually ran. "Tested" without detail will be
sent back.

## Commits and pull requests

- One logical change per pull request.
- Write commit subjects in the imperative: "Reject sessions with no stored record".
- Update `CHANGELOG.md` under an **Unreleased** heading.
- Update the README if you changed behaviour or added an option.
- Fill in the pull request template honestly, including the parts that do not apply.

## Releases

Maintainer only:

1. Bump the version in `Config::VERSION`, both `whmcs.json` files, and the addon's `_config()`.
2. Move the `CHANGELOG.md` entries under the new version.
3. Commit, tag `vX.Y.Z`, push.
4. Build the asset with the CLI, never the macOS Finder, which adds `__MACOSX` padding:

   ```bash
   zip -r novastripe-checkout-X.Y.Z.zip modules LICENSE README.md CHANGELOG.md
   ```

5. Push the tag. The release pipeline checks the tag matches `Config::VERSION`, runs CI, builds the archive on Linux so it cannot carry Finder padding, verifies the archive contents, and publishes the release with the changelog section as the body and a `.sha256` alongside it.

Pushing a tag whose version does not match the code, or that has no changelog
section, fails the pipeline instead of publishing a mislabelled build.

## Licence

Contributions are accepted under the [MIT licence](LICENSE).
