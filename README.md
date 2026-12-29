# OpenTally Bagisto Tally Sync (`opentally/bagisto-tally-sync`)

Open-source MIT-licensed Bagisto 2.5 package providing real-time TallyPrime and Tally.ERP 9 mirror sync, safe Optional-by-default bi-directional billing, encrypted zero-torn cloud backups, multi-company team RBAC, and English (`en`), Hinglish (`hi_Latn`), and Hindi (`hi_IN`) localization.

## Highlights

- **Multi-Database First-Class Support:** Tested across MySQL 8.0+, MariaDB 10.11+, and PostgreSQL 16+ using Bagisto's `db_grammar()` helper and atomic `upsert()` transactions across all 23 `tally_*` tables.
- **Zero-Trust Wire Protocol v1.1 (`/api/tally-sync/v1/*`):** One-time Crockford Base32 pairing, dual-credential zero-downtime token rotation, Authenticate-then-Decompress HMAC-SHA256 verification, nonce replay guards, and 16 MB streaming gzip inflation protection.
- **Seven Admin Hubs:** Tally Pulse 360° Dashboard, 1-Click Pairing & Diagnostics Console, 14-Voucher Billing Studio (with Dr/Cr dry-run preview, Quotations, Approvals, PDFs, 80mm/58mm Thermal Slips, and NIC e-Way Bill JSON), Financial/Inventory/GST Reports Hub, Live Stock & Opt-In Catalog Bridge, Parties 360° with Customizable-Slab Ageing (`Not Due`, `0-30d`, `31-60d`, `61-90d`, `91-120d`, `120+d`, exact `On Account`) & Auto-Reminders, and Encrypted Cloud Backups & Multi-Company Team RBAC.
- **Safe Accounting Defaults:** New voucher writes default to Tally `Optional` (draft) mode, catalog stock sync is strictly opt-in per leaf SKU, and catalog price sync remains disabled unless explicitly enabled by a Super Admin.
- **Exact Integer-Paise Math:** Pure-PHP signed `int64` arithmetic (`PaiseFormatter`) with `PHP_INT_MIN` safety, Indian lakh/crore formatting, and zero `ext-bcmath` dependency.

## Requirements

