# Core Development Overview

> Verified against Magna core 1.7.6 and Plugin SDK 1.9.0 (2026-12-26).

This section is for contributors (and their AI coding agents) changing **Magna core** — the repository at `github.com/Magna-CMS/Magna`. If you are building a plugin or theme, you do not need any of this; use the plugin and theme guides instead.

Stack: Laravel 13, PHP 8.3+ (CI runs 8.3 and 8.4), Filament 5 admin panel, Pest 4, PHPStan level 9 (Larastan), Pint. SQLite for development and tests; MySQL and PostgreSQL in production — every migration must run on both.

## Repository layout

```
src/Magna/        the whole core, namespace Magna\  (kernel written as if it were a package)
app/              Laravel skeleton only — two scaffold files, nothing of substance
config/           site-owned config; config/defaults/ is NOT where core defaults go (see below)
database/         migrations, factories, seeders
routes/           skeleton routes; module routes live inside their module
resources/        skeleton assets only — core views do NOT live here
tests/            Pest suite (Unit, Feature, Architecture guardrails)
bin/              release tooling and CI helpers (PHP scripts)
docs/             maintainer documents; gitignored (not in the public repo)
themes/           first-party design work; gitignored
plugins-dev/      local plugin development; gitignored
benchmarks/       k6 performance harness
.githooks/        tracked git hooks (commit, push)
.github/workflows CI, release, benchmark
```

### `src/Magna` modules

Code is organised by **domain module**, not technical layer. Each module owns its controllers, models, services, views and routes for one bounded concern (migrations live in the root `database/migrations/`), and registers itself through a service provider wired from `MagnaServiceProvider`. Prefer adding a module over widening one.

| Module | Responsibility |
|---|---|
| `AccountCentre` | The panel's account/licence hub for the site owner |
| `Admin` | Filament panel: pages, resources, widgets, `AdminPanelProvider`, panel path switcher |
| `Audit` | Audit log model, listeners, console commands |
| `Auth` | Sessions, 2FA, RBAC (`HasRoles`, `PermissionRegistry`), API keys and tokens, captcha, login |
| `Backup` | Backup runs, restore, destinations, run-outcome recording |
| `Blocks` | Block editor (Livewire), block registry, block document validation and rendering |
| `Config` | Core's shipped config defaults (`Config/defaults/`) |
| `Content` | Content types, entries, revisions, field types, schema registry |
| `Delivery` | Public read API: query builder, ETag/response cache, OpenAPI generation |
| `Errors` | Branded error pages, database-unavailable handling |
| `Frontend` | Frontend page registry and data providers for plugin-served pages |
| `Install` | Web installer, requirement checks, `.env` writer |
| `Licensing` | Licence client and enforcement, package download and extraction |
| `Management` | Authenticated write API (`ManagementController` and its subclasses) |
| `Marketplace` | Composer-driven plugin install jobs and progress |
| `Media` | Uploads, ingestion, conversions, media picker |
| `Notices` | Dashboard notices |
| `Notifications` | Deferred notification dispatch |
| `Plugins` | Discovery, lifecycle (`PluginManager`), boot order, security guard, route/content-type sync |
| `Privacy` | Personal-data export/erase contracts and commands |
| `Settings` | Typed DB-backed settings classes, repository, codec, change logger |
| `Support` | Small cross-cutting utilities (`Runtime`, `AtomicFile`, `ZipEntryGuard`, …) |
| `System` | System health collection |
| `Testing` | Base classes shipped for plugin tests |
| `Themes` | Theme assets, content import/removal, audit |
| `Updater` | One-click core update: kernel, engine hand-off, owned-path list |
| `Users` | `Magna\Users\User` and user management |
| `Webhooks` | Webhook dispatch, delivery, jobs |

Models live **inside their module** (`Magna\Users\User`, `Magna\Content\Entry`), never in `app/Models`.<!-- doc-lint-ignore: app/Models --> Primary keys are ULIDs (`HasUlids`, `foreignUlid()->constrained()` with an explicit `onDelete`). Content history is kept in `Revision`, not soft deletes.

### Plugin contracts live in the SDK

The extension contracts a plugin implements (`RegistersBlocks`, `RegistersAdminResources`, `RegistersSettingsPages`, `RegistersCommands`, `ExtendsEntryForm`, `SiteKitSection`, …) are in the separate **`magna-cms/plugin-sdk`** package (namespace `Magna\Contracts`), resolved from Packagist and found under `vendor/magna-cms/plugin-sdk/src`. Core consumes them; it does not define them. See [public-api-and-releases.md](public-api-and-releases.md).

### Tests layout

```
tests/Unit/                      pure unit tests (incl. Release/ for build-script logic)
tests/Feature/<Module>/          mirrors src/Magna/<Module>
tests/Feature/Architecture/      the guardrails — see guardrails-and-gates.md
tests/Support/                   shared helpers, incl. CloneScanner (duplication detector)
tests/Fixtures/, tests/stubs/    fixture data
tests/bootstrap.php              runs before the framework boots; pins the test database
tests/Pest.php, tests/TestCase.php
```

