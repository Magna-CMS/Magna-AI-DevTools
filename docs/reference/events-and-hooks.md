# Events, hooks and webhooks

> Written against Magna core 1.7.x (SDK 1.9.x).

What a plugin can listen to (Laravel events dispatched by core and first-party plugins), which SDK "hook" contracts exist, and the outbound webhook system (event keys, payload envelope, signature, retries, SSRF guard, management API). Queues, scheduler and caches are in [queues-scheduler-and-caching.md](queues-scheduler-and-caching.md). Contract detail is in [../architecture/extension-points.md](../architecture/extension-points.md); the management HTTP API is in [http-api.md](http-api.md).

Source of truth: `src/Magna/Content/Events`, `Media/Events`, `Settings/Events`, `Frontend/Events`, `Updater/Events`, `Delivery/DeliveryServiceProvider.php`, `Delivery/Listeners`, `Audit/AuditServiceProvider.php`, `Webhooks/*`, `Management/Controllers/Webhook*Controller.php`, `Management/routes/api.php`, SDK `src/Contracts`, `src/Plugins/Plugin.php`.

## 1. Core event classes

All events below are plain Laravel events. **Every listener documented here runs synchronously** inside the request/command that dispatched the event (no core listener implements `ShouldQueue`). Heavy work done by a listener (webhook delivery, edge purge) is itself queued as a job by the listener. Do not do slow work in a listener; dispatch a job.

### 1.1 Inventory (generated)

| Event | Constructor payload | Origin |
|---|---|---|
| `Magna\Content\Events\EntryCreated` | `Magna\Content\Entry $entry`, `?string $actorId` | core |
| `Magna\Content\Events\EntryDeleted` | `Magna\Content\Entry $entry`, `?string $actorId` | core |
| `Magna\Content\Events\EntryPublished` | `Magna\Content\Entry $entry`, `?string $actorId` | core |
| `Magna\Content\Events\EntryUnpublished` | `Magna\Content\Entry $entry`, `?string $actorId` | core |
| `Magna\Content\Events\EntryUpdated` | `Magna\Content\Entry $entry`, `?string $actorId` | core |
| `Magna\Frontend\Events\PublicContentChanged` | `array $tags`, `bool $everything`, `string $source` | core |
| `Magna\Frontend\Events\PublicUrlsMoved` | `array $moves`, `string $source` | core |
| `Magna\Media\Events\MediaCreated` | `Magna\Media\Media $media`, `?string $actorId` | core |
| `Magna\Media\Events\MediaDeleted` | `Magna\Media\Media $media`, `?string $actorId` | core |
| `Magna\Settings\Events\SettingsSaved` | `string $group` | core |
| `Magna\Updater\Events\CoreUpdateFailed` | `string $from`, `string $to`, `string $reason`, `bool $rolledBack` | core |
| `Magna\Updater\Events\CoreUpdated` | `string $from`, `string $to` | core |
| `Magna\Defence\Events\CaptchaFailed` | `string $surface`, `string $provider`, `?string $ip`, `array $errorCodes`, `?string $hostname`, `?string $action`, `string $type`, `string $severity`, `?string $identity` | plugin:defence |
| `Magna\Defence\Events\CaptchaPassed` | `string $surface`, `string $provider`, `?string $ip`, `?string $hostname`, `?string $action` | plugin:defence |
| `Magna\Seo\Events\SubjectChanged` | `string $url`, `string $source` | plugin:seo |
| `Magna\MessageLite\Events\MessageCreated` | `string $conversationId`, `string $messageId`, `array $message` | plugin:message-lite |
| `Magna\MessageLite\Events\MessageEdited` | `string $conversationId`, `array $message` | plugin:message-lite |
| `Magna\MessageLite\Events\MessageWithdrawn` | `string $conversationId`, `string $messageId` | plugin:message-lite |
| `Magna\MessageLite\Events\ConversationUpdated` | `string $conversationId`, `?string $kind`, `?string $name`, `?string $topic` | plugin:message-lite |
| `Magna\MessageLite\Events\ReadCursorAdvanced` | `string $conversationId`, `string $userId`, `string $lastReadAt` | plugin:message-lite |
| `Magna\MessageLite\Events\UserTyping` | `string $conversationId`, `string $userId`, `?string $userName` | plugin:message-lite |

