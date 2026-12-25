# Core Plugin Manager (`magna/plugin-manager`)

> Written against Magna core 1.7.x (SDK 1.9.x).

Admin-only zip upload and update for plugins delivered outside the marketplace and outside Composer/Packagist. It contributes one Filament page and no public surface. This doc is for integrators who package plugins for upload, and for agents touching the installer.

Source of truth: `plugins-dev/magna/plugin-manager/` (`src/PluginManagerPlugin.php`, `src/PluginZipInstaller.php`, `src/PluginZipUpdater.php`, `src/ZipSafeExtractor.php`, `src/PluginSource.php`, `src/Filament/Pages/CorePluginsPage.php`); core helpers `Magna\Plugins\{PluginManager, PluginRecord, PluginMigrator, PluginDiscovery, PluginCacheInvalidator, PluginPackageName, ComposerRunner, MaintenanceWindow, Manifest}`. Related: [plugin-runtime-and-distribution.md](../plugin-runtime-and-distribution.md), [../../plugin-development/packaging.md](../../plugin-development/packaging.md).

## 1. Manifest facts

| Key | Value |
|---|---|
| name | `magna/plugin-manager` (display "Core Plugin Manager") |
| version | `1.1.0`, license `proprietary` |
| compat | `magna ^1.7.2`, `php ^8.3` |
| entry | `Magna\PluginManager\PluginManagerPlugin` |
| provides | `apiRoutes: false`, `adminNavigation: true` |
| permissions | none declared |
| uninstall | no tables, no content types |

Runtime needs (README): PHP `zip` extension; `symfony/filesystem`. A Composer binary is optional (needed only when the uploaded plugin requires extra Composer packages).

Access control is the core permission **`plugins.manage`**, checked in `CorePluginsPage::canAccess()` and in both header actions' `->authorize(...)`. The plugin declares no permission of its own. (The manifest description says "owner role"; the code checks `plugins.manage`, not a role name.)

## 2. SDK contracts implemented

| Contract | What it contributes |
|---|---|
| `Magna\Contracts\RegistersSettingsPages` | `settingsPages(): array` returns `[CorePluginsPage::class]`; core merges it into the panel `->pages()`, so the page's own `navigationGroup`/icon apply (not forced under "Settings"). |

`boot()` loads views via `$this->loadViewsFrom('resources/views', 'plugin-manager')`. `register()` is empty. `routes/api.php` contains only the scaffold comment (no routes).

## 3. Extension points provided

None. No events, filters, registries, Blade components, blocks or data sources. Other plugins cannot hook into install/update; the classes are concrete and resolved from the container (`PluginZipInstaller`, `PluginZipUpdater`, `ZipSafeExtractor`).

## 4. Settings

None (no settings class).

## 5. CLI commands / schedule

None.

## 6. HTTP routes

Only the admin page (Filament panel `magna`; middleware `panel:magna`, `AdminCspMiddleware`, `Authenticate`, `EnsureTwoFactorEnrolled`). No API/public routes (`routes/api.php` is empty).

| Method | URI | Name |
|---|---|---|
| GET | `/core-plugin-manager` (under the admin path) | `filament.magna.pages.core-plugin-manager` |

## 7. Admin pages

| Kind | Class | Slug | Group | Sort |
|---|---|---|---|---|
| page | `Magna\PluginManager\Filament\Pages\CorePluginsPage` | `core-plugin-manager` | System | 42 |

The page lists `PluginRecord` rows whose `manifest['license'] === 'proprietary'` (this plugin included; the listing is by licence, not by directory). Columns: name, display name, version, enabled, source (`plugins-dev/` or `vendor/`), updatable. It calls `PluginManager::syncDiscovered()` on render (idempotent; creates disabled rows).

Header action **Add New Plugin** (`addNewPlugin`) and row action **Update via Upload** (`updatePlugin`): a `FileUpload` (`storeFiles(false)`, accepted `application/zip` / `application/x-zip-compressed`, `maxSize(51200)` KB = 50 MB).

