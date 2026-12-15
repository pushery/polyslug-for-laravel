<p align="center">
  <a href="https://github.com/pushery/polyslug-for-laravel">
    <img src="https://raw.githubusercontent.com/pushery/polyslug-for-laravel/main/art/header.png" alt="Polyslug" width="100%">
  </a>
</p>

# Polyslug

[![Latest Version](https://img.shields.io/packagist/v/pushery/polyslug-for-laravel.svg)](https://packagist.org/packages/pushery/polyslug-for-laravel)
[![PHP Version](https://img.shields.io/packagist/dependency-v/pushery/polyslug-for-laravel/php.svg)](https://packagist.org/packages/pushery/polyslug-for-laravel)
[![Laravel Versions](https://badge.laravel.cloud/badge/pushery/polyslug-for-laravel?style=flat)](https://packagist.org/packages/pushery/polyslug-for-laravel)
[![License](https://img.shields.io/packagist/l/pushery/polyslug-for-laravel.svg)](LICENSE)

[![Tests: Pest 5](https://img.shields.io/badge/tests-Pest%205-8BC34A.svg)](https://pestphp.com)
![Coverage: 100%](https://img.shields.io/badge/coverage-100%25-brightgreen.svg)
![Type coverage: 100%](https://img.shields.io/badge/types-100%25-brightgreen.svg)
[![PHPStan: level 10](https://img.shields.io/badge/PHPStan-10-blue.svg)](https://phpstan.org)
[![Code style: Pint](https://img.shields.io/badge/code%20style-pint-orange.svg)](https://laravel.com/docs/pint)
![Tested on: PostgreSQL + MySQL](https://img.shields.io/badge/tested%20on-PostgreSQL%20%2B%20MySQL-336791.svg)
![Mutation: ≥85%](https://img.shields.io/badge/mutation-%E2%89%A585%25-blueviolet.svg)

**Polymorphic, multilingual routable identity for Eloquent.** Pretty URLs that are
safe to expose, safe to rename, and correct across languages — with leak-free IDs,
self-healing canonical redirects, and hreflang built in.

```
/blog/laravel-routing-explained_aB3xK
      └──────── slug ─────────┘ └id─┘
   changeable, localized, SEO-friendly   stable, opaque, resolves the model
```

A slug should be free to change. A URL should never break. Those two goals usually
fight each other. Polyslug settles the fight by splitting a URL into two independent
parts — a **human-readable slug** (pretty, per-locale, editable) and a **stable
opaque identity** (an encoded token that resolves the model). Rename the slug all you
like: the identity still resolves, and old URLs redirect themselves to the new
canonical one.

---

## Install

```bash
composer require pushery/polyslug-for-laravel
php artisan migrate
```

Mark a model as sluggable, point a route at it, and you are done:

```php
namespace App\Models;

use App\Http\Controllers\PageController;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Route;
use Polyslug\Attributes\Polyslug;
use Polyslug\Concerns\HasPolyslug;
use Polyslug\Contracts\Sluggable;

#[Polyslug(source: 'title')]
class Page extends Model implements Sluggable
{
    use HasPolyslug;
}

Route::polyslug('/pages/{page}', [PageController::class, 'show'])->name('pages.show');
```

Rename the page and the old URL `301`s to the new one, by itself.

## Why Polyslug?

- **Leak-safe IDs by default.** URLs carry an encoded token, not `/pages/1523`. No
  exposed row counts, no enumerable primary keys. The default encoder issues a random,
  unguessable token per row — the only shipped encoder that makes that claim true end to
  end. The choice is yours, though: Sqids, UUID, ULID, the raw key, or your own.
- **URLs as short as you want them.** The URL is `{slug}_{token}` by default, and both
  halves are yours to drop or shrink: `slugless: true` makes it the token alone
  (`/lists/k3f9dlq7`), `idLess: true` makes it the slug alone, and the token's length and
  alphabet are settings — per application or per model. A length that runs out of tokens
  widens by a character instead of failing, so a short one is a real choice. Need the
  shortest URL there is? A counted scheme hands out `0`, `1`, … `z`, then `00`.
- **Self-healing URLs.** Rename freely. A stale slug on a `GET`/`HEAD` request is
  `301`-redirected to the current canonical URL automatically — no redirect tables to
  hand-maintain, no dead links, no lost link equity.
- **Multilingual, with hreflang built in.** One slug per locale, and a
  reciprocal `hreflang` set (plus `x-default`) generated from the **same** resolver
  that builds your canonical URL — so they can never drift apart.
- **Polymorphic routing.** Serve every content type — pages, articles, products —
  through a single `{type}/{polyslug}` route and one registry.
- **Stable resolution.** Route-model binding decodes the identity, not the slug, so
  a mistyped or outdated slug still finds the right model (then redirects). An unknown
  or malformed token is a clean `404` — never a fuzzy match.
- **Scoped uniqueness.** Uniqueness can be scoped per tenant, per locale, per
  category — whatever columns you name.
- **History, events & immutability.** Superseded slugs are kept so old URLs keep
  resolving; a `SlugChanged` event fires on every change; slugs can be frozen.
- **Writes its own `<head>` via `laravel/head`.** Install Laravel's `<head>` package and
  `Head::polyslug($model)` fills in the canonical URL, the `hreflang` set, the Open Graph
  locales and a `robots` directive for models your visibility gate hides. Optional —
  Polyslug requires nothing beyond slim `illuminate/*` components either way.
- **Proven on the databases you deploy to.** The one-current-slug guarantee ships as a
  functional partial unique index on PostgreSQL and SQLite and as generated key columns on
  MySQL — two genuinely different mechanisms, and the suite proves both against real
  PostgreSQL 18 and MySQL 8.4 servers rather than inferring one from the other.

## URL examples

| URL | Setting | Suits |
|---|---|---|
| `/blog/laravel-routing-explained_k3f9dlq7x2mv8bnc` | `#[Polyslug(source: 'title')]` | articles and products that get renamed |
| `/en/products/red-shirt_k3f9dlq7x2mv8bnc` and `/de/products/rotes-hemd_k3f9dlq7x2mv8bnc` | a slug per locale and `'locale' => ['source' => 'route']` | multilingual shops: the slug follows the language, the token after `_` stays |
| `/s/x7k2m9q` | `#[Polyslug(slugless: true, encoderOptions: ['length' => 7])]` | link shorteners, share links, QR codes |
| `/about-us` | `#[Polyslug(source: 'title', idLess: true)]` | CMS pages whose name is the address |
| `/docs/getting-started/installation` | `idLess: true`, `scope: 'parent_id'` and `polyslugParent()` | documentation trees and category hierarchies |

Each one with its route and what it suits: [Configuration examples](https://docs.pushery.com/polyslug-for-laravel/configuration-examples).

## Documentation

**Full docs at [docs.pushery.com/polyslug-for-laravel](https://docs.pushery.com/polyslug-for-laravel/).**

- [Installation](https://docs.pushery.com/polyslug-for-laravel/installation) — requirements, the migration, publishing
- [Quick start](https://docs.pushery.com/polyslug-for-laravel/quick-start) — a sluggable model and a self-healing route
- [Configuration examples](https://docs.pushery.com/polyslug-for-laravel/configuration-examples) — the URL a blog, a multilingual shop, a link shortener and a CMS get, and the settings behind each
- [Features](https://docs.pushery.com/polyslug-for-laravel/features) — encoders, hreflang, nested paths, sitemaps, short links
- [laravel/head](https://docs.pushery.com/polyslug-for-laravel/features/laravel-head) — canonical URL, hreflang and indexability in Laravel's `<head>` package
- [Recipes](https://docs.pushery.com/polyslug-for-laravel/recipes) — twelve app shapes wired end to end
- [Reference](https://docs.pushery.com/polyslug-for-laravel/reference/configuration) — every config key, option, command, event and contract

## Requirements

- PHP 8.4+ (tested on 8.4.27, 8.5.x and 8.6.x)
- Laravel 13+ — 13.17+ only for the optional `laravel/head` integration, which is that
  package's own floor, not Polyslug's
- PostgreSQL 18+, MySQL 8.4+, or SQLite — the uniqueness guarantees are enforced natively on
  each, and the full suite runs against all three, tested on PostgreSQL 18.7 and
  MySQL 8.4.13. PostgreSQL and MySQL 8.4 are the databases Laravel Cloud runs (serverless
  Postgres and MySQL 8.4 LTS).
- The `bcmath` or `gmp` extension, only if you use `SqidsEncoder`

## Security

Please review the [security policy](SECURITY.md) and report vulnerabilities
privately rather than opening a public issue.

## Built by PUSHERY

This package is built and maintained by [PUSHERY](https://www.pushery.com) — a
Berlin-based studio building Laravel applications, SaaS products, and open-source
tools.

Building a Laravel UI? [WireKit](https://www.wirekit.app) is PUSHERY's open-source
Livewire component kit.
Browse the rest of our work at [pushery.com](https://www.pushery.com).

## License

The MIT License (MIT). See [LICENSE](LICENSE) for details.
