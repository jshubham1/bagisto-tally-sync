# Contributing to OpenTally Bagisto Tally Sync

Thank you for contributing to `opentally/bagisto-tally-sync`. This package is a 100% clean-room MIT-licensed Bagisto 2.5 extension designed to run cleanly across any Bagisto storefront without host-specific coupling.

## Local Development Setup

Clone or mount this package inside a Bagisto 2.5 installation under `packages/OpenTally/BagistoTallySync`, register `OpenTally\BagistoTallySync\Providers\ModuleServiceProvider::class` in `config/concord.php`, and run `php artisan migrate`.

To explore every Admin hub immediately without a live Windows Tally installation, seed the built-in Sandbox demo company and clean it up afterward:

```bash
php artisan tally-sync:seed-demo
php artisan tally-sync:seed-demo --clean
```

## Architecture & Coding Standards

- Keep the package strictly vendor-neutral. Never import host application classes or hardcode store names, domains, or business-specific labels anywhere in `src/` or `tests/`.
- Follow Bagisto's Concord Contract, Model, Proxy, and Prettus L5 Repository anatomy for every persistent entity.
- Run Laravel Pint (`vendor/bin/pint --preset=laravel --test`) before opening a pull request.
- Order class members consistently: constants, properties, constructor, public methods, protected methods, and private methods, with each visibility in one contiguous block.
- Add concise docblocks (capitalized sentence ending in a full stop, two lines at most) to every constant, property, and method regardless of visibility. Do not add class-level docblocks.
- Keep method bodies free of inline comments in PHP, Blade, JavaScript, and TypeScript. Extract well-named helper methods when logic needs explanation.
- Format conditions with more than one `&&` or `||` clause across multiple lines with the boolean operator leading each continuation line.

## Multi-Database Compatibility

Every query, migration, and upsert must pass on MySQL 8.0+, MariaDB 10.11+, and PostgreSQL 16+.

- Use Bagisto's `db_grammar()` helper instead of engine-specific SQL functions or literal `like` operators.
- Use `upsert()` targeting real unique indexes rather than catching constraint violations inside a transaction, because PostgreSQL aborts the active transaction on any failed statement.
- Normalize empty strings in model mutators (via `NormalizesEmptyStrings`) rather than controllers.

## Three-Locale Translation Parity

Every key in `src/Resources/lang/en/app.php` must exist with identical placeholder tokens (`:amount`, `:company`, `:count`, etc.) in both `src/Resources/lang/hi_Latn/app.php` and `src/Resources/lang/hi_IN/app.php`. Hinglish (`hi_Latn`) runs strictly inside the scoped `TallyLocale` / `@tallyLang` helper so Bagisto's global `vee-validate` and EAV locale remains `en`.

Run `TranslationsParityTest` after any language edit:

```bash
vendor/bin/pest packages/OpenTally/BagistoTallySync/tests/Unit/TranslationsParityTest.php
```

## Running the Quality Gates

All checks below must pass cleanly before submitting a pull request:

```bash
vendor/bin/pint --test packages/OpenTally/BagistoTallySync
vendor/bin/pest --testsuite="TallySync Unit Test"
vendor/bin/pest --testsuite="TallySync Feature Test"
php artisan bagisto:translations:check
cd packages/OpenTally/BagistoTallySync/tests/e2e-pw && npx tsc --noEmit
```

## Security Disclosures

Please report suspected vulnerabilities in HMAC signing, pairing code validation, encrypted backup handling, or RBAC enforcement privately via GitHub Security Advisories rather than opening a public issue.
