# Changelog

## [0.12.1] - Development Preview

Tested against a stand-in for WHMCS; not yet run in a WHMCS install.

### Fixed
- The website due date gave no Pay Now link for an invoice made by hand. An unpaid invoice of the same client now also counts when a hand-typed line or billable item names the service's domain. A hand-made invoice that does not name the domain still does not count.

## [0.12.0] - Development Preview

Tested against a stand-in for WHMCS; not yet run in a WHMCS install.

### Added
- Website support forms can attach up to 3 images or PDFs (5 MB each, 10 MB in all), limited to the types WHMCS allows. A refused file does not stop the ticket. On by default once tickets are on. New column `files` in `mod_monlam_tickets`, added on upgrade.

## [0.11.0] - Development Preview

Tested against a stand-in for WHMCS; not yet run in a WHMCS install.

### Added
- The support form of a WordPress or PrestaShop site can open a WHMCS ticket, through the new signed endpoint `ticket.php` (see `docs/SUPPORT-TICKETS.md`). Off by default: switch it on and pick the department on the **Website Due Dates** tab. New table `mod_monlam_tickets`, added on upgrade.

## [0.10.0] - Development Preview

Tested against a stand-in for WHMCS; not yet run in a WHMCS install.

### Added
- PrestaShop shops use the same endpoint, pairing, keys and settings as WordPress sites. Both requests take an optional `platform` (`wordpress` or `prestashop`), shown in the list of paired domains. New column `platform` in `mod_monlam_pairing`, added on upgrade.

### Changed
- The tab is now **Website Due Dates** and the admin wording no longer names only WordPress.

## [0.9.0] - Development Preview

Tested against a stand-in for WHMCS; not yet run in a WHMCS install.

### Added
- While an invoice's reminders are paused, WHMCS automation no longer suspends or terminates the hosting services on it. After a resume this lasts until the new due date has passed. An administrator can still suspend by hand. Works through the server module hooks, so a product with no server module is not covered.

### Changed
- The feature is now shown as **Pause Reminders & Suspension**.

## [0.8.1] - Development Preview

Tested against a stand-in for WHMCS; not yet run in a WHMCS install.

### Changed
- WordPress Due Dates tab: **Products that count** is now a collapsible section at the bottom, with the ticked products first.

## [0.8.0] - Development Preview

Tested against a stand-in for WHMCS; not yet run in a WHMCS install.

### Added
- **Products that count** (WordPress Due Dates tab): tick the hosting and AMC products. A domain with several services of one client can then pair, and its site shows the most urgent of the ticked services. Nothing changes until something is ticked.

## [0.7.1] - Development Preview

Tested against a stand-in for WHMCS; not yet run in a WHMCS install.

### Changed
- Billing due date for WordPress sites: with **1 month** or **2 months before due date**, a **monthly** service is shown only while it has an unpaid invoice, so the message goes away once the invoice is paid. **Always** and longer cycles are unchanged, as are the response fields.

## [0.7.0] - Development Preview

Tested against a stand-in for WHMCS and simulated sites; not yet run in a WHMCS install or with the WordPress plugin.

### Added
- Automatic pairing for WordPress sites (`pair.php`): the plugin fetches its site key after WHMCS has called the domain back to confirm it. **Off** until switched on under *WordPress Due Dates*, which also lists the sites that connected or failed, and why. See docs/WORDPRESS-DUE-DATE.md.

## [0.6.2] - Development Preview

Tested against a stand-in for WHMCS, together with the real 0.3.5 files; not yet run in a WHMCS install.

### Fixed
- Activating the new folder could end in a PHP fatal error ("Cannot declare class ..."), because the old and the new folder used the same class names. It happened when something still loaded a file of the old folder in the same request: old `hooks.php` code still in PHP's code cache, or the WhatsApp adapter installed by 0.3.5. The new folder now has its own PHP namespace (`MonlamStudioWhmcs`) and constants, so both can be loaded together.
- Every package gave its files the same date, so PHP's code cache could keep running the previous version after a manual upload. The date now changes with the version.

## [0.6.1] - Development Preview

Tested against a stand-in for WHMCS; not yet run in a WHMCS install.

### Changed
- Billing due date for WordPress sites: `pay_url` is now the Quick Pay guest link of the oldest unpaid invoice, the same link as in emails. When Quick Pay is off or has no link for that invoice, it is the client-area invoice page as before.

## [0.6.0] - Development Preview

Tested against stand-ins for WHMCS and GitHub; not yet run in a WHMCS install.

### Added
- **Updates** tab: shows the newest GitHub release and its notes, and installs it with one click after verifying it and backing up the current version. For full administrators only. The GitHub token for a private repository is stored encrypted. See docs/UPDATES.md.
- The daily cron asks GitHub (`api.github.com`) for the newest release and shows its number on the tab. Nothing is installed without the click.

## [0.5.0] - Development Preview

