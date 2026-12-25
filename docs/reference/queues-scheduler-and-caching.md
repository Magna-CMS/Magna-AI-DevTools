# Queues, scheduler and caching

> Written against Magna core 1.7.x (SDK 1.9.x).

How background work runs (queued jobs, the Laravel scheduler) and every cache layer a plugin or integrator touches (delivery response/ETag caches, edge/CDN purge, settings cache, public page-cache events). Event and webhook details are in [events-and-hooks.md](events-and-hooks.md).

Source of truth: `src/Magna/MagnaServiceProvider.php` (~221-235), `Settings/PerformanceSettings.php`, `Settings/PerformanceServiceProvider.php`, `Settings/SettingsCache.php`, `Delivery/{TagAwareCache,ResponseCacheService,ETagService,SurrogateKeyCollector}.php`, `Delivery/EdgeCache/*`, `Delivery/Listeners/DeliveryCacheInvalidator.php`, `Delivery/Controllers/DeliveryController.php`, `Frontend/Events/*`, `Frontend/CacheCollector.php`, `config/queue.php`, `config/cache.php`, `Config/defaults/magna.php`, each `*ServiceProvider` that registers `Schedule`.

## 1. Queues

### 1.1 How the queue is configured and run

- `PerformanceSettings` (admin Settings → Performance, DB-backed): `cache_driver` (`'file'|'database'|'redis'`, default `database`), `queue_connection` (`'sync'|'database'|'redis'`, default `database`), `redis_host`, `redis_port`, `redis_password` (secret), `redis_database`, `octane_server`.
- `PerformanceServiceProvider::boot()` overlays them on every request/console run: `cache.default`, `queue.default`, `octane.server` (+ `database.redis.default.*` when either driver is redis). It is skipped under unit tests and before install/before the `settings` table exists. So the `.env` `CACHE_STORE` / `QUEUE_CONNECTION` are only the pre-install fallback; the saved setting wins afterwards.
- `config/queue.php`: default connection from `QUEUE_CONNECTION` (fallback `database`); `database` and `redis` connections use queue name `default` and `retry_after` 90 (env-overridable); failed jobs go to the `database-uuids` driver (`failed_jobs` table).
- **No core job sets `onQueue()` or `onConnection()`**: all run on the `default` queue of the default connection. Only Message Lite lets the operator pick a queue (`message-lite.push.queue`, `message-lite.email.queue`, both `null` by default).
- **Core registers its own drain.** `MagnaServiceProvider::boot()` adds, unless `queue.default === 'sync'`:

```php
$schedule->command('queue:work', ['--stop-when-empty', '--max-time=55', '--tries=3'])
    ->everyMinute()->withoutOverlapping()->evenInMaintenanceMode()->runInBackground();
```

  So on shared hosting the same cron that drives the scheduler also drains the queue once a minute. Consequences: (a) with only `schedule:run` in cron, jobs wait up to ~1 minute; (b) jobs run with the worker default `--timeout` unless the job class sets `$timeout`; (c) with a supervised `queue:work` daemon the cron ticks find nothing and cost nothing; (d) with `sync` nothing is ever queued.