## 8. Database

None. No migrations (`database/migrations/.gitkeep`). State lives in core's `PluginRecord` table, the root `composer.json`, `plugins-dev/`, and `storage/app/plugin-manager/{tmp,backups}/`.

## 9. Install and update behaviour (exact)

**Zip layout required.** `magna.json` at the zip root, or inside exactly one wrapping folder (`ZipSafeExtractor::resolveContentRoot`). Entry names must use forward slashes.

**Pre-flight (`ZipSafeExtractor::extract`)** rejects the whole archive before writing if any of: entries > 20 000; any name containing `\`, `..`, a leading `/`, a drive prefix `X:`, or NUL; any Unix-mode symlink entry (checked only for zips whose opsys is Unix); summed declared uncompressed size > 500 MB; declared size > free disk space.

**Install (`PluginZipInstaller::install(string $zipPath): Manifest`):**
1. Takes `Cache::lock('plugin-manager.update.lock', 900)` (shared with update); fails with "Another plugin install or update is already running" otherwise.
2. Extracts to `storage/app/plugin-manager/tmp/<random16>`; loads `Manifest::loadFromFile`; `PluginPackageName::assertValid($manifest->name)` before the name is used as a path.
3. Target is `plugins-dev/{vendor}/{package}`; an existing directory is reclaimed only if no `PluginRecord` exists, else refused ("use Update instead").
4. Moves the tree into place, registers a Composer path repository and a `require` entry in the root `composer.json`, resolves dependencies (`composer update <name> --no-interaction` if Composer is available, else registers PSR-4 from the plugin's own `composer.json`; unresolvable extra packages cause failure), creates the `PluginRecord`, enables it.
5. Any failure removes the files and reverts `composer.json`.

**Update (`PluginZipUpdater::update(string $name, string $zipPath, bool $toggleEnablement = true, ?string $maintenanceSecret = null): Manifest`):**
- Target must be an installed plugin; `PluginSource::resolve(name, base_path, root)` refuses anything outside `plugins-dev/` or `vendor/`.
- The zip's `magna.json` `name` must equal the plugin being updated.
- Backs up to `storage/app/plugin-manager/backups/`, enters maintenance mode (bypass cookie for the acting browser), disables the plugin, swaps files, refreshes autoload, runs migrations (`Artisan migrate --force`; the self-update path runs `PluginMigrator` for the plugin's own migrations; a non-zero exit triggers rollback), invalidates caches (`PluginCacheInvalidator`), re-enables. Restores the backup on failure.
- `toggleEnablement=false` is used only when updating `magna/plugin-manager` itself (it cannot disable the page it is running from).

**Consequence:** an uploaded plugin is arbitrary PHP that runs inside the application after enable. Treat access to `plugins.manage` as code-execution privilege.

## Rules for agents

- Never add routes, events or API endpoints to this plugin without an explicit request; its security model is "one admin page, gated by `plugins.manage`".
- Never loosen `ZipSafeExtractor` (name checks, symlink check, entry and size ceilings) or skip `PluginPackageName::assertValid` before deriving a path from an uploaded `magna.json`.
- Never extract an uploaded zip directly into `plugins-dev/` or `vendor/`; extract to `storage/app/plugin-manager/tmp/...` first and validate.
- Build zips with `git archive` or `zip -r` (forward slashes). Windows `Compress-Archive` output is rejected.
- Keep install and update under the same cache lock key (`plugin-manager.update.lock`); never mutate `composer.json` outside it.
- Do not use this plugin to install marketplace/Composer plugins that already have a managed path; use `magna:plugin:install` / the core Plugins page.
- When testing, use a throwaway checkout: install and update modify `composer.json`, `plugins-dev/` and put the site in maintenance mode.
- Do not declare a permission in its `magna.json` while self-update uses `toggleEnablement=false` (the self-update path assumes no permission or content-type sync is needed).
