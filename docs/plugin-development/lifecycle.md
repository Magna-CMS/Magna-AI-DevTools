# Plugin lifecycle

> Verified against Magna core 1.7.6 and Plugin SDK 1.9.0 (2026-12-26).
> SDK reference:
> `vendor/magna-cms/plugin-sdk/docs/02-building-plugins/20-plugin-lifecycle.md`.

## States

A plugin on disk is **discovered**, not active. The `plugins` database table
holds enabled/disabled state and the recorded version/path. The CLI is the
source of truth for transitions:

| Command | Effect |
|---|---|
| `magna:plugin:list` | Every discovered plugin + state |
| `magna:plugin:enable <name>` | Validates manifest, checks dependencies, runs migrations, registers permissions, boots |
| `magna:plugin:disable <name>` | Disables; **refused** if another enabled plugin `requires` it; data preserved |
| `magna:plugin:install <name>` | Install + enable (Composer package already required) |
| `magna:plugin:uninstall <name> [--purge]` | Removes record; `--purge` drops declared tables/content types (irreversible) |
| `magna:plugin:info <name>` | Metadata, dependencies, status |
| `magna:plugin:doctor` | Health: files present, autoload OK, dependencies satisfied, record drift |

`list`, `info` and `doctor` query the application database and fail on a site
that is not installed yet (no database). `magna:plugin:validate` does not need
one.

## Boot

On each request, `PluginManager` boots enabled plugins in dependency order
(`DependencyResolver`, from manifest `requires`). Inside the entry class:

- The entry class (`Magna\Plugins\Plugin`) has no-op hooks you override:
  `register()` (container bindings), `boot()` (runtime wiring), `enable()` /
  `disable()` (one-off work on state change), and
  `public function upgrade(string $from, string $to): void` — `$from`/`$to`
  are **core** versions; called once per core update for enabled plugins,
  after plugin migrations.
  `getManifest()` and `getBasePath()` give the plugin its own manifest and
  directory.
- Capability methods (`adminResources()`, `commands()`, …) are called by core
  at the right point — keep them cheap: return class lists, do not do work.

## Migrations

Live in `database/migrations/` and run on enable. They must be reversible
(`down()` implemented) and must only touch the plugin's own prefixed tables.
Magna runs on MySQL and PostgreSQL in production; migrations must work on
both. Index names: keep under the identifier limits (64 chars MySQL/MariaDB,
63 PostgreSQL) — long auto-generated index names fail on MariaDB (error 1071)
and are silently truncated (possibly colliding) on PostgreSQL, while passing
on SQLite in development. Name indexes explicitly.

## Permissions

Declared in the manifest, registered on enable, removed on uninstall. In code:

```php
Gate::authorize('blog.posts.manage');
```

Every public management action authorizes itself — no implicit middleware
assumption, no Policy classes.

## Known trap: path-copied plugins

Copying plugin files directly onto a server (instead of installing through the
panel/Composer) never updates the `plugins` table record: the recorded version
goes stale, the panel shows a bogus "Update now", and boot guards may trip.
Fix: `magna:plugin:disable` then `magna:plugin:enable` re-syncs the record.