Tested against a stand-in for WHMCS; not yet run in a WHMCS install. **Read "Folder change" in docs/MIGRATION.md before uploading.**

### Changed
- The folder and internal name are now **`monlam_studio_whmcs`** (was `monlam_whmcssuite`). Tables, secrets, feature states, payment links and site keys are unchanged.
- The package also contains a small `modules/addons/monlam_whmcssuite/` that replaces the old addon's entry files. It registers no hooks and forwards `pay.php`, `webhook.php` and `billing.php` to the new folder, so links already sent and the Razorpay webhook keep working.
- Activating the new entry copies the addon fields and access roles of the old one.
- The package is named `monlam_studio_whmcs<version>.zip`.

## [0.4.0] - Development Preview

Tested against a stand-in for WHMCS (real MariaDB and HTTP); not yet run in a WHMCS install.

### Changed
- Displayed name is now **Monlam Studio WHMCS**. The folder and internal name stay `monlam_whmcssuite` in this version.
- The "Visitor IP source" addon field now also applies to the new endpoint.

### Added
- **Billing due date for WordPress sites** (disabled until enabled under Settings): a signed endpoint `billing.php` for the Monlam Studio WordPress plugin, a site key per hosting service, and a display setting (Off, Always, 1 month or 2 months before the due date) with a global default and a per-service override. Admin tab "WordPress Due Dates" and two fields on the admin service page. New tables `mod_monlam_sitekeys` and `mod_monlam_billing_hits`. See docs/WORDPRESS-DUE-DATE.md.

## [0.3.5] - Development Preview

Unit-tested, and checked against the WhatsApp addon's own classes; not yet run in a WHMCS install with that addon.

### Added
- WhatsApp: overdue reminders now respect paused invoices. The LinkNacional "WhatsApp & Chatwoot" addon (`lknhooknotification`) sends its "Invoice6DaysLate" and "Invoice15DaysLate" WhatsApp messages without knowing about Pause Reminders, and it has no setting or hook to change that.
  - The suite ships two replacement notifications, **MonlamInvoice6DaysLate** and **MonlamInvoice15DaysLate**. They pick the same invoices as the built-in ones but skip invoices whose reminders are paused. Each skipped invoice shows as "Payment reminder suppressed" (WhatsApp) in the invoice history.
  - When the WhatsApp addon is installed, the suite copies `features/pause_reminders/whatsapp/MonlamLateInvoiceNotifications.php` into `modules/addons/lknhooknotification/src/Notifications/Custom/`. This happens when you open the Pause Reminders dashboard, and again on the daily cron (so it comes back after an addon update). Nothing happens if the addon is not installed.
  - Extra template parameters: `invoice_url` (client-area invoice page) and `md_payment_url` (the Quick Pay guest payment link, the same one used in emails).
  - In the WhatsApp addon, set up templates for the two Monlam notifications and leave the built-in Invoice6DaysLate and Invoice15DaysLate off.

## [0.3.4] - Development Preview

Unit-tested only; the return page and webhook status have not yet run against Razorpay.

### Fixed
- A paid Quick Pay invoice could stay Unpaid for 1–2 hours. When the Razorpay webhook does not get through, only the cron catches the payment, and it checked a fresh link after 10 minutes, then 30 minutes, then 2 hours.
  - Return page: new payment links send the customer back to `pay.php?return=<reference>` after paying. That page re-reads the link and payment from Razorpay, verifies them like the webhook does, and books the payment at once with `AddInvoicePayment`, which also sends WHMCS's payment confirmation email. The customer sees "Payment received". Links created before 0.3.4 don't have this.
  - Cron checks a live link every ~5 minutes for its first quarter hour, then backs off (10 min, 30 min, 2 h, 6 h, 24 h).
- Quick Pay admin page: a new "Last webhook received" row shows when Razorpay last called the webhook and what it got back (e.g. 401 = secret mismatch).

### Changed
- Pay page text: "our secure payment page" instead of "Razorpay's secure payment page".

## [0.3.3] - Development Preview

Unit-tested only; not yet run in a WHMCS 9 install.

### Changed
- Invoice page: on the classic edit page (`invoices.php`, including new and Draft invoices) the suite panel now moves to a full-width bar under the "Invoice #" heading, the same place as on the WHMCS 9 invoice view, instead of sitting in the status column. Payment reminders and Quick Pay sit side by side.
- "MD Quick Pay" is now "Quick Pay" in the admin panel, the Quick Pay admin page, the merge-field description and new Activity Log entries (the log view still lists older "MD Quick Pay:" entries).

## [0.3.2] - Development Preview

Unit-tested only; not yet run in a WHMCS 9 install.

### Fixed
- Resume failed on WHMCS 9 with "cannot modify the "subtotal" attribute on an invoice that is in the "Unpaid" status": UpdateInvoice is refused on non-Draft invoices under invoice immutability, even when only the due date is sent.
  - Resume no longer touches the invoice when the due date does not change.
  - The resume page now defaults to the current due date while it is still in the future (it used to move it earlier, to today + 7).
  - When the due date must change and UpdateInvoice is refused by immutability, only `tblinvoices.duedate` is written (Unpaid invoices only), then verified and audited as a direct write.

