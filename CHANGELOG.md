# Changelog

All notable changes to NovaStripe Checkout for WHMCS.

Maintained by [mehedims.com](https://mehedims.com) &middot; [hello@mehedims.com](mailto:hello@mehedims.com)

## 3.0.2

### Fixed

- The updater now picks the release archive named after the module when a release carries more than one zip, instead of whichever was listed first.
- Archive entries created by the macOS Finder (`__MACOSX`, AppleDouble `._` files, `.DS_Store`) are ignored when reading and installing an archive, so they can never be mistaken for module files.

### Added

- The updater verifies the downloaded archive against the SHA-256 checksum GitHub publishes for the asset, and says so in the install steps. A release without a published checksum still installs, relying on the verified HTTPS transfer, and the step states that.

## 3.0.1

### Added

- **Activity log.** The module keeps its own readable timeline of what the gateway did and why, on a new **Logs** tab in the admin addon. Filter by severity, event or invoice, and jump straight to an invoice.
- **Log retention.** Choose how many entries to keep, 100 to 10,000, with 500 as the default. Older entries are deleted automatically, so the table can never grow without bound. Manual **Trim To Retention Limit** and **Clear All Logs** actions are available too.
- **Log detail level.** Record errors only, warnings and errors, normal activity, or everything.
- **Update checker.** The module checks the project's GitHub releases and shows a notice on the admin home page, in the gateway settings, on the addon tabs, and in the health check.
- **Changelog viewer.** The **Updates** tab lists recent releases with their notes, and marks which one is installed.
- **One-click update.** An administrator can install a new release from the Updates tab. It is off by default, and when enabled it verifies the archive came from this project's GitHub repository, checks the archive actually contains this module, writes only the module's own files, blocks path traversal, backs up the current files first, and restores them if anything fails.
- **New health checks.** Zip extension, activity log size and retention, recent errors and warnings, last reconciliation run, installed version against the latest release, and one-click update state.

### Changed

- Secrets are stripped from log entries before they are stored, including keys quoted back inside a Stripe error message, so logs are safe to read and paste into a bug report.
- The invoice balance is read with a single aggregate query instead of two full passes.
- The schema probe and the gateway settings read are memoised per request. Both were being repeated on every invoice render, log write and health check.
- The release check is cached and refreshed by the cron, so no admin page waits on GitHub.
- The cron job now also trims the activity log, which keeps quiet installations inside their retention limit.
- Reconciliation records when it last ran, and the health check reports it.

### Fixed

- The admin addon now loads the WHMCS gateway helpers, so the health check no longer reports a correctly configured gateway as unconfigured.
- Invoices in **Collections** or **Payment Pending** are payable again. They were refused with a message claiming the invoice was already paid.
- The health check warns when cron reconciliation is enabled in the gateway but the addon that schedules it is not active.
- `NovaStripe Checkout Admin` now ships a metadata file, so the WHMCS module list shows its name and description instead of "No description available".

## 3.0.0

### Added

- Automatic invoice payment through three independent paths: the Stripe return, the signed webhook, and cron reconciliation, with an atomic claim so crediting is single-shot.
- Sandbox mode with separate live and test key pairs, key-prefix validation, and mode isolation in both directions.
- Admin health check covering the environment, database, configuration, endpoints, Stripe connectivity, the Stripe webhook endpoint and its events, exchange rates, and payment activity.
- Payment audit trail recording the invoice terms, amount charged, exchange rate and source, Stripe session and PaymentIntent, and how each payment was credited.
- Database sync detection with a create/repair action, and an admin banner while it is out of sync.
- Administrator controls for payment methods, Checkout language, expiry, address and phone collection, promotion codes, email pre-fill, and the automation switches.
- Guarded currency conversion: cached rates, an implausible-move rejection threshold, an optional fixed rate, and a same-currency-only mode.

### Fixed

- Removed a `payment_intent.succeeded` fallback that let any PaymentIntent in the Stripe account credit an invoice.
- The invoice balance is re-read from WHMCS at payment time, so a replayed payment form can no longer charge a stale amount.
- Runtime failures are caught as `Throwable`, not only `Exception`.
- Pending refunds are no longer reported as settled.