(The inventory also lists `Magna\Defence\Events\DefenceEventRecorder` and `DefenceWebhookEvents`; these are not events — a recorder service and a key map. Ignore them as listen targets.)

### 1.2 When each is dispatched and who consumes it

| Event | Dispatched by | Core/plugin listeners |
|---|---|---|
| `EntryCreated` | `Content\EntryManager` — create (`:77`) and translation create (`:387`) | `WebhookEventSubscriber` (→ `entry.created`) |
| `EntryUpdated` | `EntryManager` — update (`:134`) and revision restore (`:332`) | `DeliveryCacheInvalidator`, `WebhookEventSubscriber`, Pages plugin page-cache purge |
| `EntryPublished` | `EntryManager` — create-as-published (`:80`), publish (`:175`), scheduled/derived publish (`:454`) | `DeliveryCacheInvalidator`, `WebhookEventSubscriber`, Pages plugin page-cache purge |
| `EntryUnpublished` | `EntryManager::unpublish` (`:190`) | same three consumers |
| `EntryDeleted` | `EntryManager` delete (`:247`; payload is a copy of the entry) | same three consumers |
| `MediaCreated` / `MediaDeleted` | `Management\Controllers\MediaController` store (`:61`) / destroy (`:93`) — **the only dispatch sites found in `src/`**; verify before assuming admin-panel uploads fire them | `DeliveryCacheInvalidator`, `WebhookEventSubscriber` |
| `SettingsSaved` | `Settings\SettingsRepository::persist()` (`:74`) — the single write path of every typed settings class, so any screen/command/job that saves settings fires it. Carries the group name only, never values (read them from the typed class) | Pages plugin (flushes page cache for groups `general`, `theme`, `seo`) |
| `PublicContentChanged` | Core `Frontend\RenderedOutputRefresher::outputChanged()` (`::all()`, after a theme/plugin file install/update/switch); plugins dispatch it for their own content (blog does) | Pages plugin page cache (`PurgePageCache::handlePublicContentChanged`) |
| `PublicUrlsMoved` | Plugins that change public URLs (blog: category/post slug, permalink settings) | Pages plugin `RecordMovedUrlRedirects` |
| `CoreUpdated` | `Plugins\PluginUpgradeHooks` (`:64`), once per update after every enabled plugin's `upgrade()` ran; a repair re-apply fires it with `from === to` | none in core |
| `CoreUpdateFailed` | `Updater\Run\RunRollback` (`rolledBack: true`) and `Updater\Run\UpdateFinalizer` (`rolledBack: false`) | `Updater\Listeners\NotifyCoreUpdateFailed` (registered with `Event::listen` in `UpdaterServiceProvider`) |
| `CaptchaFailed` | Defence `Captcha\TurnstileProvider` (3 sites) | Defence `RecordCaptchaOutcome` |
| `SubjectChanged` | Blog `Seo\PostSeoMeta` (guarded by `class_exists`); any content plugin | SEO `PingIndexNow`, `PurgeGeneratedFiles` |
| `MessageCreated` | Message Lite `Services\MessageService::publish()` (`:109`) | Message Lite `QueueMessageDeliveries` (queues push/email jobs) |

Constructor/field shapes you need when listening:

- `EntryCreated|Updated|Published|Unpublished|Deleted`: `public readonly Entry $entry`, `public readonly ?string $actorId`. `$entry->id`, `$entry->getHandle()` (content type handle), `$entry->status->value`.
- `MediaCreated|MediaDeleted`: `public readonly Media $media`, `public readonly ?string $actorId`.
- `PublicContentChanged`: `new PublicContentChanged(array $tags = [], bool $everything = false, string $source = '')`, factories `PublicContentChanged::tagged(array $tags, string $source = ''): self` (tags de-duplicated) and `PublicContentChanged::all(string $source = ''): self`. Uses `Dispatchable`, so `PublicContentChanged::dispatch(...)` works. `$source` is for logs only — never branch on it.
- `PublicUrlsMoved`: `new PublicUrlsMoved(array $moves, string $source = '')`; `$moves` is `list<Magna\Frontend\UrlMove>`; no-op moves (`from === to`) are filtered out in the constructor. `new UrlMove(string $from, string $to, int $status = 301)` accepts only 301, 302, 307, 308 (else `InvalidArgumentException`); paths are normalised to a leading `/`.
- `CoreUpdated|CoreUpdateFailed` are `final readonly` value objects.

