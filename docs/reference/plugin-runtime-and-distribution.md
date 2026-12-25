# Plugin Runtime, Distribution and Management

> Written against Magna core 1.7.x, Plugin SDK 1.8.x. Source of truth: `src/Magna/Plugins`, `src/Magna/Management`, `src/Magna/Marketplace`, `src/Magna/Licensing`, `src/Magna/Updater`, `src/Magna/Install`, `src/Magna/Admin` (`PanelPath*`), `src/Magna/Testing` in core; `src/Plugins` in the Plugin SDK.

Audience: an AI agent that builds, tests, debugs or ships a Magna plugin. Where a document and the source disagree, the source wins; where something is only specified (not implemented) it is flagged.

---

## 1. Anatomy of a plugin

A plugin is a directory containing:

| File | Purpose |
|---|---|
| `magna.json` | The manifest (validated by `Magna\Plugins\ManifestValidator`). |
| `composer.json` | Must have `"type": "magna-plugin"` for vendor discovery; requires `magna-cms/plugin-sdk`. |
| `src/…Plugin.php` | Entry class extending `Magna\Plugins\Plugin` (SDK). Named by manifest `entry`. |
| `routes/api.php`, `routes/web.php` | Optional; auto-mounted by core (see §4). |
| `database/migrations/` | Optional; run automatically on enable. |
| `schemas/*.json` | Optional content-type definitions (handle is read from each file's `handle`). |

Scaffold with `php artisan magna:plugin:make vendor/package` (§6).

### 1.1 SDK `Magna\Plugins\Plugin` (abstract)

```php
public function __construct(
    protected readonly Application $app,
    protected readonly string $basePath,
    protected readonly Manifest $manifest,
) {}
public function register(): void {}   // bind services; before any boot()
public function boot(): void {}       // routes, views, listeners; after all register()
public function enable(): void {}     // one-time, on enable
public function disable(): void {}    // one-time, on disable (never destroy data)
public function upgrade(string $from, string $to): void {}  // once per core update, under the new core
public function getManifest(): Manifest
public function getBasePath(): string
protected function routesPath(string $file = 'api.php'): string
protected function loadRoutesFrom(string $file, string $middleware = 'web', ?string $prefix = null): void
protected function loadViewsFrom(string $path, string $namespace): void
protected function mergeConfigFrom(string $file, string $key): void   // existing config values win
protected function listen(string $event, string|\Closure $listener): void
```

All `$file`/`$path` arguments are relative to the plugin root. `upgrade()` receives clean `x.y.z` strings; on a core *repair* `$from === $to`, so keep it idempotent. A throw inside `upgrade()` is reported and does not stop other plugins being told. Core only calls `upgrade()` where the SDK base class has it (SDK ≥ 1.6).

The entry class is instantiated through the container with named args `app`, `basePath`, `manifest` (`PluginManager::instantiate`), so extra constructor dependencies are not injected — use `$this->app->make(...)`.

### 1.2 `Magna\Plugins\Manifest` (final, immutable)

Public readonly props: `name`, `displayName`, `description`, `version`, `author`, `license`, `magnaCompat`, `phpCompat`, `entryClass`, `provides` (array), `permissions` (list<string>), `uninstall` (?array), `icon` (?string), `requires` (array<string,string>), `conflict` (array<string,string>).

```php
Manifest::fromArray(array $data): self           // runs ManifestValidator::validate first
Manifest::loadFromFile(string $path): self       // throws InvalidManifestException (missing/unreadable/non-object); JSON syntax errors throw JsonException
$manifest->isCompatibleWith(string $coreVersion): bool   // Semver::satisfies($core, magnaCompat)
$manifest->toArray(): array
```

JSON key → property mapping: `entry` → `entryClass`, `compat.magna` → `magnaCompat` (default `^1.0` if absent), `compat.php` → `phpCompat` (default `^8.3`).

### 1.3 `ManifestValidator::validate(array $data): void` — exact checks

All failures throw `Magna\Plugins\Exceptions\InvalidManifestException` (a `RuntimeException`). In order:

1. Required keys present: `name, displayName, description, version, author, license, compat, entry, permissions` → `Missing required field in magna.json: {field}`.
2. `name` matches `vendor/package` (lowercase alnum, `-`/`_` inside segments) → `The "name" field must be in vendor/package format …`.
3. Package segment (after `/`) must not be a **reserved slug**: `admin, audit, auth, blocks, content, delivery, install, management, media, plugins, privacy, settings, users, webhooks` → `The package name "x/auth" uses the reserved slug "auth", which collides with a core Magna module's route prefix.` (`marketplace` is deliberately not reserved.)
4. `compat` is an object and `compat.magna` is a string → `The "compat.magna" field is required and must be a string semver constraint.`
5. `permissions` is an array of strings, each matching `^[a-z0-9-]+(\.[a-z0-9-]+)+$` (dot-separated, ≥2 segments, no underscores/uppercase) → `Permission "X" must be a dot-separated key (e.g. "plugin.resource.action").`
6. `entry` is a string.
7. `version` starts with `\d+\.\d+\.\d+` → `The "version" field must be a semver version string`.
8. `uninstall`, if present, is an object.
9. `requires` / `conflict` (optional): object of `vendor/package` → non-empty parseable Composer constraint; a plugin may not list itself.
10. `icon` (optional): relative path, no `..`, no leading `/`, no scheme, extension svg/png/jpg/jpeg/webp.

Note the validator does **not** check that `entry` exists as a class, nor `compat.php` syntax (an unparseable `compat.php` is silently *not* held against the plugin at runtime: `PluginCompatibilityCheck::phpIncompatible` returns false on parse failure).

Additionally `PluginDiscovery::loadFrom` calls `PluginPackageName::assertValid($name)` (Composer's package-name rule) and skips the plugin on failure.

### 1.4 `manifest.uninstall` keys honoured by core

- `tables`: list of table names dropped by `uninstall --purge`. Core tables (`users, personal_access_tokens, plugins, content_types, media, media_conversions, media_folders, revisions, webhook_subscriptions, webhook_deliveries, admin_action_logs, cache, cache_locks, jobs, job_batches, failed_jobs, sessions, password_reset_tokens`) and tables claimed by another installed plugin are refused (logged as a warning).
- `contentTypes`: handles whose `content_types` row and `magna_entries_{handle}` table are removed on purge. Handles are also collected from `schemas/*.json` and `provides.contentTypes`.
- `settingsGroups`: settings groups deleted on purge (`PluginSettingsPurger`); core groups (`general, mail, media, backup, content, api, url, localization, performance, storage, security, license, theme, account_centre`) are never purged.

Every table your migrations create must be listed in `uninstall.tables`, otherwise a purge-then-reinstall dies on the first `CREATE` (the migrations ledger entries are forgotten on purge, the leftover tables are not).

---

## 2. DependencyResolver (SDK, `Magna\Plugins\DependencyResolver`, final)

Pure; no side effects.

```php
resolveBootOrder(array $manifests): array            // array<string,Manifest> keyed by name -> list<string> order
assertCanEnable(Manifest $candidate, array $enabled): void   // $enabled excludes the candidate
```

Both throw `Magna\Plugins\Exceptions\DependencyException`. Boot order is dependency-first, with independent plugins in alphabetical order (deterministic). Messages a developer will see:

| Message (abridged) | Meaning / fix |
|---|---|
| `Plugin "A" requires "B" (^1.0), which is not installed or not enabled. Install and enable "B" first.` | `requires` target missing or disabled. |
| `Plugin "A" requires "B" ^1.0, but version 0.9.0 is enabled. Update "B" …` | Enabled version fails the constraint. |
| `Plugin "A" conflicts with "B" X, but "B" version V is also enabled. Disable one of them.` | Forward conflict found while resolving a whole set. |
| `Plugin "A" conflicts with "B" X, which is enabled (version V). Disable "B" before enabling "A".` | Forward conflict at enable time. |
| `Enabled plugin "B" conflicts with "A" X. Disable "B" before enabling "A".` | Reverse conflict (an enabled plugin conflicts with the candidate). |
| `Circular plugin dependency detected: a -> b -> a. Break the cycle …` | Cycle in `requires`. |

---

## 3. Discovery and the `plugins` table

### 3.1 Discovery sources (`Magna\Plugins\PluginDiscovery`, final, memoised per request)

Three sources are merged by manifest name; precedence **dev > vendor > licensed**:

1. **vendor** — `vendor/composer/installed.json` packages with `"type": "magna-plugin"` whose `vendor/{pkg}/magna.json` exists.
2. **plugins-dev** — `plugins-dev/*/*/magna.json`, only when **(a)** the app environment is not `production` **and (b)** the directory is wired as a `"type": "path"` repository in the root `composer.json` (the `url` is joined to the app root and compared after `realpath`). A plugin dropped in `plugins-dev/` without Composer wiring is *not discovered* (S1-19 trust boundary).
3. **licensed** — directories recorded in `plugins` rows with `requires_license = true` whose `base_path` lies inside the plugins root (`config('magna.plugins.dev_path')`, default `{base}/plugins-dev`) and hold a valid `magna.json`. Works in production.

Malformed manifests are skipped silently during discovery (that is why a broken plugin "disappears" from `magna:plugin:list`; run `magna:plugin:validate`, which reports nothing for undiscovered plugins, or load the manifest manually).

API: `discover(): list<PluginInfo>`, `find(string $name): ?PluginInfo`, `reset(): void`. `PluginInfo` carries `manifest` and `basePath`. (There is no class named `PluginSource` in core; `PluginPackageName` validates names before any path join.)

### 3.2 `plugins` table (model `Magna\Plugins\PluginRecord`, ULID key)

| Column | Notes |
|---|---|
| `id` | ULID primary key |
| `name` | unique, ≤150 — the `vendor/package` |
| `display_name` | |
| `version` | version recorded at enable time (not live-updated by path copies) |
| `enabled` | bool |
| `requires_license` | bool; set when installed via the licensed download path (added by a later migration) |
| `base_path` | absolute directory of the plugin |
| `enabled_at`, `disabled_at` | timestamps |
| `manifest` | JSON copy of `Manifest::toArray()` — **boot reads this, not magna.json** |
| `created_at`, `updated_at` | |

Because boot reads the stored `manifest`, editing `magna.json` on disk has no effect on a booted plugin until you re-enable (or the update flow rewrites the row). `magna:plugin:doctor` flags the version drift.

`PluginRegistry::syncDiscovered()` (also `PluginManager::syncDiscovered()`) creates **disabled** rows for discovered-but-unrecorded plugins (existing rows untouched); enabling is always a deliberate action.

---

## 4. Boot sequence — `PluginManager::bootEnabledPlugins()`

Called from `PluginsServiceProvider::boot()` only when `Installer::isInstalled()`; returns immediately if the `plugins` table does not exist. Before that, the provider registers the SDK's PSR-4 prefix (`vendor/magna-cms/plugin-sdk`) on `PluginAutoloader`.

1. `PluginSecurityGuard::capture()` — snapshots protected middleware aliases (`magna.api, magna.api.key, magna.security-headers, magna.admin-csp, magna.two-factor, magna.two-factor-enrolled, magna.force-https`), the `PermissionRegistry` instance, and whether `Login`/`Failed` listeners exist.
2. Load `enabled = true` records; drop any for which `LicenseGate::refusesBoot(name, requires_license)` is true (cache-only, offline).
3. `PluginBootOrder::resolve()` → dependency order; on a `DependencyException` it **logs and falls back to alphabetical order** (boot never refuses; enable() is where the graph is enforced).
4. **Register pass**: for each plugin `PluginAutoloader::register($base_path)` (adds the plugin's composer PSR-4 prefixes so file-dropped plugins autoload even with no Composer), instantiate, `register()`. Any `Throwable` → plugin row set `enabled=false, disabled_at=now()`, log `Plugin [x] auto-disabled: class or files missing`, Filament component cache invalidated. Exception: during **maintenance mode** the plugin is only skipped for that request (mid-update vendor swaps).
5. **Boot pass**: `boot()`, then `PluginRouteRegistrar::loadRoutes()` and `registerPermissions()`. A throw removes it from the booted set (logged `auto-disabled during boot`; the DB row stays enabled).
6. `dispatchContracts()` → `PluginContractWirer::wire()` per plugin (a throw drops the plugin from the booted set).
7. `PluginSecurityGuard::verify()` — reverts and logs `critical` any rebinding of `PermissionRegistry`, changed protected middleware alias, or `Event::forget(Login|Failed)`. A containment control, not a sandbox.

**Routes (`PluginRouteRegistrar`)**: slug = package segment. A reserved slug ⇒ routes refused with a warning. `routes/api.php` → `Route::middleware('api')->prefix('api/v1/{slug}')`. `routes/web.php` → `Route::middleware('web')` at the **application root** (no prefix); if it displaces a pre-existing route signature core logs `critical` ("shadow pre-existing routes") — detection only, the route still wins. Manifest `permissions` are registered into `PermissionRegistry`.

**Contract wiring (`PluginContractWirer`)** covers: `RegistersAdminNavigation` (container instance `magna.nav.{name}`), `schemas/` dir, `RegistersBlocks`, `RegistersDataSources`, `RegistersDynamicTags`, `RegistersDisplayConditions`, `ProvidesFrontendPages`, `ExtendsEntryForm` (`magna.entry_form_plugins`), `DecoratesDeliveryResponse` (`magna.delivery_decorators`), `RegistersLoginChecks` (`magna.auth.login_checks`, AND-ed), `RegistersCaptchaSurfaces` (`magna.captcha.surfaces`), `RegistersSiteKitSections` (`magna.site_kit.sections`). `RegistersDashboardWidgets`/`RegistersSettingsPages` are consumed by the Filament panel providers, `RegistersWebhookEvents` by the webhook provider, `RegistersCommands` by `PluginsServiceProvider` (console only; `PluginCommandRegistrar` makes commands of a just-enabled plugin callable in the same process).

Safe mode / circuit breaker: `docs/plugin-isolation.md` *specifies* a failure-count circuit breaker and `MAGNA_SAFE_MODE`; no implementation of either was found in `src/`. Do not rely on them. The implemented isolation is the per-plugin auto-disable above plus the security guard.

---

## 5. PluginManager lifecycle (public API)

```php
bootEnabledPlugins(): void
enable(string $name): void
disable(string $name): void
uninstall(string $name, bool $purge = false, bool $removeFiles = false): void
getEnabled(): array            // array<string, Plugin> booted this request
discover(): array              // list<PluginInfo>
syncDiscovered(): void
```

Collaborators (constructor-injected, all `Magna\Plugins\`): `PluginDiscovery, PluginSecurityGuard, PluginContentTypeSyncer, PluginRouteRegistrar, DependencyResolver (SDK), PluginCommandRegistrar, PluginAutoloader, PluginFileRemover, PluginMigrator, PluginRegistry, PluginContractWirer, PluginSettingsPurger, PluginCacheInvalidator, PluginBootOrder`.

### enable($name)
1. Resolve: `discovery->find($name) ?? registry->find($name)` (an already-recorded plugin is installable even if discovery can't see it, e.g. licensed installs in production). None → `PluginNotFoundException`: `Plugin [x] was not found. Run \`composer require x\` first.`
2. `PluginCompatibilityCheck::assertCompatible()` → `PluginCompatibilityException`: `Plugin [x] requires magna ^1.0 but the installed core is 1.7.x.` or `Plugin [x] requires PHP ^8.4 but this server runs PHP 8.3.y.`
3. `DependencyResolver::assertCanEnable()` against the currently enabled set (`DependencyException`).
4. `PluginAutoloader::register`, then `PluginMigrator::run()` → `artisan migrate --path={plugin}/database/migrations --realpath --force`; non-zero exit throws `Plugin migrations failed (exit N): …`. Done **outside** the transaction (DDL).
5. One DB transaction: `updateOrCreate` the `plugins` row (enabled, base_path, manifest, timestamps) → instantiate → `register()`, `enable()`, `boot()`, load routes, register permissions, wire contracts.
6. Outside the transaction: `syncSchemas` (creates `magna_entries_*` tables) then `persist` (content_types rows, own transaction).
7. Invalidate Filament component cache; register the plugin's commands.

### disable($name)
- No record → `PluginNotFoundException`.
- If another **enabled** plugin lists it in `requires` → `DependencyException`: `Cannot disable "x": "y" requires it. Disable "y" first.`
- Runs the plugin's `disable()` hook (a failure, e.g. missing class, is logged and ignored — the record update is the real disable), deregisters its content types (data tables are kept), sets `enabled=false`, clears panel cache.

### uninstall($name, $purge = false, $removeFiles = false)
- Disables first if enabled. In one transaction: deregister content types; if `$purge`: purge settings groups, forget migration-ledger rows for the plugin's own migration files; delete the record. After commit (DDL): if `$purge`, drop `magna_entries_*` tables and `uninstall.tables`. Deletes the plugin's `update_checks` row. If `$removeFiles`: `PluginFileRemover` deletes the plugin directories (under `plugins-dev/` and `vendor/`, path re-derived from the package name and re-checked to sit inside the app root; symlinks refused) and strips its `require`/path repository from `composer.json`.
- The artisan command never passes `$removeFiles`, so files remain and `syncDiscovered()` can resurrect the row as *disabled*.

---

## 6. `magna:plugin:*` commands

Run `php artisan <cmd> --help` for the live signature. Verified against source:

| Command | Signature | Behaviour / exit |
|---|---|---|
| `magna:plugin:make` | `{name}` | Name must match `vendor/package`. Scaffolds `plugins-dev/{vendor}/{package}/` (`magna.json`, `composer.json` with `type: magna-plugin` and `require magna-cms/plugin-sdk ^1.0`, `src/{Package}Plugin.php`, `routes/api.php`, `database/migrations/.gitkeep`, `tests/ManifestTest.php`, `phpunit.xml.dist`, README, `.gitignore`) and **edits the root `composer.json`** adding a `path` repository. Fails if the directory exists. Default manifest: `compat {magna ^1.0, php ^8.3}`, `uninstall {tables:[], contentTypes:[]}`. Next steps printed: `composer require {name} --dev`, then `magna:plugin:install`. |
| `magna:plugin:install` | `{name}` | Assumes the package is already required; just calls `PluginManager::enable()`. Identical to `enable` apart from messages. |
| `magna:plugin:enable` | `{name}` | `enable()`; not-found / compatibility / any other `Throwable` → error text, exit 1. |
| `magna:plugin:disable` | `{name}` | `disable()`; data preserved. |
| `magna:plugin:uninstall` | `{name} {--purge}` | `--purge` asks `This will permanently delete all data for [x]. Are you sure?` (use `--no-interaction` only knowingly: confirm defaults to No ⇒ prints `Aborted.` and exits 0). |
| `magna:plugin:list` | — | Table of **discovered** plugins: Package, Version, Status (`discovered` = no row, `enabled`, `disabled`), Display name. |
| `magna:plugin:info` | `{name}` | Manifest metadata, requires/conflicts, permissions, dependents (plugins whose `requires` include it), status `not installed|enabled|disabled`. Exit 1 `Plugin "x" was not discovered.` |
| `magna:plugin:validate` | `{name?} {--all} {--json} {--strict}` | **Static**, release/CI gate over *discovered* manifests (see below). |
| `magna:plugin:doctor` | `{name?}` | **Runtime** health of *enabled* records (see below). |

### validate — what it checks
- Per target: `compat.magna` satisfied by the running core → error `Requires Magna ^x, but core is 1.7.y.`
- Whole discovered set: `DependencyResolver::resolveBootOrder` → graph error (missing/unsatisfied requires, conflict, cycle) attached to the first target.
- Warning: a permission key declared by more than one plugin (`Permission "k" is also declared by: …`).
- Exit non-zero on any error, or on any warning under `--strict`. `--json` emits `{ok, errors, warnings, plugins:{name:{errors[],warnings[]}}}`. Unknown name → exit 1 `Plugin "x" was not discovered.`
- It does **not** validate `magna.json` field shapes (an invalid manifest is not discovered at all) and does **not** check `compat.php`.

### doctor — what it checks (per enabled plugin)
Errors: `Base path is missing: …`; `Stored manifest is invalid: …`; `Entry class [X] cannot be autoloaded. Run "composer dump-autoload" or check the plugin's namespace.`; plus a global `dependency graph` error from `resolveBootOrder` on the enabled set.
Warnings: `Migration "m" has not been applied. Run "php artisan migrate".` (plugin migration files absent from the `migrations` table); `Enabled but no longer discovered — it may have been removed from Composer wiring.`; `On-disk version (a) differs from the enabled version (b). Re-enable or upgrade to sync.`
Exit non-zero only on errors. `doctor x` for a non-enabled plugin → `Plugin "x" is not enabled.`

---

## 7. Management API (`src/Magna/Management`)

Routes: `ManagementServiceProvider` mounts `routes/api.php` under middleware `api` + `DenyManagementCrossOriginMiddleware`, prefix `api/v1`, inner group `magna.api:management` + prefix `manage`. So the base is **`/api/v1/manage/...`**.

Authentication (`Magna\Auth\Http\Middleware\MagnaApiMiddleware`, alias `magna.api`, scope arg `management`):
- `Authorization: Bearer <token>` (Sanctum personal access token, `MagnaToken`) **or** `X-Magna-Key` + `X-Magna-Secret` pair (API key, same scope rules).
- 401: `Missing or invalid API token.`, `API token has expired.`, suspended account. 403: `A management-scope token is required for this endpoint.` for a delivery-scope token (and vice versa for delivery routes). Per-token rate limiting applies.
- Every action then calls `Gate::authorize('permission.string')` (e.g. `content.{type}.view|create`); there are no Policy classes.

Resource groups (all under `/api/v1/manage`): `entries/{type}` (+ `/{id}`, `publish`, `unpublish`, `draft`, `revisions`, `revisions/{revision}/restore`), `media`, `media/folders`, `content-types`, `settings`, `users` (+ `users/{user}/roles`), `webhooks` (+ `deliveries`, `deliveries/{delivery}/retry`). There is **no management route for plugins**: plugin lifecycle is CLI, Filament panel, or the marketplace/updater services.

### `ManagementController` (abstract; every management controller must extend it — ArchitectureTest)

```php
protected function findOrFail(Builder $query, string $id, string $label): Model
//   looks up by the model's key, id lower-cased; throws NotFoundHttpException("{$label} not found.")
protected function findByOrFail(Builder $query, string $column, mixed $value, string $label): Model
protected function resolveTypeOrFail(SchemaRegistry $schema, string $type): ContentType
//   throws NotFoundHttpException("Content type '{$type}' not found.")
protected function perPage(Request $request): int      // ?per_page clamped to [1, ApiSettings max_per_page]; default ApiSettings default_per_page
protected function paginationMeta(LengthAwarePaginator $p): array  // {current_page, per_page, total, last_page}
```
Uses trait `Magna\Auth\Concerns\ResolvesActorId`. The 404 is rendered by the API exception handler as `{"message":"{label} not found."}`. Never return a `Model|JsonResponse` union or hand-roll a not-found JSON.

---

## 8. Marketplace client (`src/Magna/Marketplace`) — public behaviour

The site talks to "the Magna hub" for the plugin catalogue; the base URLs are hardcoded constants in `Marketplace` (not configurable), the catalogue response is cached (`Marketplace::CACHE_TTL` = 3600 s, key `magna.marketplace.plugins`), requests time out at 8 s.

- `MarketplaceClient`: `plugins()`, `themes()`, `plugin($package): ?PluginListing`, `details()`, `versions()`, `reviews()`, `clearCache()`, `reportInstall()`, `submitReview()`, `reportPlugin()`, `wasUnreachable()`. Best-effort: an unreachable hub yields empty/`null`, never an exception.
- `PluginListing::isCompatibleWith($coreVersion)` = `Semver::satisfies($coreVersion, $compat)`; an unparseable constraint ⇒ false. `distribution` is `composer` (default) or `hosted_zip`.
- Install pipeline (`PluginInstaller::install($package)` / `update($package)` → `InstallState` enum `queued|running|completed|failed`; progress cached for the UI poll; started via `PluginInstallStarter::start()` which runs the install inline if no queue worker picks it up within `WORKER_GRACE_SECONDS` = 20):
  1. (update only) refuse path-installed plugins (`PathInstallDetector`: a `path` repository holds the package, or it sits at `dev-*`).
  2. Composer binary must be available.
  3. One install at a time (cache lock, 900 s); otherwise state `queued`.
  4. Trust boundary: the package must be an **approved listing** (`"x" is not an approved marketplace plugin.`) and compatible with the running core (`"x" is not compatible with this version of Magna.`).
  5. `composer require {package}:{approvedVersion}` — exact pinned version.
  6. Verify the installed manifest's version equals the approved version (leading `v` ignored) → else rolled back: `The installed plugin did not match the approved listing and was rolled back: expected "x" at V, found manifest …`.
  7. `PluginManager::enable()`; failure → rollback (`The plugin was installed but failed to enable, and has been rolled back: …`). Rollback of an *install* removes the package and any row this run created; rollback of an *update* re-pins the previous version.
  8. On success: clears catalogue cache, reports install (installs only, not updates), records the version, publishes assets, refreshes rendered-output caches, notifies admins.
- Local development consequence: a plugin wired as a `path` repo is never updatable from the panel ("Update now" is blocked by design).

## 9. Licensing (`src/Magna/Licensing`) — public behaviour

- Paid products install through a **signed download grant** from the hub: the signature over the checksum is verified, the downloaded bytes are hashed against it, and only then extracted (`PackageExtractor` guards against zip-slip, symlinks and oversized archives; hard cap 250 MiB). The package kind is decided by which manifest is at the archive root (`theme.json` → theme in `themes/`, `magna.json` → plugin; a plugin archive without a root `magna.json` fails `The downloaded package has no magna.json at its root.`). The plugin's row is written with `requires_license = true`.
- `LicenseGate` (boot-time, **offline**, cache-only) decides whether a licensed plugin boots; `LicenseGuard` refreshes state (24 h re-check, 14-day grace for an unreachable hub, measured against the hub's signed server time); `LicenseEnforcer::sync()` disables products whose licence ended and re-enables only those licensing itself disabled. `LicenseState`: `valid | grace | expired | locked | unlicensed`.
- `php artisan magna:licensing:verify` (scheduled daily at 03:20): errors with `This build has no usable licence public key …` (exit 1) if the build's verification key is unusable; prints `No licensed products on this site.` when empty; else re-verifies all, reports `N of M licence(s) could not be re-verified — running on cached state.` and lists `Disabled {slug} — its licence is no longer valid.` / `Re-enabled {slug} …`. Always exit 0 otherwise.
- Free plugins have no licence entry and are never affected. Plugin authors do not call licensing code; a plugin is gated purely by how it was distributed.

## 10. Updater (`src/Magna/Updater`)

### 10.1 Check-in
`php artisan magna:updater:check` (also scheduled at `0 */12 * * *`) → `UpdateCheckClient::checkIn()` sends installed plugin/theme versions plus the site's PHP/extension/updater capabilities to the hub and persists the answer into `update_checks` (rows keyed by `type` = `plugin|theme|core`, `slug`). Prints `Core update available: V` or `Core is up to date.`, then `N plugin update(s) available.`; unreachable hub → `Could not reach Update Manager — no changes to update state.` (exit 0). A plugin update row is only created when the offered version is newer than the installed one.

### 10.2 Plugin updates
Free (Composer) plugins: `PluginInstaller::update()` (§8). Licensed plugins: `LicenseInstaller::update($productSlug)` (fresh grant with the stored activation token, extract, validate manifest, swap directory only after the replacement validated). **Release rule:** `magna.json` `version` must equal the tag you publish (ignoring a leading `v`), or marketplace installs roll back.

### 10.3 Core update flow (summary of `docs/updates-architecture.md`, verified against `Magna\Updater\*`)
- Preflight (`Preflight\UpdatePreflight`): target newer than installed; PHP floor; `min_upgrade_from`; disk space (`Only N MB is free under storage/ …`); core files writable. Archive checksum must be signed by the hub; SHA-256 verified; archive extracted with traversal/symlink/bomb guards.
- Three tiers decided by `ReleasePlanner` from the archive's `magna-release.json`: manifest + engine (hand-off), manifest only (in-process), none (legacy path list `CoreOwnedPaths`). `Engine\PathGuard` always decides what a release may touch; site-owned paths (`.env`, `config/*.php`, `storage`, `plugins-dev`, `themes`, `composer.*` except via the vendor step, …) are never overwritten.
- Switch: paths staged as dot-prefixed siblings, maintenance mode on, two renames per path. The **new** code finishes via `Run\UpdateFinalizer`: boot check (failure → files rolled back) → `migrate --force` (failure → `needs_attention`) → for every enabled plugin its migrations then `upgrade($from,$to)` then the `CoreUpdated` event (a throwing plugin is reported, not fatal) → cache clear → commit and lift maintenance. Plugins whose `compat.magna` excludes the new core are named in a notice, not disabled merely for the declaration (a forced update can auto-disable via `PluginCompatibilityCheck::disable()`).
- Run states (`Run\RunState`): `created, downloaded, verified, extracted, planned, staged, down, swapped, finalize_pending, finalizing, boot_healthy, migrated, plugins_notified, caches_cleared, committed, completed, failed, rolled_back, needs_attention, rolled_back_by_boot_guard`. `CoreUpdateState`: `queued, running, switched, completed, failed`.

### 10.4 Core commands
| Command | Behaviour |
|---|---|
| `magna:core:status [--config]` | Prints `Running: vX`, `Recorded:` (from `installed.json`: version, `installed_via`, time, path count), `Vendor:` decision, `Pending:` run (id, from→to, state, last heartbeat) or `none`, warnings; `--config` adds config-drift report. Always exit 0. |
| `magna:core:resume` | Finishes a switched update under the new code / rolls back one that died mid-switch. Exit 0 for `completed`, `nothing`, `busy`; **2** for `stale_code` (process still runs old code — restart workers/opcache); 1 for failures. |
| `magna:core:rollback {run?}` | Renames the previous release back over a switched update (files only — **never the database**; restore a DB backup yourself if migrations ran). Exit 0 on `rolled_back`/`nothing`. |
| `magna:core:repair --archive= --sha256=` | Re-applies the *running* release from a local archive with an operator-supplied checksum (no signature). Both options required (else `Both --archive and --sha256 are required.`, exit 2). Refuses a different version. |

## 11. Installer (`src/Magna/Install`)

Browser installer at `/install` (routes behind `EnsureNotInstalled`, throttle 30/min; steps: requirements → site → database → account → complete). `Magna\Install\Installer::isInstalled()` (lock file `storage/app/magna-installed.json`) gates plugin booting, so a fresh unzip never queries the `plugins` table. After install every installer route 404s. A pre-install one-time token (`Installer::generateInstallToken()` / `getInstallToken()`) exists to prevent drive-by takeover; the doc's CLI parity item (`magna:install`) is a TODO — no such command is registered.

## 12. Admin panel path

`Magna\Admin\PanelPath::current(): string` returns `''` (root, `PanelPath::ROOT`) or `'admin'` (`PanelPath::PREFIX`), from boolean setting `PanelSettings::admin_prefix`. Anything unreadable (not installed, no `settings` table, exception) resolves to **root**. `PanelPathSwitcher::set(bool $adminPrefix)` saves the setting then runs `route:clear` (otherwise a route-cached site keeps the old path); `url()` returns `/` or `/admin`.

`php artisan magna:panel:path [--root | --admin]`: no flag prints `The admin panel answers on /…`; both flags → `Pass --root or --admin, not both.` (exit 1). Plugins that serve public pages at `/` must tolerate the panel being at root (default) — see section 4 on web-route shadowing.

## 13. Testing helpers (`Magna\Testing\PluginTestCase`)

Abstract; extends the app's `Tests\TestCase` and uses `RefreshDatabase`. Lives in core, so it is available only inside a Magna app test run.

```php
protected string $plugin = '';                       // if non-empty, enabled in setUp()
public function enablePlugin(string $name): void      // PluginManager::enable
public function disablePlugin(string $name): void
public function assertPluginEnabled(string $name): void     // enabled record exists
public function assertPluginDisabled(string $name): void    // record exists with enabled=false
public function assertPluginBooted(string $name): void      // in PluginManager::getEnabled() this request
public function assertPermissionRegistered(string $key): void
public function assertRouteRegistered(string $uri): void    // method-agnostic; leading "/" trimmed
```

Pest: `uses(PluginTestCase::class); beforeEach(fn () => $this->enablePlugin('acme/blog'));`. PHPUnit: `final class XTest extends PluginTestCase { protected string $plugin = 'acme/blog'; }`. Pure-logic tests (manifest, `DependencyResolver`) need no core: construct SDK value objects directly. Enabling in a test needs the plugin to be *discoverable or recorded* (path-repo wired in dev, or an existing row), else `PluginNotFoundException`. Note the core suite itself runs on SQLite regardless of environment.

CI for a plugin inside a Magna app: `php artisan magna:plugin:validate --strict --json`.

---

## Troubleshooting

| Symptom | Cause | Fix |
|---|---|---|
| `magna:plugin:list` doesn't show my plugin | Not discovered: composer `type` ≠ `magna-plugin` (vendor), or (dev) not a `path` repo in root composer.json, or app env is `production`, or manifest invalid (silently skipped). | Wire the path repo (`magna:plugin:make` does it), `composer dump-autoload`; load the manifest via `Manifest::loadFromFile()` to see the validator message. |
| `Plugin [x] was not found. Run \`composer require x\` first.` | `enable` found neither a discovered plugin nor a `plugins` row. | Fix discovery as above. |
| `Plugin [x] requires magna ^1.0 but the installed core is 1.7.x.` | `compat.magna` excludes this core. | Widen the range (e.g. `^1.0`), re-validate. |
| `Missing required field in magna.json: permissions` | Required keys include `permissions` (may be `[]`) and `compat`. | Add it. |
| `… uses the reserved slug "auth"` | Package segment collides with a core route prefix. | Rename the package (§1.3 list). |
| `Permission "Foo.bar" must be a dot-separated key` | Uppercase/underscore/single segment. | Use `plugin.resource.action` lowercase. |
| `Plugin "A" requires "B" …, which is not installed or not enabled` | Dependency missing or disabled. | Install and enable B first; check with `magna:plugin:info A`. |
| `Cannot disable "B": "A" requires it.` | Dependents still enabled. | Disable A first. |
| `Circular plugin dependency detected` | `requires` cycle. | Break the cycle. |
| Plugin silently turned off after a deploy; log `auto-disabled: class or files missing` | `register()` threw / entry class unautoloadable / files deleted. | `magna:plugin:doctor x`; fix, then `magna:plugin:enable x`. Not in maintenance mode, the row is persistently disabled. |
| Log `auto-disabled during boot` but row still enabled | `boot()` or route loading threw. | Read the logged message; fix the exception. |
| `doctor`: `Entry class [X] cannot be autoloaded` | Wrong `entry` FQCN or PSR-4 mapping. | Match `entry` to the class; `composer dump-autoload`. |
| `doctor`: `On-disk version (a) differs from the enabled version (b)` | Stored manifest is stale (e.g. path copy / zip overlay). | Disable + enable to resync the row. |
| `doctor`: `Migration "m" has not been applied` | Migration added after enable. | `php artisan migrate` (plugin migrations run only on enable and on core update). |
| `Plugin migrations failed (exit 1): …` on enable | A migration errored. | Fix; nothing was recorded as enabled (migrator runs before the row write). |
| Log `critical: Plugin "x" registered web route(s) that now shadow pre-existing routes` | Plugin `routes/web.php` reused a core/other URL. | Prefix the plugin's web routes. |
| Log `critical: A plugin changed the protected middleware alias…` / `rebound the PermissionRegistry` | Plugin tampering; core reverted it. | Remove that code. |
| Routes under `api/v1/{slug}` 404 | Reserved slug (routes refused), or no `routes/api.php`. | Rename package / add file. |
| `--purge` then reinstall fails on `CREATE TABLE` | `uninstall.tables` omitted a migration-created table (ledger forgotten, table kept). | List every table in `uninstall.tables`. |
| Purge didn't drop a table | Core table, or another plugin claims it (warning logged). | Don't list shared tables. |
| Uninstalled plugin reappears (disabled) | Files remain and `syncDiscovered()` re-creates the row. | Remove files (`PluginManager::uninstall(..., removeFiles: true)` or Composer remove). |
| Marketplace: `… is not an approved marketplace plugin.` / `not compatible with this version of Magna.` | Listing missing or its `compat` excludes core. | Publish/approve; fix `compat`. |
| Marketplace: rolled back, `expected "x" at V, found manifest …` | `magna.json` version ≠ published tag. | Bump manifest to the tag, retag. |
| "Update now" blocked for a plugin | Path-installed / `dev-*` (`PathInstallDetector`). | Expected for local dev; install the release to update. |
| Marketplace install stuck on "Queued…" | No queue worker. | Self-heals inline after 20 s (`PluginInstallStarter`); or run `queue:work`. |
| Licensed plugin not booting, 403s | `LicenseGate::refusesBoot` (licence ended/entry gone). | `magna:licensing:verify`; check licence state. |
| `This build has no usable licence public key` | Build shipped without a valid verification key. | Use an official release build. |
| `magna:core:resume` exits 2 | `stale_code`: this process still runs old code. | Restart workers/PHP-FPM/Octane, retry. |
| `magna:core:status` shows a Pending run `needs_attention` | Migration failed after switch; new code is live. | Fix cause and `magna:core:resume`, or restore DB backup then `magna:core:rollback`. |
| Panel gone after changing path | Route cache. | `php artisan magna:panel:path --root` (it clears route cache) or `route:clear`. |
| Management API 403 `A management-scope token is required` | Delivery token on `/manage`. | Use a management-scope token or API key pair. |

---

## Rules for agents

1. Verify against source: manifest checks live in the SDK `ManifestValidator`; enable/disable/uninstall in `Magna\Plugins\PluginManager`. Don't guess message strings.
2. Run `magna:plugin:validate --strict` after any manifest change, then `magna:plugin:doctor` after enabling.
3. Keep `magna.json` `version` identical to the git tag you publish; keep `compat.magna` honest.
4. List **every** table your migrations create in `uninstall.tables`; list owned settings groups in `uninstall.settingsGroups`.
5. Never register permissions without the `a.b.c` lowercase dot shape; never use a reserved package slug.
6. Do not rebind `PermissionRegistry`, alias over `magna.*` middleware, or `Event::forget(Login|Failed)` in a plugin — it is reverted and logged critical.
7. Put plugin web routes under your own path prefix; core only detects, not prevents, shadowing.
8. Enable work in `enable()`/migrations, not in `register()`/`boot()` (those run every request); keep `upgrade()` idempotent.
9. Management controllers extend `ManagementController` and use `findOrFail`/`findByOrFail`/`resolveTypeOrFail`; authorise with `Gate::authorize('perm.string')`.
10. Never edit `plugins` rows by hand to "fix" state; use the commands (the stored `manifest` JSON is what boots).
11. Don't try to bypass licence gating, signature checks or the security guard; they are out of scope and enforced.
12. Test with `Magna\Testing\PluginTestCase`; unit-test pure logic with SDK value objects only.
13. Don't rely on documented-but-unimplemented items (`MAGNA_SAFE_MODE`, circuit breaker, `magna:install`).