## [0.3.1] - Development Preview

Not yet tested in a running WHMCS (unit tests only); verify on WHMCS 9 before production use.

### Changed
- Unit tests for the one-click switch (pause, resume with past and future due dates, refusals).
- Invoice page panel: the Pause Reminders "Configure" button is replaced by a one-click Pause/Resume switch (POST with the WHMCS admin token; the addon page re-checks addon access and the "Manage Invoice" permission). Resume from the switch keeps the due date when it is still in the future (otherwise today + 7 days), sends no email, and releases hosting protection on a date; "More options" opens the full per-invoice page.
- The panel (switch + Quick Pay URL, Copy, WhatsApp) now also shows on the WHMCS 9 invoice view (`index.php/{admin}/billing/invoice/ID`, path routing), not only on the Manage Invoice page (`invoices.php`). Panel links are absolute admin paths so they work from routed pages.

## [0.3.0] - Development Preview

### Changed
- Renamed to **Monlam WHMCS Suite** (repository `thai916/monlam-whmcssuite`). Addon identifier `mdbillingsuite_whmcs` → **`monlam_whmcssuite`** (directory `modules/addons/monlam_whmcssuite/`, main file `monlam_whmcssuite.php`, functions `monlam_whmcssuite_*`), PHP namespaces `MdBillingSuite\…` → `MonlamWhmcsSuite\…`. Payment and webhook URLs move to `…/modules/addons/monlam_whmcssuite/`.
- Unchanged: table names, the `MDBS_*` constants, the merge field `{$md_payment_url}`, Razorpay note keys, lock names and HMAC labels, so secrets, tokens, feature states and records carry over. See docs/MIGRATION.md.

### Added
- `mdbillingsuite_whmcs` is registered as a predecessor: while it is still active the suite blocks both features and says why. Retirement stubs in `tools/legacy-retire/mdbillingsuite_whmcs`.
- The build also writes `monlam-whmcssuite<version>.zip` to the repository root (e.g. `monlam-whmcssuite0.3.zip`).

## [0.1.0] - Development Preview

First release of **MD Billing Suite for WHMCS** (addon identifier mdbillingsuite_whmcs; internal pre-release builds used md_billing_suite, see docs/MIGRATION.md), consolidating MD Pause Reminders v0.1 and MD Quick Pay v0.1.0.

### Added
- Single addon `mdbillingsuite_whmcs` with shared core: lifecycle, feature states (`disabled` default / `enabled` / `draining` / `inactive`), failure-isolating hook dispatcher, unified admin area (Overview, Pause Reminders, Quick Pay, Activity Logs, Settings), cron heartbeat warning.
- Combined `EmailPreSend` handling: reminder suppression first (aborts only that email), otherwise Quick Pay supplies `{$md_payment_url}`.
- One composed MD Billing Suite panel on the admin invoice page (reminder status, hosting protection, payment URL, Copy, WhatsApp share link). WHMCS 8.13.1 renders invoices on a routed page that does not dispatch `AdminInvoicesControlsOutput`, so the panel is also emitted through `AdminAreaFooterOutput` there.
- Ownership guard against the standalone addons that share the table names (`Legacy`), retirement stubs (`tools/legacy-retire`), `retire-legacy.ps1` / `restore-legacy.ps1`, `local-cutover.php`.
- State-changing Pause Reminders requests now additionally require the WHMCS role permission *Manage Invoice* (server-side); state/settings changes require *Configure Addon Modules*.
- Dedicated endpoints `pay.php` / `webhook.php` inside the suite (503 while Quick Pay is inactive or blocked).
- Reproducible build with an explicit manifest, content checks and SHA-256.

### Changed
- PHP namespaces renamed (`MdBillingSuite\PauseReminders`, `MdBillingSuite\QuickPay`) and guard constants renamed (`MDBS_QP_LIB`, `MDBS_TESTING`) so the suite can never redeclare the standalone classes.
- Quick Pay's on/off switch is now the feature state (kept in `mod_md_bsuite_kv`, survives deactivation) instead of an addon field.
- Pause Reminders: new pauses/protections are refused unless the feature is `enabled`; existing ones keep being honoured and can always be resumed.

### Unchanged on purpose
- All table names, the Razorpay notes key `md_qp_invoice_id` (never `whmcs_order_id`), HMAC sub-key labels (issued payment URLs and the configured Razorpay webhook stay valid), the hosting-protection state machine and the payment processor.

### Verified / not verified
See `docs/TEST-RESULTS.md`, `docs/SECURITY-AUDIT.md` and `docs/KNOWN-LIMITATIONS.md`. Real Razorpay test-mode, official-webhook coexistence, WHMCS 9.1.2 and real email delivery remain **release blockers**.