- PHP `^8.4` with `ext-zlib`
- Bagisto `2.5.x` (Laravel `13.x`)
- MySQL `8.0+`, MariaDB `10.11+`, or PostgreSQL `16+`
- Paired Windows connector: [`opentally/opentally-bridge`](https://github.com/opentally/opentally-bridge) (optional when exploring with `tally-sync:seed-demo`)

## Installation

Install the package with Composer:

```bash
composer require opentally/bagisto-tally-sync
```

Register the Concord module provider in `config/concord.php`:

```php
'modules' => [
    // ...existing Bagisto modules...
    \OpenTally\BagistoTallySync\Providers\ModuleServiceProvider::class,
],
```

`TallySyncServiceProvider` is auto-discovered via Composer. Run the package migrations and clear cached config:

```bash
php artisan migrate
php artisan optimize:clear
```

Configure optional environment variables in `.env`:

```dotenv
TALLY_SYNC_QUEUE=default
TALLY_SYNC_BACKUP_DISK=private
TALLY_SYNC_BACKUP_PREFIX=tally-backups
TALLY_SYNC_AGENT_DOWNLOAD_URL=https://github.com/opentally/opentally-bridge/releases/latest
```

Ensure Laravel's scheduler (`php artisan schedule:run`) and a queue worker (`php artisan queue:work`) are active so heartbeats, reminders, daily digests, and backup retention run automatically.

## Sandbox Demo Quickstart (`tally-sync:seed-demo`)

Explore every hub, report, ageing matrix, quotation workflow, and backup screen immediately without connecting a Windows PC or Tally installation:

```bash
php artisan tally-sync:seed-demo
```

The seeder is 100% idempotent across MySQL, MariaDB, and PostgreSQL and creates a vendor-neutral **Sandbox** company (`Apex Architectural Supplies Pvt Ltd — SANDBOX`, `is_sandbox = true`) displaying a persistent amber `SANDBOX` safety banner:

- 1 online demo connector agent and 1 completed sync run
- 2 godowns (`Main Showroom` and `Industrial Warehouse`), 3 stock groups, and 8 architectural hardware stock items (covering in-stock, low-stock reorder, out-of-stock, negative stock, and slow-moving SKUs)
- 10 ledgers spanning Sundry Debtors, Sundry Creditors, Cash/Bank, Sales, Purchase, CGST/SGST/IGST, and Direct Expenses
- 8 zero-sum balanced vouchers (Sales, Purchase, Receipt, Payment, Credit Note) with full inventory lines and ledger entries
- 6 receivable bills covering every ageing slab (`Not Due`, `0-30d`, `31-60d`, `61-90d`, `91-120d`, `120+d`) with exact `On Account` residual, plus 1 payable bill
- 4 checksum-verified balanced report snapshots (`profit_and_loss`, `balance_sheet`, `trial_balance`, `stock_summary`)
- 2 quotations, 1 auto-reminder rule, 1 verified `.otbak` backup snapshot on the `private` disk, and `owner` RBAC access for all existing Bagisto admins

Remove all Sandbox demo records and the local `.otbak` artifact cleanly (safely handling `tally_backup_snapshots` `restrictOnDelete()` constraints) at any time:

```bash
php artisan tally-sync:seed-demo --clean
```

## OpenTally Wire Protocol v1.1 Overview

All connector traffic runs over stateless HTTPS JSON (optionally `Content-Encoding: gzip`, capped at 2 MB compressed / 16 MB inflated) under `/api/tally-sync/v1/*`. Every authenticated request is signed before decompression using HMAC-SHA256 over the canonical string `METHOD\nPATH\nTIMESTAMP\nNONCE\nIDEMPOTENCY_KEY\nBODY_SHA256` with `Authorization: Bearer <token>`, `X-Tally-Timestamp`, `X-Tally-Nonce`, and `X-Tally-Signature`.

| Method | Endpoint | Purpose |
| --- | --- | --- |
| `POST` | `/api/tally-sync/v1/pair` | Redeem a one-time `XXXX-XXXX` Crockford Base32 pairing code (also triggered via 1-click `http://127.0.0.1:19450/pair?server=...&code=...`) |
| `POST` | `/api/tally-sync/v1/token/rotate` | Zero-downtime dual-credential rotation with 5-minute grace window |
| `POST` | `/api/tally-sync/v1/heartbeat` | Report 4-point connector health and receive pending sync/backup/rotation signals |
| `POST` | `/api/tally-sync/v1/companies/register` | Register or update a Tally company and return effective write/backup policies |
| `POST` | `/api/tally-sync/v1/ingest/masters` | Idempotently upsert stock groups, godowns, stock items, and ledgers |
| `POST` | `/api/tally-sync/v1/ingest/vouchers` | Idempotently upsert vouchers, lines, and balanced ledger entries |
| `POST` | `/api/tally-sync/v1/ingest/balances` | Atomic snapshot replacement of pending receivable/payable bills and ledger balances |
| `POST` | `/api/tally-sync/v1/ingest/reconcile` | Mark Tally-deleted masters and vouchers without hard-deleting audit history |
| `POST` | `/api/tally-sync/v1/ingest/reports` | Upsert paired-extent authoritative Tally XML report snapshots with SHA-256 checksums |
| `POST` | `/api/tally-sync/v1/outbox/lease` | Lease pending validated write jobs for posting to local Tally XML port 9000 |
| `POST` | `/api/tally-sync/v1/outbox/{jobId}/ack` | Record Tally 7-counter + read-back verification verdict and encrypted audit XML |
| `POST` | `/api/tally-sync/v1/backups/init` | Start or resume an encrypted `.otbak` upload in S3/R2 presigned multipart or relay mode |
| `PUT` | `/api/tally-sync/v1/backups/{uuid}/chunks/{index}` | Stream and SHA-256 verify a binary relay backup chunk |
| `GET` | `/api/tally-sync/v1/backups/{uuid}/status` | Inspect uploaded chunks and refresh presigned part URLs for resume |
| `POST` | `/api/tally-sync/v1/backups/{uuid}/complete` | Assemble/finalize backup, verify SHA-256, classify GFS tier, and emit `TallyBackupVerified` |
| `GET` | `/api/tally-sync/v1/backups/{uuid}/download-url` | Issue a short-lived signed download URL for safe side-by-side restore |

## Localization (`en`, `hi_Latn`, `hi_IN`)

Every admin label, status badge, report title, and WhatsApp/Email reminder template ships with 100% key and placeholder parity across three locales:

- `en` — English
- `hi_Latn` — Hinglish (Romanized Hindi for everyday Indian trade terminology such as *Bakaya Lena*)
- `hi_IN` — Hindi (Devanagari script)

To keep Bagisto's global `vee-validate` bundles and EAV attribute locale resolution completely safe when an admin selects Hinglish (`hi_Latn`), `SetTallyAdminLocale` keeps `app()->getLocale()` on `en` and routes package strings through the scoped `TallyLocale` helper (`tally_t()` and `@tallyLang(...)`). Invoice, ledger statement, monthly report, and recovery card PDFs render via DomPDF for `en`/`hi_Latn` and mPDF (with Devanagari OpenType shaping) for `hi_IN`.

## Vendor-Neutral Adapter Contracts & Events

The package ships with safe default no-op/generic bindings (`bindIf`) so host applications can integrate their own storefront, GST formatting, or WhatsApp/SMS transport without modifying package code:

| Contract | Default Binding | Purpose |
| --- | --- | --- |
| `OpenTally\BagistoTallySync\Contracts\GstRateFormatterContract` | `DefaultGstRateFormatter` | Format numeric Tally GST rates (`18.00`) for host product attributes |
| `OpenTally\BagistoTallySync\Contracts\TallyNotifierContract` | `NullTallyNotifier` | Deliver payment reminders, owner daily/monthly digests, and offline alerts via WhatsApp Cloud API, SMS, or Email |
| `OpenTally\BagistoTallySync\Contracts\TallyCatalogBridgeContract` | `NullTallyCatalogBridge` | Re-index search engines, clear storefront caches, or surface online demand alerts after opt-in stock sync |

Bind your custom adapters in a host `AppServiceProvider::register()`:

```php
use OpenTally\BagistoTallySync\Contracts\GstRateFormatterContract;
use OpenTally\BagistoTallySync\Contracts\TallyCatalogBridgeContract;
use OpenTally\BagistoTallySync\Contracts\TallyNotifierContract;
use YourStore\Tally\StoreCatalogBridge;
use YourStore\Tally\StoreGstRateFormatter;
use YourStore\Tally\StoreWhatsAppNotifier;

$this->app->bind(GstRateFormatterContract::class, StoreGstRateFormatter::class);
$this->app->bind(TallyNotifierContract::class, StoreWhatsAppNotifier::class);
$this->app->bind(TallyCatalogBridgeContract::class, StoreCatalogBridge::class);
```

Lifecycle events dispatched after commit for decoupled listeners:

- `OpenTally\BagistoTallySync\Events\TallyVouchersSynced`
- `OpenTally\BagistoTallySync\Events\TallyStockSynced`
- `OpenTally\BagistoTallySync\Events\TallyOutboxAcknowledged`
- `OpenTally\BagistoTallySync\Events\TallyBackupVerified`
- `OpenTally\BagistoTallySync\Events\TallyAgentOffline`

## Artisan Commands

| Command | Schedule | Purpose |
| --- | --- | --- |
| `tally-sync:seed-demo [--clean]` | Manual | Seed or remove the idempotent Sandbox demo company and artifacts |
| `tally-sync:check-heartbeats` | Every 5 min | Mark stale connectors offline and recover expired outbox leases |
| `tally-sync:dispatch-reminders` | Every 15 min | Evaluate enabled auto-reminder rules with receipt-aware auto-stop |
| `tally-sync:send-daily-digest` | Daily 20:30 IST | Send deduplicated daily owner business digest |
| `tally-sync:generate-monthly-report` | 1st of month 08:00 IST | Compile and archive the monthly business report PDF |
| `tally-sync:prune-logs` | Daily 03:45 IST | Prune old sync run logs and expired pairing codes |
| `tally-sync:prune-backups` | Daily 04:00 IST | Apply GFS retention (7d/4w/12m + pinned) while always preserving the newest verified backup |
| `tally-sync:verify-backups` | Weekly Sun 04:30 IST | Verify stored object existence, byte size, and SHA-256 integrity |

## Testing

```bash
vendor/bin/pest --testsuite="TallySync Unit Test"
vendor/bin/pest --testsuite="TallySync Feature Test"
vendor/bin/pint --test packages/OpenTally/BagistoTallySync
php artisan bagisto:translations:check
```

## Contributing & License

See [CONTRIBUTING.md](CONTRIBUTING.md) and [CHANGELOG.md](CHANGELOG.md). Released under the [MIT License](LICENSE).
