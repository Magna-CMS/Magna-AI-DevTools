# Content Model and Delivery

> Verified against Magna core 1.7.6 and Plugin SDK 1.9.0 (2026-12-26).
> Source of truth: `src/Magna/Content/`, `src/Magna/Delivery/`, `src/Magna/Frontend/`, `src/Magna/Config/`, plus the SDK contracts in `vendor/magna-cms/plugin-sdk/src/Contracts/`.

Magna stores every content type in its own table (`magna_entries_{handle}`), described by a JSON schema. Writes go through `EntryManager`; reads go through the `Entry::type()` gateway (internal) or the Delivery API (external). Where docs and source disagree, source wins; known disagreements are flagged "Gotcha".

## 1. Content-type schemas

### Where they live

| Source | Location | Loaded by |
|---|---|---|
| Core/site schemas | `schemas/*.json` in the app root | `ContentServiceProvider::boot()` -> `SchemaRegistry::loadFromDirectory()` |
| Plugin schemas | `schemas/*.json` inside the plugin directory | `PluginContractWirer` (on plugin boot) -> `loadFromDirectory()`; tables created by `PluginContentTypeSyncer::syncSchemas()` on enable |
| Admin-built types | `content_types` table (`ContentTypeRecord`, `is_database_defined = true`) | `SchemaRegistry::loadFromDatabase()` (rows cached under `SchemaRegistry::CONTENT_TYPES_CACHE_KEY`, flushed on every `ContentTypeRecord` save/delete) |

One file = one content type. `handle` must be globally unique. The registry is `Magna\Content\SchemaRegistry` (singleton): `get(string): ?ContentType`, `has()`, `all()`, `register(ContentType)`, `forget(string)`, `onTypeRegistered(callable)`, `refreshDatabaseTypes()` (Octane re-sync).

Registering a type automatically registers five permissions: `content.{handle}.view|create|update|publish|delete`.

### Schema shape

```json
{
    "handle": "article",
    "displayName": "Article",
    "localizable": true,
    "draftable": true,
    "hierarchical": false,
    "publiclyRenderable": false,
    "fields": [
        { "handle": "title", "type": "text", "required": true },
        { "handle": "slug",  "type": "slug", "from": "title" },
        { "handle": "body",  "type": "richtext" },
        { "handle": "cover", "type": "media" },
        { "handle": "category", "type": "select", "options": ["news", "guide"] },
        { "handle": "internal_notes", "type": "textarea", "encrypted": true },
        { "handle": "region_code", "type": "text", "localizable": false },
        { "handle": "related", "type": "relation" }
    ]
}
```

Parsed by `ContentType::fromArray()` / `Field::fromArray()` (`src/Magna/Content/ContentType.php`, `Field.php`).

Type-level keys:

- `handle` (required): `^[a-z][a-z0-9_]*$`.
- `displayName` (required, non-empty).
- `localizable` (default `false`): rows carry a `locale`.
- `draftable` (default **`true`** when the key is absent): a draftable type creates entries as `draft`; a non-draftable type creates them `published` immediately.
- `hierarchical` (default `false`): adds `parent_id`, `position`, `path` columns; `path` = joined ancestor slugs and drives nested URL resolution.
- `publiclyRenderable` (default `false`): opt-in for mounting entries on the public site. Nothing renders publicly by accident.

Field-level keys: `handle` (`^[a-z][a-z0-9_]*$`, max 63 chars), `type` (required), `required`, `encrypted`, `localizable` (default `true`; `false` = value syncs across all locale rows), `publicOnFrontend` (default `false`; never true for encrypted fields), plus type options. All keys other than `handle`/`type`/`required` are passed to the field type as options and kept verbatim in `Field::$rawData` for round-trip.

Reserved field handles (throws `SchemaException`): `id status locale translation_group published_at unpublish_at author_id draft_of created_at updated_at parent_id position path`.

### Field types

Registered in `ContentServiceProvider::register()` through `FieldTypeRegistry::register(string $name, string $class)`:

| type | column | cast | options read in source |
|---|---|---|---|
| `text` | string | - | validation `string, max:255` |
| `textarea`, `richtext`, `markdown` | text/json per class | richtext is JSON (`array`) | - |
| `number` | int or float | `integer`/`float` | `integer`, `min`, `max` |
| `boolean`, `date`, `datetime` | native | - | - |
| `select` | string, or JSON if multiple | `array` when multiple | `options`, `multiple` |
| `media` | char(26) media id, or JSON list | `array` when multiple | `multiple` |
| `relation` | **no column** (pivot `magna_relations`) | - | validated as `array` |
| `blocks` | jsonb | `array` | validated by `ValidBlockDocument`; richtext bodies sanitized in `prepareForStorage()` |
| `json` | jsonb | `array` | - |
| `slug` | string nullable | - | `from` (source field handle; see auto-slug) |
| `email`, `url`, `color` | string | - | - |

The abstract class is `Magna\Content\FieldTypes\FieldType` with abstract `typeName()`, `isJsonColumn()`, `isRelationOnly()`, `addColumn(Blueprint, string)`, `validationRules()`, `cast()`; overridable `prepareForStorage(mixed): mixed` (runs on every `EntryManager` write) and `toFilamentComponent(Field)`. Unknown type names throw `SchemaException("Unknown field type: ...")`. Check the actual class under `src/Magna/Content/FieldTypes/` for exact validation rules before relying on one.

Gotcha: `ContentType::columnFields()` excludes relation-only fields. Relations are not on the entry row; use the `magna_relations` pivot (`from_type, from_id, to_type, to_id, field, sort`).

### Table layout

`TableGenerator::createTable()` (`src/Magna/Content/TableGenerator.php`) creates: ULID `id` (26 chars, lowercase), `status` (indexed, default `draft`), `locale` (indexed, default `''`), `translation_group` (composite index with `locale`), `published_at`, `unpublish_at`, `author_id`, `draft_of` (indexed), timestamps (`updated_at` indexed), then one column per field. Hierarchical types add `parent_id`, `position`, `path` with a `(path, locale)` index; on MySQL-family servers this is a 180-char prefix index (`TableGenerator::MYSQL_PATH_INDEX_PREFIX`) to stay under InnoDB key limits. On Postgres, a GIN index is added on every JSON column.

### Schema commands

All registered in `ContentServiceProvider`; console only.

| Command | Does |
|---|---|
| `php artisan magna:type:make {handle} [--displayName=] [--localizable] [--draftable]` | Writes `schemas/{handle}.json` with a single required `title` text field. Refuses to overwrite. Note: the scaffold writes `draftable` explicitly, so omitting the flag produces `"draftable": false`. |
| `php artisan magna:schema:diff` | Compares all registered types to the live DB; prints each change as `[create_table|add_column|remove_column|change_column]` flagged destructive or not. Read-only. |
| `php artisan magna:schema:sync [--allow-destructive]` | Applies the diff (`SchemaSyncer::syncAll`). Destructive = remove column, or field type class / JSON-ness change (applied as drop + re-add; data lost). Without the flag it throws `DestructiveChangeException` before any DDL. Also backfills hierarchy columns and upserts a `content_types` row (`is_database_defined = false`) for every registered type. |
| `php artisan magna:schema:export [--dir=] [--force]` | Writes admin-built (database-defined) types out to `schemas/{handle}.json` for the dev DB -> commit -> prod `schema:sync` round trip. Prompts before overwriting unless `--force`. |
| `php artisan magna:schema:encrypt --type= --field= [--chunk=200]` | After setting `"encrypted": true` on a field that already holds plaintext, encrypts existing values in chunked transactions. Skips values that are already valid ciphertext. Errors if the field is not marked encrypted. |
| `php artisan magna:content:add-indexes` | Backfills the status/locale/published_at/unpublish_at/updated_at indexes on tables created before they existed. Idempotent. |
| `php artisan magna:content:add-translation-groups` | Adds and backfills `translation_group` on old tables. |

MySQL caveat (documented in `SchemaSyncer`): DDL auto-commits, so a failure mid-batch can leave drift. Re-run `magna:schema:diff` after any failed sync. SQLite runs without a wrapping transaction.

Schema-diff rule of thumb: adding a field is safe; renaming a field is remove + add (destructive); changing a field's type is destructive.

## 2. The Entry API

### Reading: `Entry::type()`

`Magna\Content\Entry` (`src/Magna/Content/Entry.php`) is a dynamic Eloquent model (`final`, `HasUlids`, `$guarded = []`).

```php
public static function type(string $handle): Builder;                         // Eloquent Builder<Entry>
public static function makeInstance(string $handle, SchemaRegistry $registry): static;
public function getHandle(): ?string;
public function isPublished(): bool;
public function isDraft(): bool;   // true for Draft AND Scheduled
```

