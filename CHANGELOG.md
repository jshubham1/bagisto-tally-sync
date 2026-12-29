# Changelog

All notable changes to `opentally/bagisto-tally-sync` will be documented in this file. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [1.0.0] - 2026-12-29

### Added

- Full Concord Contract, Model, Proxy, and Prettus L5 Repository architecture with 23 multi-database `tally_*` migrations tested across MySQL 8.0+, MariaDB 10.11+, and PostgreSQL 16+.
- Stateless OpenTally Wire Protocol v1.1 API (`/api/tally-sync/v1/*`) featuring Crockford Base32 one-time pairing codes with tiered rate limiting, dual-credential zero-downtime token rotation, Authenticate-then-Decompress HMAC-SHA256 verification, Redis nonce replay protection, and 16 MB streaming gzip inflation guards.
- Seven Livekeeping-parity Admin Hubs: Tally Pulse 360° Dashboard with Chart.js comparative series, 1-Click Connector & Pairing Console with 4-point diagnostics, Billing & 14-Type Voucher Composer with Dr/Cr dry-run preview, Quotations & Approvals, Financial/Inventory/GST Reports Hub (35+ authoritative XML snapshots and SQL drill-downs), Live Stock & Opt-In Catalog SKU Bridge (Admin-only price override default), Parties 360° with customizable-slab ageing & WhatsApp/Email auto-reminders, and Encrypted Cloud Backups with Multi-Company Team RBAC.
- Pure-PHP signed `int64` currency engine (`PaiseFormatter`) with `PHP_INT_MIN` boundary safety, Indian lakh/crore grouping, and zero `ext-bcmath` requirement.
- Scoped 3-locale translation engine (`en`, `hi_Latn` Hinglish, `hi_IN` Hindi Devanagari) preserving Bagisto's global `vee-validate` and EAV safety, plus DomPDF (`en`/`hi_Latn`) and mPDF (`hi_IN`) document rendering and 80mm/58mm thermal slip generation with dynamic NPCI UPI QR codes and NIC offline e-Way Bill JSON exports.
- Vendor-neutral host adapter contracts (`GstRateFormatterContract`, `TallyNotifierContract`, `TallyCatalogBridgeContract`) and five domain lifecycle events (`TallyAgentOffline`, `TallyBackupVerified`, `TallyOutboxAcknowledged`, `TallyStockSynced`, `TallyVouchersSynced`).
- Idempotent Sandbox demo seeder command (`php artisan tally-sync:seed-demo` and `--clean`) for zero-setup demos and staff training.
- Eight scheduled and utility Artisan commands (`check-heartbeats`, `dispatch-reminders`, `send-daily-digest`, `generate-monthly-report`, `prune-logs`, `prune-backups`, `verify-backups`, `seed-demo`).
- Standalone GitHub Actions multi-DB CI workflow (`mysql:8.0`, `mariadb:10.11`, `postgres:16`), Pest unit/feature test suites, and Playwright desktop/mobile E2E verification suite.

### Fixed

- Formatted open-ended overdue ageing slab column headers (`120_plus`, `90_plus`, etc.) as `120+d` and `90+d` via `AgeingService::formatSlabLabel()` instead of rendering `120-plusd` on the Receivables & Payables Ageing table.
