# Laravel SaaS Kit

Build a product site in a **fresh Laravel 12 application**. The kit copies marketing pages, a product catalog, Google sign-in, Stripe billing, a blog, analytics and an admin panel into your project. You edit the copied files directly.

[![Packagist](https://img.shields.io/packagist/v/n2ns/laravel-saas-kit?style=flat&label=Packagist&color=007ec6)](https://packagist.org/packages/n2ns/laravel-saas-kit)
[![Downloads](https://img.shields.io/packagist/dt/n2ns/laravel-saas-kit?style=flat&label=Downloads&color=2ea44f)](https://packagist.org/packages/n2ns/laravel-saas-kit)
[![CI](https://img.shields.io/github/actions/workflow/status/n2ns/laravel-saas-kit/ci.yml?branch=main&style=flat&label=CI)](https://github.com/n2ns/laravel-saas-kit/actions/workflows/ci.yml)
[![License](https://img.shields.io/github/license/n2ns/laravel-saas-kit?style=flat&label=License&color=64748b)](https://github.com/n2ns/laravel-saas-kit/blob/main/LICENSE)
[![Stars](https://img.shields.io/github/stars/n2ns/laravel-saas-kit?style=flat&label=Stars&color=e3b341&logo=github)](#-star-history)

[Run the starter site](#quick-start) · [Installation guide](docs/INSTALLATION.md) · [Updating an existing site](docs/TEMPLATE_MAINTENANCE.md#updating-existing-product-sites)

![Starter site homepage with pricing and blog links](docs/images/home.png)

<details>
<summary>Explore the catalog, customer dashboard and admin panel with sample data</summary>

![Starter product in the catalog](docs/images/products.png)

![Customer dashboard showing a sample subscription, credits and orders](docs/images/customer.png)

![Admin operations dashboard with sample revenue and recent activity](docs/images/admin.png)

</details>

## What You Get

- **Marketing site**: home, about, support, privacy, terms, and refund pages, with a header, footer, and error pages.
- **Products and pricing**: a product catalog with detail pages, per-product pricing and privacy pages.
- **Sign-in**: Google sign-in and Google One Tap on the web, plus token-based login for desktop apps, browser extensions, and other external clients.
- **Billing**: Stripe Checkout, subscriptions, one-time purchases, credits, and the Stripe Customer Portal.
- **Customer dashboard**: customers can see their subscriptions, orders, and account settings.
- **Blog**: multilingual posts with types, topics, search, related posts, and featured posts on the home page.
- **Admin panel**: manage users, products, plans, orders, subscriptions, blog posts, API keys, and analytics.
- **Analytics**: built-in page visit and event statistics, no third-party tracker required.
- **SEO**: sitemap, canonical URLs, alternate-language links, and structured data.
- **Languages**: English, Spanish, German, and Simplified Chinese out of the box.
- **Deployment**: production deploy script and Nginx and systemd examples.

See [Features](docs/FEATURES.md) for the technical details of each area.

## Requirements

- PHP `^8.3` and Composer 2
- Node.js 24 and npm
- A fresh Laravel 12 application (`laravel/framework` `^12.78.0`)
- MySQL, MariaDB, or PostgreSQL for production (SQLite works for local testing)

## Quick Start

> [!WARNING]
> Use a new project and a disposable local database. The installer replaces application files, the copy step overwrites `.env`, and `migrate:fresh` drops every table on the configured connection. Check the database connection before running migrations.

Create the project and set up the kit's default SQLite environment.

```bash
composer create-project laravel/laravel:^12.0 my-site
cd my-site

composer require n2ns/laravel-saas-kit
php artisan saas-kit:install --force
composer dump-autoload
cp .env.example .env
php artisan key:generate
```

After confirming that Laravel is using the new local database, seed the catalog and build the frontend.

```bash
php artisan migrate:fresh --force
php artisan db:seed --class=ReferenceDataSeeder --force
php artisan passport:keys --force

npm install
npm run build
php artisan serve
```

Open the URL printed by Artisan and visit `/products`. The English catalog should show **Starter Product**.

Before launch, replace the sample content and configure your URL, Google sign-in, Stripe and mail in [Environment Setup](docs/INSTALLATION.md#environment-setup). For external client login, follow [API Google Authentication](docs/API_AUTH.md) to create and configure the Passport client. The installed site's `NEW_SITE_CHECKLIST.md` covers the remaining launch steps.

⭐ If the starter site saved you setup time, [star Laravel SaaS Kit on GitHub](https://github.com/n2ns/laravel-saas-kit).

## Documentation

- [Installation](docs/INSTALLATION.md): install the kit and configure a new site.
- [Features](docs/FEATURES.md): what is installed, with routes, commands, and settings.
- [API Google Authentication](docs/API_AUTH.md): sign in desktop apps, extensions, and other clients.
- [Package Structure](docs/PACKAGE_STRUCTURE.md): how the package and installer are organized.
- [Template Maintenance](docs/TEMPLATE_MAINTENANCE.md): maintain the kit and update existing sites.
- [Verification](docs/VERIFICATION.md): test the kit before a release.
- [Changelog](CHANGELOG.md)

The installed site also includes its own guides: `README.md`, `NEW_SITE_CHECKLIST.md`, `DEPLOYMENT.md`, `SCRIPTS.md`, `API_AUTH.md`, and `BLOG_GUIDELINES.md`.

## More from N2NS Lab

- [Laravel Post2Site](https://github.com/n2ns/laravel-post2site) — Use this optional Laravel adapter with [n2n-post2site](https://github.com/n2ns/n2n-post2site) to preview drafts and confirm publication through MCP.
- [Laravel Site Stats](https://github.com/n2ns/laravel-site-stats) — Track visits and events for one or more sites in your own Laravel database.

## ⭐ Star History

<a href="https://www.star-history.com/#n2ns/laravel-saas-kit&amp;Date">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="https://api.star-history.com/svg?repos=n2ns/laravel-saas-kit&amp;type=Date&amp;theme=dark">
    <img src="https://api.star-history.com/svg?repos=n2ns/laravel-saas-kit&amp;type=Date" alt="Laravel SaaS Kit Star History" width="100%">
  </picture>
</a>

## License

Laravel SaaS Kit is open-source software licensed under the [Apache-2.0 license](LICENSE).

---

Built by [N2NS Lab](https://n2ns.com).