```php
use Magna\Content\Entry;
use Magna\Content\EntryStatus;

$posts = Entry::type('article')
    ->where('status', EntryStatus::Published->value)
    ->where('locale', 'en')
    ->orderByDesc('published_at')
    ->limit(10)
    ->get();                     // Collection<Entry>; each knows its table and casts
```

Returned models have schema-derived casts (`array` for JSON fields, `encrypted` for encrypted fields, `status` -> `EntryStatus`, `published_at`/`unpublish_at` -> datetime). Unknown handle throws `SchemaException("Unknown content type: ...")`.

`EntryStatus` cases: `Draft`, `Scheduled`, `Published`, `Archived` (values lowercase strings).

Gotcha: `Entry::type('x')->create([...])` / `->save()` bypass validation, auto-slug, revisions, hierarchy maintenance, translation groups and events. Use it for reads; write through `EntryManager`.

Gotcha: `Entry::type()` resolves the registry via `app()`. That is the one sanctioned static gateway; inside your own classes constructor-inject `SchemaRegistry` and call `Entry::makeInstance($handle, $registry)->newQuery()` if you want to avoid it.

### Writing: `EntryManager`

`Magna\Content\EntryManager` (`src/Magna/Content/EntryManager.php`, container singleton; inject it). Public methods:

```php
create(string $typeHandle, array $data, ?string $authorId = null): Entry
update(Entry $entry, array $data, ?string $actorId = null): Entry          // partial update
publish(Entry $entry, ?Carbon $at = null, ?string $actorId = null): Entry
unpublish(Entry $entry, ?string $actorId = null): Entry                    // sets status Archived
delete(Entry $entry, ?string $actorId = null): void
createDraftOf(Entry $published): Entry
restore(string $revisionId, ?string $actorId = null): Entry
createTranslation(Entry $source, string $targetLocale, ?string $actorId = null): Entry
scheduleUnpublish(Entry $entry, Carbon $at, ?string $actorId = null): Entry
```

`create`/`update` throw `Magna\Content\Exceptions\SchemaException` (unknown type) or `Illuminate\Validation\ValidationException`.

```php
public function __construct(private readonly EntryManager $entries) {}

$entry = $this->entries->create('article', ['title' => 'Hello', 'body' => '...'], $userId);
$this->entries->update($entry, ['title' => 'Hello again'], $userId);
$this->entries->publish($entry, actorId: $userId);
```

Behaviour worth knowing:

- Pipeline for `create`/`update`: strip encrypted-field placeholders -> auto-slug -> `SchemaValidator::validate()` (partial on update; `required` is enforced only on create) -> each field's `prepareForStorage()` -> hierarchy path -> save -> event.
- `create`: draftable type -> status `draft`; non-draftable -> status `published`, `published_at = now()`, and `EntryPublished` fires too. A new entry roots its own `translation_group` (group == id) when the column exists. `locale` comes from `$data['locale']`, validated against `LocalizationSettings::available_locales`; empty string = non-localized; a locale not enabled on the site throws `ValidationException`.
- `update`: if the entry is currently **published**, a revision of the pre-update state is recorded first. Revision insert + save + cross-locale sync run in one DB transaction. Non-localizable fields are synced to sibling locale rows.
- `publish($entry, $at)`: with a future `$at` the entry becomes `scheduled` with `published_at = $at` and **no event fires** until the scheduler publishes it. If `$entry->draft_of` is set, the draft's values replace the published original and the draft is deleted. Publishing an already-published entry records a `publish`-kind revision.
- `unpublish` does not delete; it archives and fires `EntryUnpublished`.
- `delete` fires `EntryDeleted` with a clone of the entry; hierarchical children are promoted.
- `createTranslation` requires `localizable: true` (else `SchemaException`), deep-copies column fields, status `draft`, shares the source's `translation_group` (adopting a legacy null-group source into a group rooted at its own id).
- `createDraftOf`: one pending draft per published entry is the caller's responsibility to enforce.

### Events

`Magna\Content\Events\{EntryCreated, EntryUpdated, EntryPublished, EntryUnpublished, EntryDeleted}`, each with `public readonly Entry $entry` and `public readonly ?string $actorId`. Fired via `event()`. Delivery cache invalidation, webhooks and audit hang off these; listen to them rather than wrapping `EntryManager`.

### Encrypted fields

`"encrypted": true` on a field:

- Entry model casts it with Laravel's `encrypted` cast (ciphertext in the DB column, plaintext on attribute access).
- **Delivery API omits it entirely** (`EntryTransformer`), and it is excluded from `?filter[...]` (`DeliveryQueryBuilder::validFilterColumns`).
- Management `EntryResource` (and audit snapshots) return `EncryptedFieldRedactor::PLACEHOLDER` (`'__MAGNA_ENCRYPTED__'`) for a set value. `EntryManager` strips that placeholder on write, so a client round-tripping a payload never overwrites the stored secret.
- Never put encrypted handles in search indexes or any serializer you write; loop `$type->encryptedFieldHandles()` and skip them.
- Existing plaintext must be converted with `magna:schema:encrypt`.

Gotcha: any serializer you write that loops `columnFields()` and calls `getAttribute()` emits plaintext for encrypted fields. Check `$field->encrypted`.

### Auto-slug

A `slug` field with `"from": "<field handle>"` is filled by `AutoSlugApplier` on create when empty, deduplicated by `SlugGenerator` (per parent for hierarchical types, per locale when given). An update that omits the slug keeps it; explicitly sending an empty slug regenerates. Slug validation: `^[a-z0-9]+(?:-[a-z0-9]+)*$`, max 255.

## 3. Revisions

Model `Magna\Content\Models\Revision` (table `magna_revisions`, ULID id, `payload` array cast). **Append-only**: `save()` on an existing row and `delete()` throw `LogicException`. Fields: `entry_type`, `entry_id`, `payload` (snapshot of every column field), `kind`, `label`, `schema_version`, `author_id`.

Kinds (constants on `Revision`): `KIND_SAVE` (`save`), `KIND_PUBLISH`, `KIND_RESTORE_POINT`, `KIND_AUTOSAVE`.

```php
Revision::historyFor(string $entryType, string $entryId, int $limit = 20): Collection  // newest first
```

Recording is `EntryRevisionRecorder::record(Entry $entry, string $typeHandle, ?string $actorId, string $kind = Revision::KIND_SAVE, ?string $label = null): void` (`src/Magna/Content/EntryRevisionRecorder.php`). `EntryManager` records on update-of-a-published-entry (`save`), re-publish (`publish`) and restore (`restore_point`, taken *before* applying the restore so it is reversible). `restore()` recomputes the hierarchy path and rolls the whole thing back on a path collision.

**Labeled revisions**: a revision with a non-null `label` is a user-named milestone and is exempt from pruning.

`php artisan magna:revisions:prune [--keep=N]`: keeps the newest N **unlabeled** revisions per entry (default: `ContentSettings::get()->revision_limit`, minimum 1), then sweeps revisions whose entry row no longer exists. Revisions of unregistered types (e.g. a disabled plugin) are left alone. Scheduled daily by `ContentServiceProvider`.

## 4. Scheduled publishing

`php artisan magna:publish:scheduled` (scheduled every minute, `withoutOverlapping`). For each registered type with a table: entries with `status = scheduled AND published_at <= now()` are passed to `EntryManager::publish()`; entries with `status = published AND unpublish_at <= now()` go to `unpublish()`. Both fire the normal events. To schedule: `publish($entry, Carbon::parse('+1 day'))` and `scheduleUnpublish($entry, $at)`. Requires the host's cron/`schedule:run`.

## 5. Translations and locales

- Localizable type: each locale is a separate **row** with a `locale` column; rows of one logical entry share `translation_group` (set at create / `createTranslation`).
- `localizable: false` on a *field* keeps that value in sync across locale rows (`EntryLocales::syncNonLocalizable`).
- Valid locales come from `LocalizationSettings::available_locales`; fallback from `LocalizationSettings::fallback_locale`; default from `GeneralSettings::default_locale`.
- Delivery resolves `?locale=` with the chain requested -> fallback -> default -> `''` (pre-locale content), first locale that has a matching row wins; the winning locale is added to the `Surrogate-Key` header.
- Public URL prefixes are owned by core: `Magna\Frontend\LocaleUrls` (`split(string $path)`, `effective(?string)`, `urlFor(string $locale, string $path)`, `fallback()`, `available()`). Fallback locale lives at bare paths; every other available locale under `/{locale}/...`. Use it for any URL or hreflang you emit.

## 6. Delivery API

Routes (`src/Magna/Delivery/routes/api.php`), prefix `/api/v1`, `api` middleware group:

| Method + path | Name | Auth |
|---|---|---|
| `GET /health` | `magna.delivery.health` | none |
| `GET /content/{type}` | `magna.delivery.list` | `magna.api:delivery` |
| `GET /content/{type}/{id}` | `magna.delivery.single` | `magna.api:delivery` |
| `POST /content/{type}/{id}/preview-token` | `magna.delivery.preview-token` | `magna.api:management` + `DenyManagementCrossOriginMiddleware` |
| `GET /openapi.json` | `magna.delivery.openapi` | `magna.api:management` + same |

### Auth

`MagnaApiMiddleware` (`src/Magna/Auth/Http/Middleware/MagnaApiMiddleware.php`): bearer token, or an `X-Magna-Key` + secret header pair (API-key flow, same scope rules). `magna.api:delivery` rejects **management-scope** tokens with 403; `magna.api:management` rejects delivery tokens. Gotcha: the comment in `routes/api.php` says "delivery or management tokens accepted" but the middleware code rejects management tokens on the delivery routes; code wins. Expired/missing token -> 401. Per-token rate limit: defaults `magna.token_rate_limit.delivery` = 1000/min, `.management` = 120/min (`src/Magna/Config/defaults/magna.php`); token expiry defaults 365 / 30 days.

Delivery is disabled with 503 `{"message":"The API is currently disabled."}` when `ApiSettings::get()->api_enabled` is false.

### List: `GET /content/{type}`

Query parameters (`ContentListController`, `DeliveryQueryBuilder`):

- `filter[field]=v` (equality) or `filter[field][op]=v` with ops `eq neq lt lte gt gte like in nin`. Allowed columns: `id status locale published_at author_id created_at updated_at` + the type's non-encrypted column fields. Anything else -> 400. `like` is a literal contains-match (`%`, `_`, `\` stripped; max 256 chars; string only).
- `sort=field` / `sort=-field`; default is `id` descending. Allowed: `id published_at created_at updated_at` + column fields; else 400 `Invalid sort column`.
- `per_page` (default `ApiSettings::default_per_page` = 25, clamped to 1..`max_per_page` = 100) and `cursor` (opaque; malformed -> 400). Pagination is cursor-based (`CursorPaginator`), not offset.
- `fields=a,b` selects column fields (base keys `id,type,status,locale,published_at,created_at,updated_at` always present).
- `with=relationField,...` loads relations (`RelationLoader`: one pivot query + one per target type); unknown/non-relation handle -> 400.
- `locale=` for localizable types (see section 5).
- `resolve=1` runs each `blocks` field through the block resolver so headless clients get `_resolved` data (`BlocksDocumentResolution`).

Only `status = published` entries are returned by the list endpoint.

Response:

```json
{
  "data": [ { "id": "01j...", "type": "article", "status": "published", "locale": "en",
              "published_at": "2026-01-01T00:00:00+00:00", "created_at": "...", "updated_at": "...",
              "title": "Hello", "cover": { "id": "...", "url": "...", "alt": null, "title": null,
                                           "width": 1200, "height": 630, "mime_type": "image/webp", "srcset": "..." } } ],
  "meta": { "next_cursor": "..." , "has_more": true, "per_page": 25 },
  "included": {}
}
```

Media fields are expanded to objects (batch-loaded, one query); a missing media id yields `null` (single) or is dropped (multiple). Relation fields appear only when requested via `with`, as `[{id, type, status}]`. `blocks` values have renderer-reserved `_`-prefixed keys stripped.

### Single: `GET /content/{type}/{id}`

`{id}` is a 26-char ULID **or** a slug (slug lookup only works when the type has a field named exactly `slug`). Returns `{"data": {...}}`. 404 `{"message":"Entry not found."}` when absent or not published.

Preview: `?preview=1&preview_token=...` also allows `draft` entries; the token is an HMAC (`PreviewTokenService`) scoped to one entry id + type, minted with `POST /content/{type}/{id}/preview-token` (body `ttl_seconds`, default 3600, capped at 604800; requires the `content.{type}.view` permission). Invalid/expired -> 403. Preview responses never touch the body cache.

### Errors

JSON `{"message": "..."}`: 400 bad filter/sort/cursor/relation, 401/403 auth, 404 unknown type (`Content type 'x' not found.`) or entry, 503 API disabled, 500 serialization failure. Controllers throw `HttpResponseException` for short-circuits rather than returning response unions.

