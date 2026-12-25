# Platform Services a Plugin Uses

> Written against Magna core 1.7.x. Source of truth: `src/Magna/Auth`, `src/Magna/Users`, `src/Magna/AccountCentre`, `src/Magna/Settings`, `src/Magna/Media`, `src/Magna/Audit`, `src/Magna/Privacy`, `src/Magna/Notifications`, `src/Magna/Notices`, `src/Magna/Webhooks`, `src/Magna/Backup`, `src/Magna/Errors`, `src/Magna/System`, `src/Magna/Support`, and the Plugin SDK contracts in `src/Contracts` of the SDK package (namespace `Magna\Contracts`).

Everything below is a service core already provides. A plugin consumes it; it does not re-implement it. Contracts in `Magna\Contracts` are semver-guaranteed; classes under `Magna\*` that are not contracts are core internals unless this page says a plugin may call them.

---

## Auth: roles, permissions, Gate

Magna has its own RBAC. **It is not Spatie.** Do not require `spatie/laravel-permission`, and do not write Policy classes.

Key files:

- `src/Magna/Auth/Concerns/HasRoles.php` — trait on `Magna\Users\User`.
- `src/Magna/Auth/Role.php` — model; fillable `handle`, `name`, `description`, `is_super_admin`.
- `src/Magna/Auth/PermissionRegistry.php` — in-memory registry of permission keys.
- `src/Magna/Auth/PermissionMatcher.php` — wildcard matching for grants.
- `src/Magna/Auth/AuthServiceProvider.php` — registers core keys and the `Gate::before` resolver.

### Permission keys

- A key is a string of two or more lowercase dot-separated segments, matching `^[a-z0-9_-]+(\.[a-z0-9_-]+)+$`. Keys never contain wildcards.
- Keys are registered **in code at boot**, never stored as DB rows. A plugin declares its keys in `magna.json` under `"permissions"`; core registers them when the plugin boots. Naming convention: `{plugin-slug}.{resource}.{action}`.
- Roles store **grants** against keys (rows of `RolePermission`, `src/Magna/Auth/RolePermission.php`). Grants may contain wildcards.
- Core keys include `panel.access`, `users.view|manage`, `roles.view|manage`, `settings.view|manage`, `plugins.view|manage`, `licensing.manage`, `audit.view`, `tokens.manage`, `webhooks.manage`, `backup.view|manage|restore`.

`PermissionRegistry` API (core code registers through it; plugins normally just use the manifest):

```php
public function register(string $key, ?string $description = null): void;
public function registerMany(array $permissions): void;   // list of keys, or key => description map
public function has(string $key): bool;
public function all(): array;                             // key => description, sorted
```

### Wildcard grant semantics (`PermissionMatcher::matches($grant, $key)`)

- `*` alone matches every key.
- A **trailing** `*` matches one or more remaining segments: `blog.*` matches `blog.posts.create` and `blog.settings`.
- A `*` in the **middle** matches exactly one segment: `content.*.view` matches `content.article.view`, not `content.article.publish`.

### How the Gate resolves dynamic strings

`AuthServiceProvider::registerGateResolution()` installs one `Gate::before` callback:

1. Not a `Magna\Users\User` -> falls through (`null`).
2. `isSuperAdmin()` -> **allowed**, always (including over policies).
3. Ability has no `.` -> falls through to normal Laravel gates.
4. Ability contains a `.` and is **not registered** in `PermissionRegistry` -> **denied** and a warning is logged. A typo or an undeclared key fails closed.
5. Otherwise -> `$user->hasPermissionGrant($ability)`.

Consequence: any dotted string is a permission key. You never `Gate::define()` your own keys.

### `HasRoles` API

