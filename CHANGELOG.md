# Changelog

All notable changes to NovaStripe Checkout for WHMCS.

Maintained by [mehedims.com](https://mehedims.com) &middot; [hello@mehedims.com](mailto:hello@mehedims.com)

## 3.0.7

### Fixed

- **A payment could be left uncredited forever.** Crediting takes an exclusive claim on the payment record. If the process holding one died part-way through, on a PHP timeout for instance, the claim was never released and nothing could take it over: the invoice stayed unpaid even though Stripe had the money, and every later webhook, return and reconciliation reported it as already handled. A claim older than fifteen minutes can now be taken over, and the takeover is still single-winner.
- **A concurrent delivery was reported as a completed one.** When two deliveries raced, the one that lost the claim answered "already credited". If the winner then failed, the payment was quietly dropped. The loser now leaves the payment open, so the next delivery or the reconciler finishes it.
- **The Payment Gateways page and the admin dashboard could block on GitHub.** Both read the release state while rendering, which fetched from GitHub whenever the cache was cold, making an admin page wait on a third party. Both now read the cache only; the cron keeps it warm, and the Updates tab still checks on demand.
- **A release tag went into admin HTML unchecked.** Tags are now accepted only if they are plain version numbers, and a release name is no longer rendered. A tag is only attacker-influenced if this repository is compromised, but a version string is not a reason to trust input.
- **Array-valued query parameters raised a TypeError.** A URL like `?nsctab[]=x` crashed the addon page on PHP 8, because an array was used as an array key. Every request value is now narrowed to a string first.

### Changed

- Update backups are pruned to the newest three, so repeated updates cannot fill the disk. Deletion is restricted to directories inside the module's own backups folder whose names are exactly a backup timestamp, and symlinks are removed rather than followed.

## 3.0.6

### Fixed

- **Settings could be missing from the Payment Gateways page.** Three informational rows added in 3.0.1 used `Type => System`, which WHMCS documents only for the `FriendlyName` entry. An unrecognised field type can be dropped along with every field after it, which hid the real settings, **Allow One-Click Update** among them. Every field now uses a documented type, and the status lines moved into the `FriendlyName` value and the first setting's description.
- Continuous integration now rejects any gateway setting that uses an undocumented field type, requires `FriendlyName` to be the only `System` entry, and requires every setting to have a label.

## 3.0.5

### Fixed

- **The Payment Gateways page threw a TypeError and would not open.** The version row added in 3.0.1 read a `$params` variable that does not exist inside the gateway's `_config()` function, because WHMCS calls that function with no arguments. On PHP 8 that is fatal, so the whole page broke. Settings are now read from the database with `Config::fromDatabase()`, which is safe in that context.
- Both informational rows on the settings page are now wrapped so they can never take the page down again. Without that page an administrator cannot reach the settings, including to fix whatever broke.

### Added

- **Admin dashboard widget.** The WHMCS admin home page now shows the installed version and any available update, the Stripe mode, health check totals, payment counts, refunds awaiting settlement and recent log errors, with links to each tab. It makes no Stripe calls and is cached, so the dashboard stays fast.
- Continuous integration now calls every WHMCS entry point the way WHMCS calls it, and renders the widget in each of its states. `php -l` cannot see a variable that only exists in another function, which is exactly how the 3.0.1 regression reached a release.

### Changed

- The admin home banner now covers only the blocking case, an out-of-sync database. Version and status moved to the widget, so the same thing is not announced twice.

## 3.0.4

### Changed

- Messages that tell you to change a setting now link straight to the gateway settings page and name the path to it. Previously they said "in the gateway settings" without saying where that was.
- The notice shown when an update is available but one-click updates are off is now a numbered walkthrough: open the payment gateway settings, pick the Manage Existing Gateways tab, choose NovaStripe Checkout, tick **Allow One-Click Update**, save. It also spells out the manual alternative, with the download link.
- The health check row for one-click updates names the exact menu path to enable it.
- Added a **Gateway Settings** button to the Health Check tab, so the settings are always one click away from the addon.

## 3.0.3

### Added

- **Report Issue tab** in the admin addon. It assembles a diagnostics report about this installation and opens a prefilled GitHub issue form carrying it, with the module, WHMCS and PHP versions and the Stripe mode already filled in.
- The report is built from an allowlist of named values and then scrubbed, so it cannot contain the site address, Stripe keys, webhook secrets, customer details, invoice numbers, payment amounts, Stripe identifiers or server paths. The administrator sees the exact text before anything is sent, and can copy it instead of using the link.
- **Issue forms** for a payment that was taken but not credited, a general bug, a feature request and a question, each asking for what is actually needed to diagnose it. Blank issues are disabled, and security reports are routed to a private advisory.
- **Repository documentation**: `SECURITY.md` with the reporting process and what is in scope, `CONTRIBUTING.md` with the rules for changes on the payment path, `SUPPORT.md`, a code of conduct, a pull request template and an `.editorconfig`.
- **Continuous integration** that parses every PHP file on 7.4 through 8.4, validates the JSON and issue forms, checks that every version string agrees, and fails the build if an archive, an editor leftover or anything shaped like a Stripe key is committed.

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
