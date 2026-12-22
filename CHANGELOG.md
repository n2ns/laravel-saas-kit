# Changelog

All notable changes to Laravel SaaS Kit are documented in this file.

## [Unreleased]

### Security

- Raised Composer dependencies to releases without known security advisories: Laravel 12.78, Filament 5.12.7, Cashier 16.12, Passport 13.14, and league/commonmark 2.11.1, with Symfony 7.4.27 and Guzzle 7.19.1 resolved through them. Existing sites: raise the same constraints in `composer.json`, run `composer update`, then `composer audit`.

### Changed

- Update the template's npm packages: axios 1.23 and laravel-vite-plugin 3.2.2.

## [0.3.0] - 2026-12-23

Existing sites: copy the changed template files, run the three new `2026_12_23_*` migrations, restart the queue workers, and add the `checkout.session.async_payment_succeeded` event to the Stripe webhook endpoint.

Not verified for this release: the new migrations on MySQL and MariaDB, and the billing changes against the live Stripe API (the tests use mocks). Try both on a staging site before upgrading production.

### Security

- Banning a user now also ends their web session, blocks Google sign-in on the web and the admin panel, and rejects their API keys. Before, only API logins and one-time login links checked the ban.
- `POST /site-events` is limited to 120 requests per minute per IP.
- The output of `seed-data:export` under `database/seeders/data` is ignored by git, and the command warns that it contains user data and secrets.

### Fixed

- Subscriptions read the billing period from the subscription item, where Stripe API 2025-03-31 and later report it. Choosing "cancel at period end" no longer ends access immediately, and period end dates are filled in.
- Renewal invoices create orders with Stripe API 2025-03-31 and later.
- `checkout.session.completed` is retried when Stripe or the database fails, instead of being marked as processed without an order.
- Changing the plan in Stripe updates the local plan, and subscription events that arrive late no longer restore an older state.
- Lifetime purchases grant access: they create a local subscription without an end date, so license checks, the token `plan` claim, and the dashboard see them. A migration adds it for earlier purchases that were not refunded.
- Fully discounted checkouts are fulfilled.
- Checkouts with delayed payment methods, such as SEPA Direct Debit, are fulfilled when the payment succeeds.
- Full refunds withdraw unused credits and cancel the subscription in Stripe as well, and refunds of subscription payments find their order through the Stripe invoice. A refund that arrives before its order exists creates the order first.
- Order amounts use the correct minor unit for zero-decimal and three-decimal currencies.
- Deleting a user or plan keeps its orders, and a payment gateway with orders cannot be deleted. Before, all three deleted the orders.
- `/products` and `/get-started`, and the admin panel, work on PostgreSQL.
- Access analytics count visits per country, match social and search referrers by domain (`microsoft.com` no longer counts as `t.co`), and count repeated visits on SQLite.

### Changed

- The product name is written "Laravel SaaS Kit" everywhere: README, documentation, command output, starter copy in all four locales, the badge, and the `.env.example` defaults for `APP_NAME` and `COMPANY_NAME`. Existing sites keep the names in their own `.env`.
- Update the template's npm packages: Vite 8.4, axios 1.22, Alpine.js 3.17.6, lucide 1.95, and concurrently 10.1.
- Page visits are recorded after the response is sent and with fewer queries, and the home page loads its products once.
- `scripts/deploy-production.sh` leaves the site in maintenance mode when a step fails, instead of bringing a partial release online. The next successful run brings the site back.
- Template tests cover billing, bans, API tokens, analytics, and the product pages; package tests run the installer; CI also runs the template tests on PostgreSQL.

## [0.2.2] - 2026-11-20

### Added

- The template ships `public/favicon.svg` and declares it, with `favicon.ico`, in the main layout and the 404 and 503 pages.
- The footer credits Laravel SaaS Kit (GitHub repository) and N2NS Lab (n2ns.com), translated in all four locales.

### Changed