```php
public function roles(): BelongsToMany;
public function assignRole(Role|string $role): void;     // string = role handle; throws InvalidArgumentException if unknown; audits roles.assigned
public function removeRole(Role|string $role): void;     // audits roles.removed
public function hasRole(string $handle): bool;
public function isSuperAdmin(): bool;
public function permissionGrants(): array;               // list<string>, memoized per instance
public function hasPermissionGrant(string $key): bool;   // wildcard-aware; does NOT consult the registry
public function forgetResolvedGrants(): void;
```

`Role` also has `grant(string ...$permissions)`, `revoke(string $permission)`, `grants(): array`.

### Usage

```php
use Illuminate\Support\Facades\Gate;

public function store(Request $request): JsonResponse
{
    Gate::authorize('acme.widgets.manage');   // canonical idiom
    // ...
}
```

Route middleware (`'can:acme.widgets.view'`), `@can('acme.widgets.view')` in Blade, and `NavItem::...->can('acme.widgets.view')` all route through the same resolver.

### Inspecting

`php artisan magna:permissions:list` — table of every registered key, its description, and which roles hold it (super-admin roles always listed). Use it to confirm your manifest keys actually registered.

### Gotchas

- A key used in code but missing from `magna.json` is **denied for everyone except super admins**. This also applies to `MediaSource::permission()` (see Media).
- `hasPermissionGrant()` alone does not reject unregistered keys; only the Gate path does. Prefer `Gate::authorize` / `Gate::allows` / `$user->can()`.
- The HTTP management API (`src/Magna/Management/Controllers/`) puts `Gate::authorize(...)` inside every public action; follow that shape for plugin API controllers.

---

## Auth: login checks and captcha

Plugin-facing contracts live in the SDK (`Magna\Contracts`). Core owns the seam; a security plugin supplies real providers.

### `LoginCheck` + `RegistersLoginChecks`

```php
interface LoginCheck {
    public function surface(): string;          // e.g. 'magna.admin.login'
    public function view(): ?string;            // Blade view to render on the form, or null if invisible
    public function failMode(): FailMode;
    public function assert(array $state, Request $request): void;
}
interface RegistersLoginChecks {
    /** @return list<class-string<LoginCheck>|LoginCheck> */
    public function loginChecks(): array;
}
```

- A check **denies by throwing `Illuminate\Validation\ValidationException`** and continues by returning. It returns no value and must not mutate auth state — there is no approval path a check controls; the real login still runs afterwards.
- On any *other* throwable (a bug), the seam applies `failMode()`: `FailMode::Open` logs and lets login continue (right for captcha); `FailMode::Closed` denies (right for exclusion checks such as an IP allowlist).
- The admin login (`src/Magna/Auth/Filament/Login.php`) uses surface `magna.admin.login` and runs only checks whose `surface()` matches.

### Captcha contracts

```php
interface CaptchaProvider {
    public function enabled(): bool;
    public function provider(): string;
    public function siteKey(string $surface): ?string;
    public function verify(CaptchaAttempt $attempt): CaptchaResult;   // never throws for operational failures
}
final class CaptchaAttempt { public function __construct(public readonly ?string $token, public readonly string $surface, public readonly ?string $ip = null) {} }
final class CaptchaResult  { public static function pass(...): self; public static function fail(array $errorCodes = [], ...): self; /* ->passed */ }
enum CaptchaKeypair: string { case Admin = 'admin'; case Portal = 'portal'; }
final class CaptchaSurface { public function __construct(public readonly string $key, public readonly string $label, public readonly string $group, public readonly CaptchaKeypair $keypair, public readonly bool $defaultEnabled = true) {} }
interface RegistersCaptchaSurfaces { /** @return list<CaptchaSurface> */ public function captchaSurfaces(): array; }
```

- Core binds a null provider (`Magna\Captcha\NullCaptcha`, SDK) so a site with no captcha plugin passes every attempt. A security plugin (the first-party Defence plugin) rebinds `CaptchaProvider`.
- To protect your own form, **declare a surface** (`RegistersCaptchaSurfaces`, key like `acme.portal.login`) so the security plugin can offer a toggle, and **verify server-side** by attaching core's rule to the request validation:

```php
use Magna\Auth\Captcha\Rules\Captcha;

$request->validate([
    'captcha_token' => ['nullable', new Captcha('acme.portal.login')],
]);
```

Rule source: `src/Magna/Auth/Captcha/Rules/Captcha.php`. It is an implicit rule (it runs even when the field is absent) and passes silently when the provider is disabled.

- For tests, the SDK ships `Magna\Captcha\Testing\FakeCaptcha`.

### Gotchas

- Attach the `Captcha` rule only to routes that have **route-level rate limiting**; validation runs before any service-level throttle.
- Never branch on provider internals or error codes in a plugin; the rule deliberately returns one generic failure message.
- The toggle UI is advisory; enforcement is server-side inside the provider. Do not gate security on client state.

### Defence commands (`magna:defence:*`)

These are **not core**: they ship in the first-party Defence plugin (`magna/defence`, `src/Console/`). Registered signatures: `magna:defence:status`, `scan`, `baseline`, `baseline-scan`, `cve-scan`, `audit-snapshot`, `digest`, `enable`, `disable`, `unban {ip?} {--all}`, `purge-events`, `reputation-refresh`, `hub-report`, `test-captcha {surface}`. A plugin does not call them; it only declares surfaces/login checks and lets the plugin act. If the plugin is not installed, none of these commands exist.

---

## Users and Account Centre

- `src/Magna/Users/User.php` — `Magna\Users\User` (**not** `App\Models\User`). ULID primary key (`HasUlids`), `HasRoles`, `Notifiable`, `HasApiTokens` (Sanctum), implements Filament `FilamentUser`/`HasAvatar` and `MustVerifyEmail`. `status` casts to `Magna\Users\UserStatus` (`Active`, `Suspended`). Fillable: `name`, `email`, `password`, `status`, `widget_order`, `avatar_path`. Password is `hashed`; TOTP secret and recovery codes are encrypted at rest and hidden.
- Key plugin-owned user tables by `$user->getAuthIdentifier()` / a string ULID column, not an integer.
- Related Auth services (core internals; use via the container only if you need them): `ApiKeyService` (`src/Magna/Auth/ApiKeyService.php`), `TwoFactorService`, `LoginThrottle`, `PasswordRules`, `SessionInvalidator`, `SuspendedAccessRevoker`. Route middleware aliases registered in `AuthServiceProvider`: `magna.api`, `magna.api.key`, `magna.security-headers`, `magna.admin-csp`, `magna.two-factor`, `magna.two-factor-enrolled`, `magna.force-https`.
- `src/Magna/AccountCentre/` is core's own link between the site and a Magna Account: it is a Settings class (`AccountCentreSettings`, with a `#[Secret]` token) plus a client/controller. It is **not** a CMS admin login and there is no plugin-facing API; do not build on it.

---

## Settings

Settings are **typed classes backed by the `settings` DB table**, admin-editable, cached, and optionally encrypted per field. This is a deliberate pattern: do not replace it with `.env`/config for values an admin should change.

Key files:

- `src/Magna/Settings/Settings.php` — abstract base.
- `src/Magna/Settings/SettingsRepository.php` — `hydrate()` / `persist()`.
- `src/Magna/Settings/SettingValueCodec.php` — encode/decode, `#[Secret]` encryption.
- `src/Magna/Settings/SettingsChangeLogger.php` — audit entry on save.
- `src/Magna/Settings/SettingsCache.php`, `Setting.php` (model: `group`, `key`, `value` json).
- `src/Magna/Settings/Attributes/Secret.php` — `#[Secret]`.
- `src/Magna/Settings/Events/SettingsSaved.php` — fired after a group is saved.

### Defining a Settings class

Public properties are the settings. Defaults on the class are the fallback when nothing is stored.

