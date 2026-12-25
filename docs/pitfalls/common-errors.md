# Common errors and how to fix them

> Verified against Magna core 1.7.6 and Plugin SDK 1.9.0 (2026-12-26).
> Field-tested failure modes from building and shipping production Magna
> plugins and themes (core 1.4–1.7). Each entry: symptom, cause, fix.

## Installation and packaging

### Plugin installs on Windows but breaks on Linux — "entry class not found"
- **Cause:** zip built with PowerShell `Compress-Archive`, which writes
  backslash entry paths. Linux extracts `src\Plugin.php` as one filename.
- **Fix:** build zips with PHP `ZipArchive` and forward-slash entry names.
  See `plugin-development/packaging.md`.

### Marketplace install rolls back immediately
- **Cause:** `magna.json` `version` differs from the git tag being installed.
- **Fix:** make them equal and publish a NEW tag. Never force-move a tag —
  Packagist will not re-read it.

### Catalogue shows wrong compatibility for a released version
- **Cause:** the default branch's `magna.json` was already bumped for the next
  dev cycle (new `version` or `compat.magna`) when the release went out.
- **Fix:** keep the default branch's `magna.json` release-accurate; do dev
  work on a branch.

### "requires magna-cms/plugin-sdk ^1.9, found 1.8" on install
- **Cause:** plugin's composer.json requires a newer SDK than the host core
  ships. The SDK is core-owned; plugins cannot upgrade it (`-W` is not used
  on plugin installs).
- **Fix:** require `magna-cms/plugin-sdk: ^1.0` (or the oldest minor that has
  what you need) and gate real compatibility with `compat.magna`.

### Plugin missing from "Add new" in the panel
- **Cause A:** it is already installed (installed plugins are excluded from
  the add-new catalogue).
- **Cause B:** the marketplace catalogue is cached (up to about an hour).
- **Fix:** check `magna:plugin:list`; otherwise wait for or clear the
  catalogue cache.

## Runtime and lifecycle

### Panel shows "Update now" for a version already on disk; boot guard trips
- **Cause:** plugin files were copied onto the server by path instead of
  installed; the `plugins` table record still holds the old version/path.
- **Fix:** `php artisan magna:plugin:disable <name>` then
  `magna:plugin:enable <name>` — re-syncs the record.

### Cannot disable a plugin — "required by …"
- **Cause:** another enabled plugin lists it in `requires`.
- **Fix:** disable the dependent first. This is intended; do not work around
  `DependencyResolver`.

### Migration passes locally (SQLite) but fails in production on MySQL/MariaDB (error 1071, identifier too long) or PostgreSQL
- **Cause:** Magna runs in production on BOTH MySQL and PostgreSQL, and SQLite
  hides what they reject: index names over the identifier limit (64 chars
  MySQL, 63 PostgreSQL — Postgres silently truncates, so two long names can
  collide), indexed string columns too wide for MySQL's key-length limit,
  `NOT NULL` `timestamp()` columns without a default (MySQL error 1067), and
  type strictness PostgreSQL enforces (comparing text to integer, boolean
  vs 0/1, case-sensitive `LIKE`).
- **Fix:** name indexes explicitly and short; limit indexed `string` lengths
  (e.g. `string('handle', 191)`); use `dateTime()` or a nullable/default
  timestamp; use query-builder methods instead of raw driver SQL. Test
  migrations and key queries against both MySQL and PostgreSQL before
  release — the test suite runs SQLite only.

### Renamed plugin: tests silently stop running, data looks lost
- **Cause:** identity is the manifest `name`, not the folder. Renaming
  changes database rows, permission prefixes and test discovery keys.
- **Fix:** treat a rename as an identity migration: migrate the `plugins`
  record and permission keys explicitly; never just move the folder.

### Settings value "doesn't save" or reverts
- **Cause:** value put in `.env`/config instead of a Settings class, or the
  settings cache not invalidated after a direct DB write.
- **Fix:** use the typed Settings class API (`SomeSettings::get()` / save
  through the repository) — never write the `settings` table directly.

## Themes

### Theme install or update fails, or installs under the wrong identity
- **Cause:** `theme.json` `name` does not equal the package name/directory.
- **Fix:** make them identical (`vendor/package`).

### Stale views after a theme update
- **Cause:** compiled Blade views keyed by file mtime; zip extraction can
  preserve old mtimes.
- **Fix:** update through the theme updater (which re-stamps the mtimes of
  views under the replaced theme directory; it does not clear compiled views)
  or run `php artisan view:clear` after manual deploys.

### `magna:theme:check` fails on "restricted view rules"
- **Note:** the command comes from the Pages plugin (`magna-cms/pages`), not core.
- **Cause:** a theme view calls `app()`, queries a model, or contains
  business logic.
- **Fix:** move data fetching into a component/page class or a block data
  source; views stay presentational.

### Published page changes do not appear for visitors
- **Cause:** an edge CDN caches guest HTML.
- **Fix:** verify with a cache-busting query string (`?cb=123`); purge the
  CDN by hostname, or lower the HTML edge TTL.

## Quality gates

### Scaffolded `tests/ManifestTest.php` fails after raising `compat.magna`
- **Symptom:** `test_manifest_is_valid` fails on the last assertion once the
  manifest says e.g. `"magna": "^1.7"`.
- **Cause:** the scaffold (core 1.7.6) hardcodes
  `isCompatibleWith('1.0.0')`, which only suits the default `^1.0`.
- **Fix:** assert against the core version you run on. Inside a Magna app use
  `\Magna\MagnaServiceProvider::VERSION`; if the test must also run without
  core, use a literal version inside your constraint (e.g. `'1.7.6'`).

### PHPStan reports impossible errors (e.g. "return statement is missing" on a one-line return) only in a second checkout
- **Cause:** the second checkout's `.env` points `DB_DATABASE` at another
  checkout's SQLite file; the app boots and autoloads plugin classes from the
  OTHER checkout's paths while phpstan analyses this one.
- **Fix:** give each checkout its own database file and `.env`.

### Two analyser runs abort each other ("RecursiveDirectoryIterator … cannot find the file")
- **Cause:** shared analyser cache directory between checkouts.
- **Fix:** keep `tmpDir` (phpstan) / `cacheDirectory` (psalm) relative, inside
  each checkout's `build/`.

### Architecture test fails after adding a few lines to a big class
- **Cause:** the class is pinned at its current size (shrink-only ratchet).
- **Fix:** extract the new logic into a collaborator class or a trait under a
  `Concerns/` namespace. Never raise the pin.