- Production recommendation: a supervised `php artisan queue:work` (systemd/Supervisor) in addition to cron; call `php artisan queue:restart` after deploys (core's updater/`PluginCacheInvalidator::afterFilesChanged()` already requests it).
- With the `database` connection, System Info shows the pending backlog count and age of the oldest job (`SystemHealthCollector::queuePendingCount()` / `queueOldestPendingMinutes()`), `null` for other drivers.
- Notifications that must not depend on a worker are sent with `Notifications\DeferredNotifier` (runs `Notification::sendNow` at app termination) and bell notifications with `Admin\Notifications\NotificationRecipients::notifyDashboard()` (`notifyNow`). Filament's `sendToDatabase()` is itself `ShouldQueue` — do not use it where no worker may exist.

### 1.2 Queued classes (inventory, generated)

| Class | Kind | Queue | Tries | Timeout | Origin |
|---|---|---|---|---|---|
| `Magna\Backup\Jobs\RestoreBackupJob` | job | default |  | 1800 | core |
| `Magna\Backup\Jobs\RunBackupJob` | job | default |  | 1800 | core |
| `Magna\Delivery\EdgeCache\Jobs\PurgeEdgeCacheJob` | job | default | 3 |  | core |
| `Magna\Marketplace\InstallPluginJob` | job | default |  | 900 | core |
| `Magna\Media\Jobs\ProcessMediaConversionJob` | job | default |  |  | core |
| `Magna\Updater\CoreUpdateJob` | job | default |  | 1800 | core |
| `Magna\Updater\FinalizeCoreUpdateJob` | job | default | 5 | 900 | core |
| `Magna\Webhooks\Jobs\DispatchWebhookJob` | job | default | 6 |  | core |
| `Magna\Defence\Jobs\RunBaselineJob` | job | default |  | 600 | plugin:defence |
| `Magna\Defence\Jobs\RunIntegrityScanJob` | job | default |  | 600 | plugin:defence |
| `Magna\Defence\Notifications\{AttackDetected,CveAlert,IntegrityAlert,NewSignIn,SecurityDigest}Notification` | notification | default |  |  | plugin:defence |
| `Magna\MessageLite\Jobs\SendMessagePush` | job | default (or configured) |  |  | plugin:message-lite |
| `Magna\MessageLite\Jobs\SendOfflineEmail` | job | default (or configured) |  |  | plugin:message-lite |
| `Magna\Seo\Jobs\FlushIndexNowQueueJob` | job | default | 2 |  | plugin:seo |
| `Magna\Seo\Jobs\RunSiteScanJob` | job | default | 1 | 900 | plugin:seo |

### 1.3 What dispatches each, and failure behaviour

| Job | Dispatched by | Failure / retry behaviour |
|---|---|---|
| `DispatchWebhookJob` | `WebhookDispatcher::fire()`, webhook retry endpoint, Blog's own dispatcher | `tries = 6`, `backoff()` `[60,120,240,480,960]`; `failed()` sets delivery `dead`. See events-and-hooks.md §4.5 |
| `PurgeEdgeCacheJob` | `EdgeCacheDispatcher::dispatch(list<string> $keys)` (non-empty only) | `tries = 3`, `backoff = 10` s; driver exceptions (`RuntimeException` on non-2xx) trigger retry; after 3 failures it lands in `failed_jobs` |
| `RunBackupJob` | `magna:backup:run` command (scheduled/`TYPE_SCHEDULED`) and the Backup settings page (`TYPE_MANUAL`) | Takes cache lock `magna.backup.run.lock` (1800 s); if held, the run is *rejected*, not retried; a failure records the run as failed, notifies bell + optional emails |
| `RestoreBackupJob` | Backup resource / Backup settings page ("Import") | Puts site into maintenance mode; after the database restore starts a failure **leaves maintenance mode on**; before that it reopens |
| `InstallPluginJob` | `Marketplace\PluginInstallStarter` (install and update; `$update` flag) | If another install is running it `release(10)`s itself; `failed()` clears progress, sets `InstallState::Failed`, bell notification |
| `ProcessMediaConversionJob` | `MediaIngestor` (on ingest, one per preset), `magna:media:reconvert` | No `failed()`; silently returns if media/preset/file is missing (file missing is logged as a warning) |
| `CoreUpdateJob` | `Updater\CoreUpdateStarter` | Runs the updater; on switch dispatches `FinalizeCoreUpdateJob` with 5 s delay |
| `FinalizeCoreUpdateJob` | `CoreUpdateJob` | `tries = 5`; releases itself if the worker still holds old-release classes (needs a fresh worker). A scheduled `magna:core:resume` is the fallback carrier |
| `RunBaselineJob`, `RunIntegrityScanJob` | Defence dashboard page actions | No retry config; timeout 600 |
| `RunSiteScanJob` | SEO `seo:scan` command, SEO dashboard, and the scheduler entry (`seo.scan.schedule`) | `tries = 1`, timeout 900 |
| `FlushIndexNowQueueJob` | SEO `PingIndexNow` listener, delayed by a configured number of seconds | `tries = 2` |
| `SendMessagePush`, `SendOfflineEmail` | Message Lite `QueueMessageDeliveries` listener on `MessageCreated` | Plugin-defined |

Rules for your own jobs: set `$timeout` explicitly for anything over 60 s; keep properties unserialisable-safe (a queued job outlives the release that queued it — give new properties declared defaults, as `InstallPluginJob::$update` does); do not require a worker for anything a user waits on unless you also tell them.

## 2. Scheduler

The host must run `php artisan schedule:run` **every minute** (`* * * * * cd /path && php artisan schedule:run >> /dev/null 2>&1`). Every row below, the queue drain in §1.1 and `magna:webhooks:prune-deliveries` depend on it. Registration is by each ServiceProvider/plugin; times are server time.

### 2.1 Task table (inventory, generated)

| Cron | Command | No overlap |
|---|---|---|
| `* * * * *` | `magna:core:resume` | yes |
| `* * * * *` | `magna:backup:run` |  |
| `* * * * *` | `magna:publish:scheduled` | yes |
| `0 */12 * * *` | `magna:updater:check` | yes |
| `20 3 * * *` | `magna:licensing:verify` | yes |
| `0 0 * * *` | `magna:audit:prune` |  |
| `0 0 * * *` | `magna:backup:prune` |  |
| `0 0 * * *` | `magna:notifications:prune` |  |
| `0 0 * * *` | `magna:revisions:prune` |  |
| `0 0 * * *` | `magna:webhooks:prune-deliveries` |  |
| `0 0 * * 0` | `magna:privacy:purge-exports` |  |
| `* * * * *` | `blog:publish-scheduled` (plugin: blog) | yes |
| `*/5 * * * *` | `blog:flush-views` (plugin: blog) | yes |
| `0 * * * *` | `magna:pages:cache-prune` (plugin: pages) |  |
| `0 3 * * 0` | `seo:scan` (plugin: seo) | yes |
| `0 3 * * *` | `magna:defence:scan` (plugin: defence) |  |
| `0 4 * * 1` | `magna:defence:cve-scan` (plugin: defence) |  |
| `0 5 * * *` | `magna:defence:reputation-refresh` (plugin: defence) |  |
| `0 6 * * *` | `magna:defence:audit-snapshot` (plugin: defence) |  |
| `30 6 * * *` | `magna:defence:hub-report` (plugin: defence) |  |
| `0 7 * * *` | `magna:defence:digest` (plugin: defence) |  |
| `30 2 * * *` | `magna:defence:purge-events` (plugin: defence) |  |
| `0 * * * *` | `magna:defence:baseline-scan` (plugin: defence) |  |

(Plus `queue:work --stop-when-empty --max-time=55 --tries=3`, every minute, `withoutOverlapping`, `evenInMaintenanceMode`, `runInBackground`, only when `queue.default !== 'sync'`.)

### 2.2 Purpose and conditions

| Command | Purpose / condition |
|---|---|
| `magna:core:resume` | Finishes a switched core update; the entry is gated by `->when(UpdateJournal::latestPending(...) !== null)`, so it is a no-op normally; `evenInMaintenanceMode()` |
| `magna:backup:run` | Registered every minute but gated by `BackupSchedule::isDueNow()` (Backup settings: `enabled`, `frequency`, or `custom_cron`); dispatches `RunBackupJob` (`TYPE_SCHEDULED`) |
| `magna:publish:scheduled` | Publishes/unpublishes entries whose scheduled time is due; fires `EntryPublished`/`EntryUnpublished` (so webhooks, cache invalidation) |
| `magna:updater:check`, `magna:licensing:verify` | Outbound checks against the update/licensing services; offset to avoid simultaneous calls |
| `magna:audit:prune`, `backup:prune`, `notifications:prune`, `revisions:prune`, `webhooks:prune-deliveries`, `privacy:purge-exports` | Retention pruning of audit log, backups, notifications, revisions, webhook deliveries (`--days=90`), and privacy export files |
| Plugin rows | Registered by the plugin's own entry class, so they exist only while the plugin is enabled and booted. SEO's `seo:scan` is registered only if config `seo.scan.schedule` holds a non-empty cron expression, as a queued `RunSiteScanJob` named `seo:scan` |

All DB-touching tasks need an installed, migrated site. The schedule is reached via `callAfterResolving(Schedule::class, …)`; before the app is installed these commands are simply not exercised.

### 2.3 How a plugin registers a schedule

Core pattern (used by every core provider):

```php
use Illuminate\Console\Scheduling\Schedule;

$this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
    $schedule->command('acme:sync')->hourly()->withoutOverlapping();
});
```

A plugin entry class extends `Magna\Plugins\Plugin` (not a ServiceProvider), and the first-party plugins use these patterns instead of `callAfterResolving`:

```php
// Defence / Pages: handle both orders (Schedule may already be resolved)
$register = static function (Schedule $s): void { $s->command('acme:sync')->hourly(); };
$this->app->afterResolving(Schedule::class, static fn (Schedule $s) => $register($s));
if ($this->app->resolved(Schedule::class)) { $register($this->app->make(Schedule::class)); }

// Blog / SEO: after boot
$this->app->booted(function (): void {
    $this->app->make(Schedule::class)->command('acme:sync')->everyMinute()->withoutOverlapping();
});
```

Rules: use `withoutOverlapping()` for anything that mutates state or may exceed its interval; make the command a real Artisan command registered through `RegistersCommands`; prefer scheduling a queued job (`Schedule::job(new X)`) for long work so the scheduler tick returns immediately.

## 3. Caching

### 3.1 Layers at a glance

| Layer | Class | Key/tag format | TTL | Invalidated by |
|---|---|---|---|---|
| Delivery response body | `Delivery\ResponseCacheService` | key `magna.delivery.body.<sha256(path?sortedQuery|scope)>`; tags `magna.delivery`, `magna.delivery.type.<handle>` | body 300 s; stale-grace copy `<key>:grace` 600 s (untagged); rebuild lock `<key>:lock` 10 s | `DeliveryCacheInvalidator` |
| Delivery ETag | `Delivery\ETagService` | key `magna.delivery.etag.<sha256(...)>`; same tags | 3600 s | `DeliveryCacheInvalidator` |
| Tag emulation | `Delivery\TagAwareCache` | taggable store → `Cache::tags()`; else physical key `<key>:g<sha1(tag@generation|…)>` with generation counters at `magna.delivery.taggen.<sha1(tag)>` | n/a (orphans expire by TTL) | `flushTag()` bumps the generation |
| Edge/CDN | `Delivery\EdgeCache\*` + response headers | surrogate keys `type:<handle>`, `entry:<id>`, `media:<id>`, `locale:<locale>` | `s-maxage=60` | `PurgeEdgeCacheJob` |
| Settings snapshot | `Settings\SettingsCache` | `magna-settings:<group>` | 60 min safety net | every settings writer (`SettingsRepository`, `PluginSettingsPurger`) |
| Public page cache | Pages plugin (not core) | tags from `CacheCollector` / `PublicContentChanged` | plugin-defined | `PublicContentChanged`, `EntryUpdated|Published|Unpublished|Deleted`, `SettingsSaved` |

### 3.2 TagAwareCache

`final class TagAwareCache`: `get(string $key, array $tags): ?string` (null on miss or non-string), `put(string $key, string $value, int $ttl, array $tags): void`, `flushTag(string $tag): void`. Picks the strategy once by `Cache::getStore() instanceof TaggableStore`. Default Magna store is `database` (not taggable), hence the generation-counter emulation; it works on any store. Values are strings only.

### 3.3 ResponseCacheService / ETagService

- Cache key = hash of request path + `ksort`ed query + `ETagService::scopeSignature($request)`; the scope is `anonymous` for no token, else `sha256` of the token's sorted abilities. Never build a delivery cache key that omits the caller's scope.
- Read path in `DeliveryController::rebuildWithStampedeProtection`: cached body → serve (`X-Cache: HIT`); else `tryLock()`; a loser serves the grace copy if present; the winner rebuilds, `put()`s, releases the lock on every exit path.
- A conditional request is answered `304` with `ETag` when `If-None-Match` equals the stored ETag for the key. ETag is `"` + `sha256(json)` + `"`.
- Invalidation is **type-level only**: `invalidateType($handle)` flushes tag `magna.delivery.type.<handle>`; `invalidateAll()` / `invalidateAllMedia()` flush `magna.delivery`.

### 3.4 DeliveryCacheInvalidator

Registered in `DeliveryServiceProvider::boot()` with `Event::listen` for `EntryPublished`, `EntryUpdated`, `EntryDeleted`, `EntryUnpublished`, `MediaCreated`, `MediaDeleted`. Entry events: `etag->invalidateType`, `responseCache->invalidateType`, `edgeCache->dispatch(['type:<handle>'])`. Media events: invalidate the global tag in both caches and `edgeCache->dispatch(['media:<id>'])`. It does **not** purge `entry:<id>` surrogate keys or react to `SettingsSaved`/schema changes.

### 3.5 Response headers (Delivery API)

From `DeliveryController::deliveryResponse()` on every 200:

| Header | Value |
|---|---|
| `Content-Type` | `application/json` |
| `ETag` | quoted sha256 of the body |
| `Cache-Control` | `public, s-maxage=60, stale-while-revalidate=300` |
| `Surrogate-Key` | space-separated surrogate keys (`SurrogateKeyCollector::headerValue()`), e.g. `type:article entry:01J… media:01J… locale:fr` |
| `X-Cache` | `HIT` or `MISS` (application body cache, not the CDN) |

There is no `Cache-Tag` header. Cloudflare's tag purge needs the CDN configured to read `Surrogate-Key` as its cache-tag header. Note that on an application cache `HIT` the collector only holds the keys known before the build (the `type:` key), so `entry:`/`media:` keys appear only on `MISS` responses; do not depend on them for purging. `SurrogateKeyCollector::cacheTagKeys()` maps keys to internal tags (`type:article` → `magna.delivery.type.article`, always plus `magna.delivery`).

### 3.6 EdgeCache (CDN purge)

- Contract: `Magna\Delivery\EdgeCache\Contracts\PurgesEdgeCache::purge(array $keys): void` (`list<string>` of surrogate keys; throw to trigger a job retry).
- Dispatcher: `EdgeCacheDispatcher::dispatch(array $keys)` queues `PurgeEdgeCacheJob` (3 tries, 10 s backoff); empty arrays are ignored.
- Driver is selected in `DeliveryServiceProvider` by `config('magna.edge_cache.driver')`; unknown or `null` → `NullEdgeCacheDriver` (no-op, default).

| Driver value | Class | Config keys | Behaviour |
|---|---|---|---|
| `null` (default) | `NullEdgeCacheDriver` | — | no-op |
| `cloudflare` | `CloudflareEdgeCacheDriver` | `magna.edge_cache.cloudflare.zone_id`, `.api_token` (env `CLOUDFLARE_ZONE_ID`, `CLOUDFLARE_API_TOKEN`; token needs Cache Purge on the zone) | `POST https://api.cloudflare.com/client/v4/zones/{zone}/purge_cache` with `{"tags":[…]}`, batches of 30; silently returns if zone or token empty |
| `fastly` | `FastlyEdgeCacheDriver` | `magna.edge_cache.fastly.service_id`, `.api_token` (env `FASTLY_SERVICE_ID`, `FASTLY_API_TOKEN`) | `POST https://api.fastly.com/service/{id}/purge` with `Fastly-Key` and `Surrogate-Key: k1 k2 …`, batches of 100; silently returns if unset |
| `varnish` | `VarnishEdgeCacheDriver` | `magna.edge_cache.varnish.host`, `.secret` (env `VARNISH_HOST`, `VARNISH_SECRET`) | one `BAN {host}/` request per key with header `X-Surrogate-Key: <key>` (+ `X-Varnish-Secret` when set); your VCL must implement the ban and ACL |

Env var names above are the documented config sources (`MAGNA_EDGE_CACHE_DRIVER` selects the driver). To add a driver: implement `PurgesEdgeCache`, and extend the `match` in `DeliveryServiceProvider`'s binding (core change; there is no plugin registration seam in 1.7 — not verified beyond that file). A plugin that changes content shown by the Delivery API should fire a normal `Entry*` event path rather than calling the dispatcher directly; if it must, call `app(EdgeCacheDispatcher::class)->dispatch(['type:<handle>'])` and also flush the delivery tags through `ResponseCacheService`/`ETagService`.

Magna exposes **no HTTP endpoint to purge or flush caches**; purge happens only from listeners/jobs and admin maintenance actions. Edge purge credentials live only in config/env.

### 3.7 SettingsCache

`SettingsCache::remember(string $group, Closure $fetch): array`, `forget(string $group): void`. Uses the store named by `config('magna.settings.cache_store')` (env `MAGNA_SETTINGS_CACHE_STORE`), falling back to the default store if the name is unknown, so changing the cache driver does not strand the snapshot. Never read `cache.default` for settings; never write settings around `SettingsRepository` (it busts the key and fires `SettingsSaved`).

### 3.8 PublicContentChanged / PublicUrlsMoved — how plugins emit them

For public (non-API) pages cached by whichever plugin owns the page cache (Pages):

```php
use Magna\Frontend\Events\PublicContentChanged;
use Magna\Frontend\Events\PublicUrlsMoved;
use Magna\Frontend\UrlMove;

PublicContentChanged::dispatch(['acme:widget:42', 'acme:widgets'], 'acme/widgets'); // purge by tag
PublicContentChanged::all('acme/widgets');                                          // flush everything (returns the event; dispatch it)
PublicUrlsMoved::dispatch([new UrlMove('/old-slug', '/new-slug', 301)], 'acme/widgets');
```

(`::all()` and `::tagged()` only construct; wrap with `event()` / `->dispatch` as needed — Blog does `$events->dispatch(PublicContentChanged::tagged([...], $source))`.)

Tag convention: the owning plugin tags a response via `Frontend\CacheCollector::tag(string ...$tags)` while rendering (Blog uses `blog:posts` and `blog:post:<id>`; Pages uses `page:<key>`); choose `<vendor-or-plugin>:<thing>[:<id>]`. The collector also has `expireAt(?DateTimeInterface)` (earliest wins) and `veto(string $reason)` (response must not be cached). Core itself dispatches `PublicContentChanged::all()` after theme/plugin files are installed/updated/switched (`RenderedOutputRefresher`).

### 3.9 Config keys that matter

- `magna.edge_cache.driver`, `magna.edge_cache.cloudflare.{zone_id,api_token}`, `magna.edge_cache.fastly.{service_id,api_token}`, `magna.edge_cache.varnish.{host,secret}` (secrets: never commit values).
- `magna.settings.cache_store`.
- `magna.render_budget.{max_resolvers,max_milliseconds,slow_milliseconds}` (public render budget, not a cache TTL).
- `config/cache.php`: `default` (overridden at runtime by `PerformanceSettings::cache_driver`), `prefix`, store definitions (`array`, `database`, `file`, `redis`, …). `config/queue.php`: `default`, `connections.database|redis.retry_after`, `failed.driver`.
- Cache TTL constants are code constants (body 300, grace 600, lock 10, ETag 3600), not config.

## Rules for agents

- Assume the host runs `schedule:run` every minute; never write a feature that needs a daemon queue worker without documenting the cron-drain fallback and testing under `sync`.
- Set `$timeout`, `$tries`/`backoff()` and a `failed()` hook explicitly on every plugin job; make jobs idempotent; keep new job properties default-initialised.
- Do not set a custom queue/connection unless you document how to run a worker for it; core jobs all use `default`.
- Register plugin schedule entries only from the plugin's boot path (not at file scope), with `withoutOverlapping()` for mutating tasks; remember they exist only while the plugin is enabled.
- Use `TagAwareCache` (not `Cache::tags()` directly) for anything that must work on the default `database` store.
- Never include the caller's scope out of a delivery cache key; never cache authenticated or visitor-specific responses at a shared layer (use `CacheCollector::veto()` for public pages).
- Invalidate by firing the content events (`Entry*`, `Media*`, `PublicContentChanged`), not by clearing caches manually; never call `Cache::flush()` / `cache:clear` from plugin code.
- Never add an HTTP route that purges or flushes caches without authentication and a permission check; Magna exposes none.
- Edge-cache credentials belong in env/config only; never log them or place them in docs, fixtures or settings screens that are readable by non-admins.
- Read settings only through the typed settings classes so `SettingsCache` and `SettingsSaved` stay correct.