### 1.3 How a plugin listens

In the plugin entry class (`extends Magna\Plugins\Plugin`), in `boot()`, use the SDK helper:

```php
// Plugin::listen(string $event, string|\Closure $listener): void   (protected)
public function boot(): void
{
    $this->listen(\Magna\Content\Events\EntryPublished::class, \Acme\Widgets\Listeners\SyncOnPublish::class);
}

// Acme\Widgets\Listeners\SyncOnPublish
public function handle(\Magna\Content\Events\EntryPublished $event): void
{
    if ($event->entry->getHandle() !== 'article') {
        return;
    }
    \Acme\Widgets\Jobs\SyncArticle::dispatch($event->entry->id); // queue slow work
}
```

`listen()` is a thin wrapper over `app('events')->listen()`. `Event::listen(Event::class, [Class::class, 'method'])` and `Event::subscribe(Subscriber::class)` (a class with `subscribe(Dispatcher $events): array`, as `WebhookEventSubscriber` does) work equally; Pages and Defence use both styles. Rules:

- Register in `boot()`, not `register()`.
- Never call `Event::forget(...)` on core events. `PluginSecurityGuard` snapshots whether the core `Illuminate\Auth\Events\Login` / `Failed` listeners are still registered before and after plugin boot and reverts removal.
- A dispatch of a first-party plugin's event (e.g. `SubjectChanged`) from another plugin must be guarded with `class_exists(...)` because the owning plugin may be absent.

## 2. Framework events Magna listens to or dispatches

| Event | Magna side | Detail |
|---|---|---|
| `Illuminate\Auth\Events\Login` | Listener `Audit\Listeners\RecordLoginSuccess` (`Event::listen` in `AuditServiceProvider`) | Records the login in the audit log. Defence plugin additionally listens (`AlertOnNewSignIn`). |
| `Illuminate\Auth\Events\Failed` | Listener `Audit\Listeners\RecordLoginFailure`; also **dispatched** by `Auth\Http\Controllers\TwoFactorChallengeController` (`:95`, credentials array `['email' => …, 'two_factor' => true]`) when a 2FA challenge fails | Defence plugin listens (`AlertOnFailedSurge`, `DetectCredentialStuffing`). |
| `Illuminate\Auth\Events\Registered` | Dispatched by `RegisterController` | No core listener found. |
| `Illuminate\Auth\Events\Verified` | Dispatched by `EmailVerificationController` | No core listener found. |
| `Illuminate\Auth\Events\PasswordReset` | Dispatched by `ResetPasswordController` | No core listener found. |

Prefer these framework events over wrapping the auth controllers when a plugin needs login/registration side effects.

## 3. SDK hook contracts (index)