### Caching

Three layers, all invalidated by entry events (`DeliveryCacheInvalidator`, wired in `DeliveryServiceProvider` to `EntryPublished/Updated/Deleted/Unpublished` and `MediaCreated/Deleted`):

1. **ETag / 304**: `ETagService`, key = path + sorted query + `scopeSignature()` (hash of the token's abilities, or `anonymous`). Send `If-None-Match`; match -> 304.
2. **Body cache**: `ResponseCacheService`, TTL 300 s plus a 600 s grace copy; stampede protection via a 10 s lock (the loser serves the stale grace copy). Tagged per type; a change to a type flushes that type's tag. Media changes flush everything.
3. **Edge/CDN**: response headers `Cache-Control: public, s-maxage=60, stale-while-revalidate=300`, `Surrogate-Key: type:article entry:<id> media:<id> locale:fr`, `X-Cache: HIT|MISS`. Purge jobs go through `EdgeCacheDispatcher` -> `PurgesEdgeCache` driver selected by `config('magna.edge_cache.driver')` (`null` default, `cloudflare`, `fastly`, `varnish`).

Gotcha: `?resolve=1` bodies include data from other entries but are tagged only with the requested type, so a change to a resolved entry appears after the body-cache TTL (<= 5 min), not instantly.

### `DecoratesDeliveryResponse`

SDK contract `Magna\Contracts\DecoratesDeliveryResponse` (`vendor/magna-cms/plugin-sdk/src/Contracts/DecoratesDeliveryResponse.php`):

```php
public function decorateDeliveryEntry(string $contentType, string $entryId, array &$payload): void;
```

Implemented by your plugin entry class. `PluginContractWirer` appends enabled implementers to the `magna.delivery_decorators` binding; `EntryTransformer::transformOne()` calls each one after building the payload, passing `$payload` by reference. It runs for **every** type on every list/single response (and is cached with the body), so filter on `$contentType` first and keep it cheap (no per-entry queries on list endpoints; batch/memoize).

```php
public function decorateDeliveryEntry(string $contentType, string $entryId, array &$payload): void
{
    if ($contentType !== 'article') {
        return;
    }
    $payload['seo'] = $this->seo->forEntry($entryId);
}
```

Gotcha: a decorator-added key changes the body, so invalidate on your own data's change by dispatching an entry event or flushing via `ResponseCacheService::invalidateType($handle)`.

## 7. Admin extension contracts

- `ExtendsEntryForm` (SDK): `entryFormExtensions(string $contentType): array<int, mixed>`. Core's admin `EntryResource` (`src/Magna/Admin/Resources/EntryResource.php`) appends each returned item **only if it is a Filament `Component`**; anything else is silently dropped. The wirer collects implementers into `magna.entry_form_plugins`. The method is called with the content type handle; return `[]` for types you do not extend.
- `ExtendsEntryTable` (SDK): `entryTableColumns(string $contentType): array`, `entryTableFilters(string $contentType): array`. **Unverified in core 1.7: no code under `src/` reads this contract**, so implementing it is currently inert (the SDK docblock says as much). Do not rely on it for behaviour yet.

Both contracts return plain arrays because Filament is not an SDK dependency.

## 8. Frontend rendering seams (`src/Magna/Frontend/`)

Core does not render entries to HTML itself; the Pages plugin (first-party) owns routing and layout, and block rendering lives in `src/Magna/Blocks/`. Core's `Frontend` namespace provides the shared seams (`FrontendServiceProvider`):

- `RenderContext` (scoped binding): `locale()`, `isFallbackLocale()`, `path()`, `page()`, `paginate(int $total, int $perPage): Pagination`, `paginated()`, `outOfRange()`. Pages are capped at `RenderContext::MAX_PAGE`.
- `Pagination`: page 1 is always the bare path; others `?page=N`.
- `CacheCollector` (scoped binding): during render call `tag(string ...$tags)`, `expireAt(?DateTimeInterface)`, `veto(string $reason)`. The page cache reads these when storing the response; a visitor-specific block must `veto()`.
- `FrontendPage` / `FrontendPageRegistry` / `FrontendPageDataProvider` / `FrontendPageResult`: how a plugin contributes a public page via the SDK contract `ProvidesFrontendPages::frontendPages(): list<FrontendPage>`. `FrontendPage` constructor: `path`, `name` (`vendor.name`), `title`, `view`, `menuVisible = true`, `mode = 'content'|'app'`, `requiresAuth = false`, `permission = null`, `controller = null` (a `FrontendPageDataProvider` class for `{param}` paths). Exact paths win over parameterized ones; a `{name}` segment captures exactly one non-empty segment. A provider's `resolve(array $params): ?FrontendPageResult` returns `null` for "nothing here" (falls through to redirects/404). `FrontendPageResult` is uncached unless it sets `cacheable: true`, with `cacheTags`, `expiresAt`, `localeAlternates`, `title`, `metaDescription`.
- Events: `PublicContentChanged` (`::tagged(array $tags, string $source = '')`, `::all()`) tells whichever plugin caches public pages to purge; `PublicUrlsMoved(list<UrlMove>)` with `UrlMove(string $from, string $to, int $status = 301)` (allowed 301/302/307/308) tells the redirect owner to add redirects. Dispatch these when your plugin changes public content or moves a URL; neither side needs to know the other.
- `RenderedOutputRefresher::filesReplaced(string $directory, string $source)` is called after theme/plugin file installs to restamp Blade views and fire `PublicContentChanged::all()`.
- Per-field public exposure: `Field::publicOnFrontend()`; per-type: `ContentType::$publiclyRenderable`. Both default to off.

## 9. Config (`src/Magna/Config/defaults/`)

`magna.php` and `trustedproxy.php` are core's default config. `ConfigDefaults` (`src/Magna/Support/ConfigDefaults.php`) backfills them into the site's `config/magna.php` **without overriding keys the site defines**, even with a warm config cache. Rules:

- A new config key your change introduces must go in `src/Magna/Config/defaults/magna.php`, not only `config/magna.php`, or updated sites will read `null`.
- A key the site file defines is the site's; a safe-by-default flip needs a new key name, not a new default.
- Keys relevant here: `magna.edge_cache.*`, `magna.token_expiry.*`, `magna.token_rate_limit.*`, `magna.render_budget.{max_resolvers,max_milliseconds,slow_milliseconds}`, `magna.settings.cache_store`, `magna.plugins.dev_path`.
- Runtime-editable values (API enabled, per-page, locales, revision limit) are typed Settings classes in `src/Magna/Settings/` (`ApiSettings`, `LocalizationSettings`, `GeneralSettings`, `ContentSettings`), not config.

## Rules for agents

Do:

- Write entries only through `EntryManager`; read with `Entry::type($handle)`.
- Add a new content type as `schemas/{handle}.json` (or the plugin's `schemas/`) and run `magna:schema:diff` before `magna:schema:sync`.
- Treat remove-column and type-change as destructive; require explicit `--allow-destructive` and tell the user data is lost.
- Check `$field->encrypted` in every serializer, export or index you write; use `EncryptedFieldRedactor::PLACEHOLDER` semantics for management-style output.
- Listen to `Entry*` events for side effects (webhooks, cache, search) instead of subclassing or wrapping `EntryManager`.
- Filter on `$contentType` first in `decorateDeliveryEntry()` and avoid per-entry queries.
- Use `LocaleUrls` for locale-prefixed URLs and `PublicContentChanged` / `PublicUrlsMoved` for public cache and redirect changes.
- Put new config defaults in `src/Magna/Config/defaults/magna.php`.
- Add a regression test and run the full gates (pint, phpstan level 9, pest) after touching `src/Magna/Content` or `Delivery`.

Don't:

- Don't `Entry::type(...)->create()/update()` for real writes; it skips validation, revisions, slugs, hierarchy and events.
- Don't use reserved column names as field handles or invent field handles with uppercase/hyphens.
- Don't delete or update `Revision` rows (they throw); labeled revisions are the only prune-proof ones.
- Don't expose encrypted fields in delivery, filters or search indexes.
- Don't assume management tokens work on `/api/v1/content/*`; delivery routes require a delivery-scope token.
- Don't rely on `ExtendsEntryTable` having any effect in core 1.7.
- Don't return non-Filament-`Component` values from `entryFormExtensions()`; they are dropped.
- Don't change `Contracts/` signatures, event payloads or the delivery response shape without checking plugins for callers (public API stability).
- Don't add `app()`/`resolve()` outside the sanctioned static gateways; constructor-inject.
- Don't cache or reuse a `SchemaRegistry` type snapshot across requests in Octane; call `refreshDatabaseTypes()` semantics via the registry, not your own static state.