- New orange layered icon and logo (`favicon.ico`, `favicon-512.png`, `favicon-120.png`).
- The header shows the site name (`APP_NAME`) next to the logo, drops the Home link (the logo already links home), and moves About to the end of the menu.
- `.env.example` now defaults `APP_NAME` and `COMPANY_NAME` to `SaaS Kit`.
- Views, the subscription email, the 503 and 404 pages, Open Graph `og:site_name`, and the structured data organization name now use `APP_NAME` instead of a hard-coded "SaaS Starter"; the unused `messages.meta.site_name` translation was removed. Starter copy in translations, `llms.txt`, badges, and seed data now says "SaaS Kit".

### Removed

- Removed the Sitemap link from the footer; `php artisan sitemap:generate` still writes `public/sitemap.xml`, and `/robots.txt` still points to it.

## [0.2.1] - 2026-11-20

### Security

- The template's `package.json` overrides `postcss-selector-parser` for `@tailwindcss/typography` to `^6.1.6`, fixing GHSA-rj75-hqrm-r3gf; `npm audit` now reports no vulnerabilities, and the built CSS is unchanged.

## [0.2.0] - 2026-11-20

### Added

- PostgreSQL support. Catalog and blog search no longer use MySQL-only SQL, match case-insensitively on PostgreSQL, and keep fulltext matching when a searched column is empty, blog pin ordering no longer compares a boolean with an integer, and `seed-data:export` and `SeedDataSeeder` (with `database:restore-local` and `database:restore-seed-data`) work on PostgreSQL.

### Changed

- Raised Composer dependencies to their newest releases that still support Laravel 12 and PHP 8.3, including Laravel 12.73, Filament 5.11, Cashier 16.11, Passport 13.12, and Socialite 5.33. `laravel/tinker` stays on 2.x because the Laravel 12 skeleton requires it, and `phpunit/phpunit` stays on 12.5.33 because Pest 4.7.8 conflicts with newer releases.
- Raised the template's npm dependencies to their newest releases, including Vite 8.3.8 and Tailwind CSS 4.3.5. The refreshed lock file no longer includes the vulnerable `follow-redirects` release.

### Removed

- Removed the built-in legacy MCP publishing routes (`/api/v1/mcp/*`), their controller, and the `SAAS_KIT_LEGACY_MCP_ROUTES` switch.
- Removed the Post2Site integration guide and smoke script. The kit does not depend on any publishing package; the README now only suggests `n2ns/laravel-post2site` as an optional add-on.

### Fixed

- Documentation no longer describes product guides, product articles, or `content_scope`, which the template does not provide.
- Quick Start, installation, verification, and CI now run `ReferenceDataSeeder` so the starter product and plans exist.
- The `--force` replacement list now includes `deploy`.
- Restored the day count, revoked-session count, and weekly usage numbers in admin messages that rendered as `{}`.
- Updated template tests to the English admin labels, so the installed test suite passes again.
- `scripts/lint-php.php` now skips `vendor` and `node_modules` on Windows.
- `ReferenceDataSeeder` reads the starter Stripe IDs from `config/services.php`, so they are no longer stored as empty values when the configuration is cached.
- `/robots.txt` is now rendered with a `Sitemap:` URL based on `APP_URL` instead of a static file pointing to `http://localhost:8000`; the Nginx example passes it to Laravel.
- The admin panel uses the site's default locale instead of forcing `zh_CN` alongside English admin labels.
- Removed the unused `ADMIN_PASSWORD` entry from `.env.example`.
- Catalog search no longer throws on SQLite; it skips the fulltext branch there, as blog search already did.
- `config/database.php` uses `Pdo\Mysql::ATTR_SSL_CA` instead of the `PDO::MYSQL_ATTR_SSL_CA` constant deprecated in PHP 8.5.
- `scripts/check-template-sync.sh` now anchors its exclusions to the template root, so `config/services.php` is compared instead of being skipped along with `bootstrap/cache/services.php`.

## [0.1.0] - 2026-06-24

### Added

- Initial installable Composer starter kit for fresh Laravel 12 SaaS/product websites.
- Included the maintained SaaS Starter under `stubs/root`.
- Added installer command `saas-kit:install`.
- Added documentation for installation, package structure, template maintenance, Post2Site integration, verification, and deployment handoff.
- Added Composer package checks, local installation smoke coverage, and archive hygiene.