Interfaces in `Magna\Contracts\` that a plugin entry class implements; core calls them at the matching lifecycle point. Detail, signatures and wiring: [../architecture/extension-points.md](../architecture/extension-points.md) and [plugin-runtime-and-distribution.md](plugin-runtime-and-distribution.md). Verified against the SDK `sdk` inventory (1.9.x).

| Contract | Method(s) | Hooks |
|---|---|---|
| `RegistersAdminResources` | `adminResources(): array` | Filament resource classes in the admin panel |
| `RegistersAdminNavigation` | `adminNavigation(): NavGroup` | A sidebar navigation group |
| `RegistersDashboardWidgets` | `dashboardWidgets(): array` | Admin dashboard widgets |
| `RegistersSettingsPages` | `settingsPages(): array` | Pages under Settings |
| `RegistersCommands` | `commands(): array` | Artisan commands (console only) |
| `RegistersBlocks` | `blocks(): array` | Block definitions into `BlockRegistry` |
| `RegistersDataSources` | `dataSources(): array` | Data sources for the Pages Loop block |
| `RegistersDynamicTags` | `dynamicTags(): array` | Named live values for dynamic content |
| `RegistersDisplayConditions` | `displayConditions(): array` | Named show/hide rules for blocks |
| `RegistersMediaSources` | `mediaSources(): iterable` | Plugin-owned files listed in the media library (`MediaSource` / `MediaSourceItem`) |
| `RegistersSiteKitSections` | `siteKitSections(): array` | Sections of a site-kit bundle (`SiteKitSection`, optional `RemovesSiteKitRows`) |
| `RegistersWebhookEvents` | `webhookEvents(): array` | Declares custom webhook event keys (see §4) |
| `RegistersLoginChecks` | `loginChecks(): array` | Pre-authentication checks (`LoginCheck`: `surface()`, `view()`, `failMode()`, `assert(array $state, Request $request)`; `FailMode::Open|Closed`) |
| `RegistersCaptchaSurfaces` | `captchaSurfaces(): array` | Captcha-protectable forms (`CaptchaSurface`) |
| `ExtendsEntryForm` | `entryFormExtensions(string $contentType): array` | Extra fields/tabs on the entry form |
| `ExtendsEntryTable` | `entryTableColumns(string $contentType): array`, `entryTableFilters(string $contentType): array` | Extra columns/filters on the entry table |
| `DecoratesDeliveryResponse` | `decorateDeliveryEntry(string $contentType, string $entryId, array &$payload): void` (payload passed **by reference**; modify in place) | Adds keys to Delivery API entry payloads |
| `ProvidesFrontendPages` | `frontendPages(): array` | Public pages mounted by the Pages plugin |
| `HandlesPersonalData` | `exportPersonalData(Authenticatable $user): array`, `erasePersonalData(Authenticatable $user): void` | GDPR export/erase |

Other SDK types that are *not* hooks: `CaptchaProvider` (+ `CaptchaAttempt`, `CaptchaResult`, `CaptchaKeypair`, `NullCaptcha`, `Testing\FakeCaptcha`), `Nav\NavGroup`/`NavItem`, `Plugins\Plugin`/`Manifest`/`ManifestValidator`/`DependencyResolver`. `docs/architecture/extension-points.md` lists only 11 contracts in its table (header says SDK 1.8); the 19 above are the SDK 1.9 set.

## 4. Webhooks

Outbound HTTP POSTs to subscriber URLs when events happen. Source: `src/Magna/Webhooks/*`.

### 4.1 Event catalogue

| Event key | Payload keys (besides `event`, `timestamp`) | Fired by |
|---|---|---|
| `entry.created` | `entry_id`, `entry_type`, `status` | core (`EntryCreated`) |
| `entry.updated` | `entry_id`, `entry_type`, `status` | core (`EntryUpdated`) |
| `entry.published` | `entry_id`, `entry_type`, `status` | core (`EntryPublished`) |
| `entry.unpublished` | `entry_id`, `entry_type`, `status` | core (`EntryUnpublished`) |
| `entry.deleted` | `entry_id`, `entry_type` | core (`EntryDeleted`) |
| `media.created` | `media_id`, `mime_type`, `filename` | core (`MediaCreated`) |
| `media.deleted` | `media_id`, `filename` | core (`MediaDeleted`) |
| `blog.post.published` | `post_id`, `slug`, `status`, `title` | Blog plugin |
| `blog.post.updated` | `post_id`, `slug`, `status`, `title` | Blog plugin (not for autosaves) |
| `blog.post.deleted` | `post_id`, `slug` | Blog plugin |

Defence plugin keys (payload: `type`, `severity`, `surface`, `ip_hash` — hashes only, never raw IP/email): `defence.attack_detected`, `defence.ip_blocked`, `defence.firewall_blocked`, `defence.new_device`, `defence.exfil_mass_read`, `defence.exfil_export`, `defence.enumeration`, `defence.admin_action`, `defence.scrape_enumeration`, `defence.honeypot`, `defence.credential_stuffing`, `defence.session_anomaly`, `defence.autoblock`, `defence.reputation_hit`, `defence.exfil_canary`. Defence fires only high-signal types (captcha failures and learning-mode firewall entries are not sent).

`WebhookController::CORE_EVENTS` lists the seven core keys, but **subscription validation does not restrict `events.*`** (`['required','string']` only). Subscriptions are matched by exact string at fire time, so a typo subscribes to nothing, silently.

`RegistersWebhookEvents::webhookEvents(): array` returns `list<string>` of keys. In 1.7 core calls it at boot and discards the result (documentation/validation metadata only). Declare keys anyway.

### 4.2 Firing from a plugin

```php
// $this->webhooks is a constructor-injected Magna\Webhooks\WebhookDispatcher
$this->webhooks->fire('acme.widget.created', ['widget_id' => $widget->id, 'name' => $widget->name]);
```

`WebhookDispatcher::fire(string $eventKey, array $data): void` loads all `active = true` subscriptions, skips those whose `events` array does not contain the key (`subscribesTo`, strict `in_array`), creates one `WebhookDelivery` row per match (`status = pending`, `attempts = 0`, payload = `$data` merged with `event` and `timestamp` — **these two keys override same-named keys in `$data`**) and queues `Webhooks\Jobs\DispatchWebhookJob` with the delivery id. Do not put secrets or PII in `$data`: it is stored in `webhook_deliveries.payload` and returned by nothing public, but is sent to every subscriber.

### 4.3 Delivery request (exact)

`DispatchWebhookJob` → `Support\WebhookSender::send()`:

- Method/URL: `POST {subscription.url}`.
- Body: the delivery `payload` encoded with `json_encode` (no pretty print), sent as `application/json`. Example:

```json
{"entry_id":"01J...","entry_type":"article","status":"published","event":"entry.published","timestamp":"2026-12-26T10:15:00+00:00"}
```

- Headers set by Magna: `X-Magna-Signature-256: sha256=<hex>` and `X-Magna-Timestamp: <unix seconds>` (plus `Content-Type: application/json` and the HTTP client defaults). There is **no** event-name, delivery-id or retry-count header: read `event` from the body.
- Timeout 10 s (`Http::timeout(10)`). Redirects are **not followed** (`allow_redirects => false`); a 3xx is a failure.
- Success = HTTP 2xx (`$response->successful()`). Response code and first 2000 chars of the body are stored on the delivery.

### 4.4 Signature scheme and receiver verification

`Support\WebhookSigner::sign($payload, $secret, $timestamp)` = `'sha256=' . hash_hmac('sha256', $timestamp . '.' . $payload, $secret)`, where `$payload` is the exact raw request body and `$secret` the subscription's secret. The timestamp is recomputed on every attempt (retries get a new timestamp and signature).

Receiver, in PHP:

```php
$raw = file_get_contents('php://input');
$ts  = (int) ($_SERVER['HTTP_X_MAGNA_TIMESTAMP'] ?? 0);
$sig = $_SERVER['HTTP_X_MAGNA_SIGNATURE_256'] ?? '';
$expected = 'sha256='.hash_hmac('sha256', $ts.'.'.$raw, $SECRET);
if (! hash_equals($expected, $sig) || abs(time() - $ts) > 300) {
    http_response_code(401); exit;
}
```

Rules for receivers: verify against the raw bytes (not re-encoded JSON); compare in constant time; enforce your own replay window (Magna does not; 300 s is a suggestion); make handlers idempotent (a delivery can arrive more than once, and there is no delivery id header, so de-duplicate on `event` + entity id + `timestamp` as appropriate).

### 4.5 Retry, backoff, failure states

- `DispatchWebhookJob`: `$tries = 6` (1 + 5 retries), `backoff()` = `[60, 120, 240, 480, 960]` seconds. Queue: default queue, default connection (no `onQueue`/`onConnection`).
- Delivery `status` values: `pending` (created / re-queued), `failed` (an attempt failed, will retry), `delivered`, `dead` (retries exhausted via `failed()` hook, payload not encodable, or URL blocked). `attempts` and `last_attempt_at` are updated each attempt.
- A transport exception or non-2xx makes the job throw `RuntimeException` so the queue retries it; after the final attempt `failed()` marks the delivery `dead` unless already `delivered`.
- A webhook queued with no queue worker never leaves `pending`; see [queues-scheduler-and-caching.md](queues-scheduler-and-caching.md) §1.

### 4.6 URL guard (SSRF protection)

`Support\WebhookUrlGuard` (used by `NotPrivateUrlRule` on create/update **and** again inside `DispatchWebhookJob` before every attempt):

- Scheme must be `http` or `https`; host must be present.
- Host is resolved (IP literals accepted; otherwise `dns_get_record` A/AAAA); **unresolvable hosts are rejected (fail closed)**.
- Every resolved address must pass `FILTER_VALIDATE_IP` with `FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE` (blocks RFC1918, loopback, link-local incl. cloud metadata, other reserved ranges, IPv4 and IPv6).
- The connection is pinned to the validated IP (`CURLOPT_RESOLVE`) while Host/SNI/cert validation use the original hostname, so DNS rebinding between check and connect is closed.
- A URL blocked at send time marks the delivery `dead` with `response_body` = `Blocked: …`.
- Consequence for integrators: webhook receivers must be on public addresses. Local development targets (`localhost`, `127.0.0.1`, LAN IPs) are rejected at create/update time; use a public tunnel hostname.

### 4.7 Management API

Under `/api/v1/manage` (middleware `magna.api:management`, management bearer token), every action requires `Gate::authorize('webhooks.manage')`. Full request/response conventions: [http-api.md](http-api.md).

| Method + URI | Controller@action | Notes |
|---|---|---|
| `GET /webhooks` | `WebhookController@index` | `{"data":[…]}`, newest first |
| `POST /webhooks` | `store` | body `url` (required, URL, ≤2048, passes `NotPrivateUrlRule`), `events` (required array ≥1 of strings), `description` (nullable ≤500). Secret is generated server-side (`Str::random(32)`). `201` |
| `GET /webhooks/{webhook}` | `show` | |
| `PUT /webhooks/{webhook}` | `update` | `url`, `events`, `active` (bool), `description` — all optional; the secret cannot be changed or rotated |
| `DELETE /webhooks/{webhook}` | `destroy` | `204` |
| `GET /webhooks/{webhook}/deliveries` | `WebhookDeliveryController@index` | paginated (`data`, `meta`), newest first |
| `POST /webhooks/{webhook}/deliveries/{delivery}/retry` | `retry` | `422 {"message":"Delivery already succeeded."}` if `delivered`; otherwise resets to `pending`/`attempts 0` and re-queues |

Subscription resource keys: `id`, `url`, `secret`, `events`, `active`, `description`, `created_at`, `updated_at`. The secret is returned on every read (index/show/store), so it is retrievable by any holder of `webhooks.manage` at any time. Delivery resource keys: `id`, `subscription_id`, `event`, `status`, `attempts`, `last_attempt_at`, `response_code`, `response_body`, `created_at`, `updated_at`.

Permission: `webhooks.manage` ("Create, update, and delete webhook subscriptions; view delivery logs"), registered by `WebhookServiceProvider`.

### 4.8 Delivery log retention

One `webhook_deliveries` row is written per active matching subscription per event. `php artisan magna:webhooks:prune-deliveries {--days=90}` deletes rows with `created_at` older than `--days` (minimum 1). Core schedules it daily (`WebhookServiceProvider`, `->daily()` = `0 0 * * *`); it only runs if `schedule:run` is invoked every minute.

## Rules for agents

- Listen to `Entry*`, `Media*`, `SettingsSaved`, `PublicContentChanged` rather than wrapping `EntryManager` or controllers; register listeners in the plugin's `boot()` through `$this->listen(...)`.
- Treat all core listeners as synchronous; queue anything slow from inside a listener.
- Never `Event::forget()` a core event; never rely on a listener mutating the event (events are read-only value objects).
- Do not assume `MediaCreated` fires for every upload path; verify the dispatch site you depend on.
- Emit plugin webhooks through `WebhookDispatcher::fire()`; do not insert `WebhookDelivery` rows by hand. Declare keys in `RegistersWebhookEvents` and document the payload keys.
- Keep webhook payloads free of secrets and raw PII; `event` and `timestamp` are reserved keys.
- When documenting or building a receiver, always verify `X-Magna-Signature-256` over `timestamp.rawBody` with a constant-time compare and your own replay window; never skip verification.
- Webhook URLs must resolve to public IPs; do not try to point a subscription at private/loopback targets or add redirects.
- Do not log or echo a subscription `secret`; it is returned by the management API on every read.
- Guard cross-plugin event dispatch/listening with `class_exists` for events owned by optional plugins.