```php
<?php

declare(strict_types=1);

namespace Acme\Widgets\Settings;

use Magna\Settings\Attributes\Secret;
use Magna\Settings\Settings;

class WidgetsSettings extends Settings
{
    public bool $enabled = true;
    public int $per_page = 20;
    public ?string $endpoint = null;

    #[Secret]
    public ?string $api_key = null;
}
```

### Public API

```php
public static function group(): string;          // snake_case of class basename minus "Settings" -> WidgetsSettings => "widgets"
public static function get(): static;            // static gateway: hydrates from DB (via cache)
public function save(): void;                    // persists changed fields, audits, busts cache, fires SettingsSaved
public function toArray(bool $maskSecrets = false): array;
```

```php
$settings = WidgetsSettings::get();
if ($settings->enabled) { /* ... */ }

$settings->per_page = 50;
$settings->save();
```

### Behaviour worth knowing

- `get()` resolves `SettingsRepository` via `app()` — the one sanctioned "typed static gateway" use of `app()`. Everywhere else constructor-inject.
- `save()` writes only fields that changed since `get()`/last `save()`, plus fields with no stored row. Saving one field cannot revert another session's newer value or re-encrypt an untouched secret.
- A `new WidgetsSettings` (or one from the container) holds class defaults, not stored values. `save()` on it throws `Magna\Settings\Exceptions\SettingsNotLoadedException` once the group already has rows. **Always start from `::get()`.**
- `#[Secret]` values are encrypted with Laravel's `Crypt` (JSON-encoded) before storage and masked as `[secret]` in audit snapshots and `toArray(maskSecrets: true)`. A stored value that cannot be decrypted (rotated `APP_KEY`, or tagged `#[Secret]` after being stored plain) reads as `null`, never a 500 — treat a secret as "re-enterable".
- Every save writes an `settings.changed` audit entry via `SettingsChangeLogger`.
- Listen for `Magna\Settings\Events\SettingsSaved` (carries the group) to react to changes; the cache is already cleared when it fires.

### Admin UI

A plugin that wants a settings screen implements `RegistersSettingsPages`:

```php
interface RegistersSettingsPages {
    /** @return list<class-string> Filament page class names to appear under Settings */
    public function settingsPages(): array;
}
```

Guard the page with a registered permission (declare it in `magna.json`).

### Gotchas

- **Group name collisions:** the group is derived from the class basename only, so `Acme\Widgets\Settings\GeneralSettings` would share the `general` group with core. Give plugin classes a distinctive basename (`WidgetsSettings`, not `Settings`/`GeneralSettings`).
- Property names are the storage keys; renaming one orphans stored data (write a migration).
- A typed property without a default has no value until assigned; give properties defaults.
- Do not read `Setting` rows directly; go through the class.
- Do not "fix" Settings classes into `.env` or config; do keep the methods that use them small.

---

## Media

Key files: `src/Magna/Media/MediaIngestor.php`, `Media.php`, `ConversionPreset.php`, `ConversionPresetRegistry.php`, `MediaUrlResolver.php`, `MediaSourceRegistry.php`, `Console/MediaReconvertCommand.php`, `Jobs/ProcessMediaConversionJob.php`, `Exceptions/`.

### Ingesting a file

Resolve `Magna\Media\MediaIngestor` from the container (it is a singleton) and call:

```php
public function ingest(
    string $sourcePath,
    string $originalFilename,
    ?string $disk = null,
    ?string $folderId = null,
    ?string $alt = null,
    ?string $title = null,
): Media;   // throws MimeTypeNotAllowedException, MediaIngestException
```

```php
public function __construct(private readonly MediaIngestor $ingestor) {}

$media = $this->ingestor->ingest($uploadedFile->getRealPath(), $uploadedFile->getClientOriginalName(), alt: 'Team photo');
```