`phpunit.xml` declares four suites: `Unit`, `Feature`, `Plugins` (everything under `plugins-dev/*/*/tests`) and `FirstPartyPlugins` (named first-party plugin directories, used by release gates). A plain clone has no `plugins-dev/`, so run `Unit,Feature` — that is exactly what CI runs.

### Things that are gitignored on purpose

- `plugins-dev/` — each plugin there is its **own git repository**. Never stage anything inside it from a core commit, and never use `git add -A` / `git add .` in core; add explicit paths.
- `themes/` — first-party design work. Architecture tests that inspect it skip loudly when it is absent.
- `public/build/`, `build/` (analyser caches), `downloads/` (release archives), `.env`.

## Setting up a dev checkout

```bash
git clone <your-fork-url> magna && cd magna
composer install
cp .env.example .env
php artisan key:generate
touch database/database.sqlite
php artisan migrate
git config core.hooksPath .githooks      # activate the tracked hooks
npm install && npm run build             # only needed to render the panel (see below)
```

A plain clone resolves every dependency from Packagist, including `magna-cms/plugin-sdk`. No path repositories are needed to build, test or run core.

Notes:

- `composer install` also runs `git config core.hooksPath .githooks` for you; running it explicitly is harmless. `composer setup-hooks` does the same.
- The hooks need a PHP binary. They use `git config hooks.php`, then `php` on `PATH`, then well-known local installs. If none is found:
  ```bash
  git config hooks.php /path/to/php
  ```
- The panel renders through `@vite`; a request to any panel page fails without a built manifest. If a frontend change does not show, run `npm run build` (or `npm run dev`).
- `composer setup` bundles install + `.env` + key + migrate + npm build.
- `composer dev` runs server, queue listener, log tail and Vite together.

### Working on the SDK at the same time

Only if you are changing the SDK itself: point Composer at a local SDK clone with a path repository, and **do not commit** the resulting `composer.json` / `composer.lock` changes. The committed files must keep resolving the SDK from Packagist.

```bash
composer config repositories.magna-sdk path ../magna-plugin-sdk
composer require magna-cms/plugin-sdk:@dev
# when finished:
composer config --unset repositories.magna-sdk
git checkout composer.json composer.lock
```

## The test database is always SQLite, in memory

The suite runs on SQLite `:memory:` — everywhere, always, by design.

`tests/bootstrap.php` runs before `vendor/autoload.php` and before Laravel exists. It does two things:

1. **Refuses to run at all if `bootstrap/cache/config.php` exists.** A cached config is a plain array: config files are never evaluated, so `env()` overrides in `phpunit.xml` silently do nothing and the suite would connect to whatever database was cached. That exact condition once let `RefreshDatabase` drop a development database. The fix is `php artisan config:clear`.
2. **Pins** `APP_ENV=testing`, `DB_CONNECTION=sqlite`, `DB_DATABASE=:memory:`, `DB_URL=` into `putenv()`, `$_ENV` and `$_SERVER`, so nothing a workflow, `.env`, or exported variable can say reaches the suite.

Consequences you must know:

- **No gate in this project can see a MySQL- or Postgres-specific defect.** CI does not vary the database; do not add a `db:` matrix that claims otherwise (a unit test fails if a workflow claims a driver the suite does not use). Real multi-driver coverage would be its own task, starting with a narrow, explicit escape hatch in `tests/bootstrap.php`.
- Because SQLite is lenient, an architecture test scans migrations for the one defect class it hides: a `NOT NULL` `timestamp()` column with no default, which MySQL rejects (`1067 Invalid default value`). Use `dateTime()`, or make the column nullable, or give it a default.
- Run the suite serially. Never `--parallel`: Laravel's parallel testing needs per-worker database names, which `:memory:` cannot express, and several suites share filesystem and registry state.
- `phpunit.xml` sets `memory_limit` to 2G because the whole suite runs in one process. Grow it with the suite; a memory-exhaustion fatal in an unrelated test is the symptom.

## Daily commands

```bash
php artisan config:clear && vendor/bin/pest tests/Feature/Content     # a narrow run
vendor/bin/pest --filter="name of the test"
vendor/bin/pest tests/Feature/Architecture                            # the guardrails (~1 min)
vendor/bin/pint --dirty                                               # fix style on changed files
vendor/bin/pint --test                                                # check the whole project
vendor/bin/phpstan analyse --memory-limit=1G                          # level 9, project-wide
composer check                                                        # pint, phpstan, tests, psalm taint, audit
```

Where to go next:

- [coding-standards.md](coding-standards.md) — how code is shaped here.
- [guardrails-and-gates.md](guardrails-and-gates.md) — the automated rules and the gates that run them.
- [public-api-and-releases.md](public-api-and-releases.md) — what you must not break, and how releases ship.