The pipeline: content-sniff MIME (never the extension) -> allowlist -> per-MIME size guard -> pixel-footprint guard -> raster images are re-encoded (strips EXIF and embedded payloads), SVG is sanitised, other allowed types pass through -> content-addressed storage -> `Media` row -> queued conversion jobs for rasters. Do not write to media storage yourself or bypass this.

### URLs

`MediaUrlResolver` (singleton): `publicUrl(Media $media, ?string $preset = null): string`, `signedUrl(...)` for private disks, `srcset(Media $media): string`, `conversionPath(Media $media, string $preset): ?string`.

### Conversion presets

`ConversionPresetRegistry` ships `thumb` (150x150, fit), `card` (600x400, fit), `hero` (1920x1080, no fit). A plugin may add its own at boot:

```php
$this->app->make(ConversionPresetRegistry::class)->register(
    new ConversionPreset('square', 400, 400, fit: true, generateWebP: true, generateAvif: true),
);
```

API: `register(ConversionPreset)`, `get(string $name): ?ConversionPreset`, `all(): array`.

`php artisan magna:media:reconvert {--preset=} {--id=}` re-queues conversion jobs (all presets and items by default; `--preset` narrows by preset, `--id` by media ULID). Run it after registering a new preset to backfill existing media.

### Media sources (`RegistersMediaSources`)

The Media Library is meant to account for every file on the install. A plugin that stores its **own** files (outside `MediaIngestor`) declares them so the operator can see them:

```php
interface RegistersMediaSources { /** @return iterable<MediaSource> */ public function mediaSources(): iterable; }

interface MediaSource {
    public function key(): string;
    public function label(): string;
    public function permission(): ?string;     // permission needed to see the source; null = anyone with media access
    public function isConfidential(): bool;
    public function count(): int;
    public function items(int $page, int $perPage, string $search = ''): array;   // list<MediaSourceItem>
}

final readonly class MediaSourceItem {
    public function __construct(
        public string $id, public string $name, public string $mimeType,
        public int $sizeBytes = 0, public ?DateTimeInterface $uploadedAt = null,
        public ?string $ownerLabel = null, public ?string $manageUrl = null, public ?string $thumbnailUrl = null,
    ) {}
}
```

Declaring a source does not expose the files: a confidential source lists names and sizes and links back to the plugin's own screen. `MediaSourceRegistry` (`src/Magna/Media/MediaSourceRegistry.php`) exposes `visible()`, `find()`, `all()`.

### Gotchas

- Confidential sources must return a non-null `permission()`, and that key must be declared in `magna.json` — an unregistered key is refused, not matched.
- Ingestion refuses a browser-decodable raster the build cannot re-encode rather than storing it verbatim.
- Conversions are queued; pages should tolerate a missing conversion until the job runs.

---

## Audit log

Key files: `src/Magna/Audit/AuditLog.php`, `Console/AuditExportCommand.php`, `Console/AuditPruneCommand.php`, `Listeners/`.

```php
public static function record(
    string $action,
    ?string $actorId = null,
    ?string $actorType = null,      // 'user' | 'system' by convention
    ?string $ip = null,
    ?Model $subject = null,         // stored as subject_type (morph class) + subject_id
    mixed $before = null,           // json
    mixed $after = null,            // json
): self;
```

```php
use Illuminate\Support\Facades\Auth;
use Magna\Audit\AuditLog;

$actorId = Auth::id();
AuditLog::record(
    action: 'acme.widget.archived',
    actorId: $actorId !== null ? (string) $actorId : null,
    actorType: $actorId !== null ? 'user' : 'system',
    ip: request()->ip(),
    subject: $widget,
    before: ['status' => 'active'],
    after: ['status' => 'archived'],
);
```

- Entries are **immutable**: `save()` on an existing row and `delete()` both throw `LogicException`. Retention is handled only by the prune command.
- Namespace your `action` strings (`acme.widget.archived`); core uses `roles.assigned`, `settings.changed`, `backup.completed`, etc.
- Never put secrets, passwords, tokens or full personal data in `before`/`after`.
- Commands: `magna:audit:export {--from=} {--to=}` (JSON lines for SIEM ingestion, dates `Y-m-d`), `magna:audit:prune {--days=365}`.
- Viewing the log requires the `audit.view` permission.

---

## Privacy (personal data)

Key files: `src/Magna/Privacy/PrivacyServiceProvider.php`, `Commands/`, and the SDK contract `HandlesPersonalData`.

A plugin that stores personal data tied to a user **must** implement `Magna\Contracts\HandlesPersonalData` on its plugin class:

```php
interface HandlesPersonalData {
    public function exportPersonalData(Authenticatable $user): array;   // merged into the export archive under the plugin's name
    public function erasePersonalData(Authenticatable $user): void;     // delete or anonymise this plugin's data
}
```

Key your data by `$user->getAuthIdentifier()`; the SDK type is Laravel's `Authenticatable`, not the concrete `User`.

Commands:

- `magna:privacy:export {identifier?} {--id=}` — build a GDPR export archive for a user (email or ULID).
- `magna:privacy:erase {identifier?} {--id=} {--force}` — erase a user's data. Before doing anything irreversible it checks every enabled plugin; if any does not implement `HandlesPersonalData` it refuses unless `--force` is given, then lists the plugins that may retain data.
- `magna:privacy:purge-exports` — remove generated export archives.

### Gotchas

- Erasure is irreversible and destructive; never invoke it from plugin code on your own initiative.
- Do not assume whether the core user row is already anonymised when `erasePersonalData()` runs (the SDK docblock and the command's own comments disagree on ordering); key off the identifier you are handed and tolerate either state.
- An enabled plugin without the contract makes erasure "incomplete" by design — implement it even if your export is `[]`.

---

## Notifications (admin bell) and Notices

### Bell notifications

Admin bell notifications are Filament database notifications. Core's shared helper is `src/Magna/Admin/Notifications/NotificationRecipients.php`:

```php
public static function superAdmins(): Collection;                                            // Collection<int, User>
public static function notifyDashboard(string $title, string $body, string $status = 'info'): void;
// $status: 'success' | 'danger' | 'warning' | anything else => info
```

```php
use Magna\Admin\Notifications\NotificationRecipients;

NotificationRecipients::notifyDashboard('Import finished', '120 widgets imported.', 'success');
```

It sends to **every super-admin** and uses `notifyNow()`, not `sendToDatabase()`: Filament's database notification implements `ShouldQueue`, so `sendToDatabase()` only enqueues, and installs without a worker never deliver it. To notify a specific user yourself, follow the same shape:

```php
use Filament\Notifications\Notification;

$user->notifyNow(Notification::make()->title('Hello')->body('...')->success()->toDatabase());
```

### `DeferredNotifier` (mail and other channels)

`src/Magna/Notifications/DeferredNotifier.php` (final, constructor-injected `Application`):

```php
public function send(array|object $recipients, BaseNotification $notification): void;      // runs in a terminating callback, after the response
public function sendNow(array|object $recipients, BaseNotification $notification): void;   // immediate; use from console commands / scheduled work
```

Both call `Notification::sendNow` (so `ShouldQueue` on the notification is ignored) and swallow failures into a `Log::warning` — a delivery failure never breaks the request. Use `send()` in HTTP requests, `sendNow()` in commands and jobs. Do not rely on `ShouldQueue` notifications reaching users on sites without a queue worker.

### Notices

`src/Magna/Notices/` (`DashboardNotice`, the dashboard banner Livewire component) is the owner-authored dashboard banner (announcements, system-upgrade, welcome) synced from the update check-in. It is core-internal and **not a plugin API**; a plugin that wants to tell an admin something uses a bell notification, a Filament notification, or its own page.

---

## Webhooks

Key files: `src/Magna/Webhooks/WebhookDispatcher.php`, `WebhookSubscription.php`, `WebhookDelivery.php`, `WebhookEventSubscriber.php`, `Jobs/DispatchWebhookJob.php`, `Support/`, `Console/WebhookDeliveriesPruneCommand.php`; management API `src/Magna/Management/Controllers/WebhookController.php`.

### Declaring events

```php
interface RegistersWebhookEvents {
    /** @return list<string> Event keys this plugin can fire, e.g. "acme.widget.created" */
    public function webhookEvents(): array;
}
```

Core events: `entry.created|published|updated|unpublished|deleted`, `media.created|deleted`. Namespace your own keys with your plugin slug.

### Firing an event

Resolve `Magna\Webhooks\WebhookDispatcher` (constructor injection) and call:

```php
public function fire(string $eventKey, array $data): void;
```

```php
$this->webhooks->fire('acme.widget.created', ['id' => $widget->id, 'name' => $widget->name]);
```

`fire()` matches every **active** subscription that subscribes to the key, writes a `WebhookDelivery` row (`pending`), and queues `DispatchWebhookJob`. The payload is your `$data` plus `event` and an ISO-8601 `timestamp`.

### Delivery behaviour

- Up to 6 attempts (1 + 5 retries) with exponential backoff; terminal failures are marked `dead`; success is `delivered`. Every attempt state lives in the delivery log (`webhook_deliveries`).
- Payloads are signed per subscription (`Support/WebhookSigner.php`); target URLs pass an outbound URL guard (`WebhookUrlGuard`, `NotPrivateUrlRule`) and redirects are not followed.
- Admins manage subscriptions through the management API, which requires `webhooks.manage`.
- `php artisan magna:webhooks:prune-deliveries {--days=90}` trims the delivery log.

### Gotchas

- `webhookEvents()` is currently documentation/validation metadata: subscriptions store event keys as strings and are matched at fire time, so firing an undeclared key still delivers to matching subscriptions. Declare your keys anyway.
- Keep payloads small and free of secrets and unnecessary personal data; they leave the server.
- Firing is cheap and queued; do not wrap it in your own HTTP calls.

---

## Backup

Key files: `src/Magna/Backup/BackupService.php`, `RunBackupJob` (`Jobs/RunBackupJob.php`), `BackupRunOutcomeRecorder.php`, `BackupRun.php`, `BackupResult.php`, `RestoreService.php`, `Jobs/RestoreBackupJob.php`, `Console/BackupRunCommand.php`, `Console/BackupPruneCommand.php`. Settings: `Magna\Settings\BackupSettings`.

- `php artisan magna:backup:run` dispatches `RunBackupJob::dispatch(BackupRun::TYPE_SCHEDULED, null)` using the current Backup Manager settings. `php artisan magna:backup:prune` applies retention.
- `BackupRun` holds history: `TYPE_SCHEDULED|TYPE_MANUAL`, `STATUS_PENDING|RUNNING|SUCCESS|FAILED`.
- `BackupRunOutcomeRecorder::succeeded(BackupRun $run, BackupResult $result, ?string $actorId)` / `failed(BackupRun $run, Throwable $e, ?string $actorId)` update the run row and write the `backup.completed` / failure audit entry. It exists so the job only orchestrates; it is the model for how to split a job.
- Permissions: `backup.view`, `backup.manage` (settings, manual runs, download), `backup.restore` (overwrites live database and files).
- The backup download route requires `backup.manage` via `can:` middleware, not just an unguessable link.

### Gotchas

- A plugin does not trigger backups or restores programmatically; there is no plugin-facing contract. Store your data in the DB or on configured disks so core's backup covers it, and do not place state in unmanaged paths.
- Never call restore from plugin code.

---

## Errors, System, Support

### Errors

`src/Magna/Errors/ErrorPagesServiceProvider.php` replaces the framework's stock HTTP error pages with Magna's. It appends its views directory to `view.paths` (appended, so a site's own `resources/views/errors` keeps the last word) and registers a `magna-errors` view namespace for the shared page shell and the database-unavailable page. `DatabaseUnavailableResponse` renders that page directly when the database is down. Plugins do not extend this; throw normal HTTP exceptions (`abort(404)`) and let core render them. API controllers throw `NotFoundHttpException`, which the API handler renders as `{"message": "..."}`.

### System

`src/Magna/System/SystemHealthCollector.php` (final) gathers diagnostics for the System Info page: `backupHealth()`, `bootTimeMs()`, `cacheLatencyMs()`, `opcacheStatus()`, `queuePendingCount()`, `queueOldestPendingMinutes()`, and others. It is core-internal; do not depend on it.

### Support (shared helpers)

`src/Magna/Support/` holds small stateless helpers. The ones a plugin may reasonably use:

- `Runtime::isOctane(): bool`, `Runtime::extendTimeLimit(int $seconds): void`.
- `Bytes::human(int|float $bytes): string`.
- `Version::bare(?string)`, `Version::label(?string)`, `Version::isNewer(?string $candidate, ?string $installed): bool`.
- `AtomicFile::write(string $path, string $contents): bool`.
- `OriginResolver::requestOrigin(Request)`, `isSameRequestOrigin(string, Request)`, `configuredHost()`, `configuredOrigin()`.
- `ZipEntryGuard::unsafeName(string $name): bool`, `isSymlinkEntry(ZipArchive, int $index): bool` — use when extracting any user-supplied zip.

The remaining classes (`DirectorySwap`, `ComposerLoader`, `StaleClassMap`, `ConfigDrift`, `ViewPaths`, `InstallFingerprint`, `OctaneWarmList`, …) serve the updater and boot path and are internal.

---

## Rules for agents

**Do**

- Authorize every plugin action with `Gate::authorize('plugin.resource.action')` inside the action itself.
- Declare every permission key in `magna.json` (`{plugin-slug}.{resource}.{action}`) so it registers; confirm with `php artisan magna:permissions:list`.
- Store admin-editable configuration in a `Magna\Settings\Settings` subclass with a distinctively named class; load with `::get()`, mark secrets `#[Secret]`.
- Ingest files through `MediaIngestor::ingest()`; declare plugin-owned file stores with `RegistersMediaSources`.
- Record meaningful state changes with `AuditLog::record(...)`, namespaced action strings, no secrets.
- Implement `HandlesPersonalData` if you store anything tied to a user, keyed by `getAuthIdentifier()`.
- Emit webhooks through `WebhookDispatcher::fire()` and declare keys with `RegistersWebhookEvents`.
- Send bell notifications with `notifyNow()` / `NotificationRecipients::notifyDashboard()`; use `DeferredNotifier` for mail/other channels.
- Protect login-style forms with a declared `CaptchaSurface` and core's `Captcha` rule on a rate-limited route.
- Constructor-inject collaborators. `app()` is allowed only in the narrow static-gateway shape.

**Don't**

- Don't use Spatie permissions, write Policy classes, or `Gate::define()` dotted keys.
- Don't put runtime-editable values in `.env` or config; don't read the `settings` table directly.
- Don't call `new SomeSettings` then `save()`; don't use the bare class basename `GeneralSettings`/`Settings` for a plugin group.
- Don't use `sendToDatabase()` for bell notifications or rely on `ShouldQueue` notifications on queue-less installs.
- Don't edit or delete audit rows, and don't log secrets or full personal data.
- Don't store files outside `MediaIngestor` without declaring a media source; don't trust file extensions.
- Don't reference `App\Models\User`; use `Magna\Users\User`.
- Don't build on core-internal classes (`Notices`, `AccountCentre`, `SystemHealthCollector`, updater helpers in `Support`) — only on `Magna\Contracts` and the APIs listed above.
- Don't invoke `magna:privacy:erase`, backup restore, or Defence commands from plugin code.
