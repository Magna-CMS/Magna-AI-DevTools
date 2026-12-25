# Blocks, page builder, themes and site kits — reference

> Verified against Magna core 1.7.6 and Plugin SDK 1.9.0, Pages plugin 0.9.4-alpha (2026-12-26).
> Source of truth: `src/Magna/Blocks/`, `src/Magna/Themes/`, the Plugin SDK `src/Contracts/`, and the first-party page-builder plugin (`magna-cms/pages`, public repo `Magna-CMS/Magna-Pages`; installed at `vendor/magna-cms/pages/src/`).

Where docs and source disagree, source wins. Items marked **(pages plugin)** live in the page-builder plugin, not core: core defines the contract, the plugin implements it. Without the plugin, theme upload, demo content and site kits are unavailable.

## 1. Mental model

- A page is a **block document** (field type `blocks`): sections → columns → blocks (blocks may nest via `children`).
- A **block** = a `block.json` schema (`BlockDefinition`) + a Blade view + optionally a data resolver. The builder inspector is generated from the schema; no builder code per block.
- A **theme** = presentation only: `theme.json`, `tokens.json`, `views/system/layout.blade.php`, `views/blocks/*.blade.php`, `assets/`, optional `starter/*.json` site-kit bundles.
- A **theme addon** styles a paired *plugin's* blocks inside a host theme.
- A **site kit** = JSON bundle of pages, templates, menus, patterns, settings and plugin-owned sections, keyed by slug/handle (never by id).

## 2. Block document format

Class: `src/Magna/Blocks/PageTree.php`; nodes `SectionNode`, `ColumnNode`, `BlockNode`.

Two accepted root shapes (both round-trip):

```jsonc
[ { "id": "…", "type": "section", "settings": {}, "columns": [ … ] } ]        // legacy list
{ "schemaVersion": "1.0", "sections": [ … ] }                                   // wrapped
```

`PageTree::SUPPORTED_SCHEMA_VERSIONS = ['1.0']`. An unsupported `schemaVersion` is rejected on save, never stripped.

```jsonc
{
  "schemaVersion": "1.0",
  "sections": [{
    "id": "sec-hero", "type": "section",
    "settings": { "cssClass": "hero", "background": "…", "padding": "…", "maxWidth": "…",
                  "anchor": "top", "tokenOverrides": { "--color-primary": "#2563eb" } },
    "columns": [{
      "id": "col-1", "span": 12, "settings": {},
      "blocks": [{
        "id": "blk-1", "block": "heading", "settings": {},
        "data": { "level": "h2", "text": "Hello", "align": "left" },
        "children": []
      }]
    }]
  },
  { "id": "sec-nav", "type": "ref", "part": "footer" }
  ]
}
```

Key names: section `columns`; column `blocks` + `span`; block `block` (the handle) + `settings` + `data` + `children`.

Rules (enforced by `PageTreeValidator`, structural and auth-free; runs on every save path including CLI, imports, theme activation):

- Section `type` is `"section"` or `"ref"`. A `ref` section (`{id, type:"ref", part:"<handle>"}`) splices a published template part at render; depth 1 only (parts do not ref parts); a missing/draft part renders nothing. A ref has no `columns`.
- Column `span` is an integer 1–12; spans in one section sum to 12. Ratios like 1.15/0.85 cannot be stored — use a class from the theme.
- Ids must be **unique per document** (recursive). They are *not* format-checked: ULIDs are generated when an id is missing, but hand-written ids (`"nova-sec-0011"`) are valid.
- Nesting: `PageTreeValidator::MAX_BLOCK_DEPTH = 6` levels of `children` below a column. The validator checks only the shape and depth of `children`; which blocks actually render children is decided by the block library.
- Every `block` handle must be registered in `BlockRegistry`.
- Keys beginning with `_` are reserved (`ReservedKeys`; today `_resolved`). They are rejected on save and shed on hydration; they exist only on the transient view payload.
- `settings.tokenOverrides` must be an object of non-empty string keys and values; a key containing `;` or `:`, or a value containing `;`, is rejected.
- **Tolerant reader:** unknown keys round-trip byte-for-byte on every node and on the root. Never fabricate absent keys. Extend `tests/Feature/Blocks/BlockDocumentRoundTripTest.php` when adding a format construct.
- `PageTreeAuthorizer` (actor pass): handles in `RAW_HTML_BLOCK_HANDLES` (`['html']`) need permission `blocks.raw_html`. A `null` actor (system/CLI) is allowed. Per-block gates: `requiresPermission` in the definition.
- Any data field may hold a binding instead of a literal: `{"$bind": "entry.title"}` or `{"$bind": "tag.<handle>"}` (dynamic tag). Bindings satisfy `required` and skip value validation.

## 3. Defining a block — `block.json`

Core's 29 blocks live in `src/Magna/Blocks/blocks/*.json` (button, callout, code, container, cta, divider, entries, faq, features, file, gallery, heading, hero, html, icon, image, logo, logos, pricing, quote, scheme-toggle, search, spacer, stats, table, team, testimonials, text, video). Plugins ship their own the same way.

```json
{
  "handle": "callout",
  "label": "Callout",
  "icon": "core:bolt",
  "category": "content",
  "container": false,
  "requiresPermission": null,
  "inlineFields": ["body"],
  "fields": [
    { "handle": "body", "type": "textarea", "label": "Body", "required": true },
    { "handle": "tone", "type": "select", "label": "Tone", "default": "info",
      "options": { "info": "Information", "danger": "Danger" } }
  ]
}
```

`BlockDefinition::fromArray()` (`src/Magna/Blocks/BlockDefinition.php`):

| Key | Rule |
|---|---|
| `handle` | **Required.** `/^[a-z][a-z0-9_-]*$/`, else `InvalidArgumentException`. |
| `label` | Defaults to title-cased handle. |
| `icon` | Default `heroicon-o-squares-2x2`; core icons use `core:<name>`. |
| `category` | Default `content`. Groups the Add panel. |
| `fields` | List of field objects (below). |
| `inlineFields` | Field handles editable on the canvas; names not in `fields` are dropped. Empty = first eligible field. |
| `requiresPermission` | Permission needed to insert the block, checked at any depth incl. pasted subtrees. |
| `container` | `true` ⇒ block holds `children`; its view receives `$childrenHtml` (print it; never render children yourself). |
| `sourcePlugin` | **Never set in JSON.** Stamped by the contract wirer (`withSourcePlugin()`). |

Field keys (`BlockField::fromArray()`): `handle` (required, non-empty), `type` (default `text`), `label`, `required`, `default`, `options` (`{value: label}` map), `optionsFrom` (class-string implementing `Magna\Blocks\Contracts\ProvidesOptions::options(): array<string,string>`, resolved from the container, evaluated lazily), `multiple`, `fields` (repeater item fields), `group` (inspector tab; absent = "Content"), `accept` (`media` fields: `image` default, or `any`; unknown values fall back to `image`).

Value-validated types (`BlockField::validateValue()`):

| Type | Contract |
|---|---|
| `alignment` | `left` \| `center` \| `right` |
| `color` | `#rgb`, `#rrggbb`, `#rrggbbaa`, or `token:<name>` (`token:[a-z][a-z0-9-]*`) |
| `icon` | `/^[a-z0-9:.-]+$/` |
| `link` | `/path`, `#anchor`, `http(s)/mailto/tel` URL, or `{"entry_type":…, "entry_id":…}` |
| `repeater` | list of objects, ≤ `BlockField::MAX_REPEATER_ITEMS` (100), validated against nested `fields`; **a repeater may not contain a repeater** (throws) |

Legacy types `text`, `textarea`, `richtext`, `json`, `select`, `number`, `media`, `url` are deliberately unvalidated at value level (stored content must never start failing saves). Any unknown type is accepted and rendered as a text input.

**Seeding** (`BlockDefinition::seedData()`): a freshly inserted block gets each field's `default`; a `required` field with no default is seeded only for `text/textarea/richtext` (the label), `select` (first option), `url/link` (`#`), `number` (`0`), `alignment` (`left`). `media`, `color`, `icon` are left absent — give required ones a `default`, or the block cannot be inserted (the first save fails validation). A theme can override seeds per handle with `blockSeeds` (§7).

### Registering blocks

- Core: `BlockRegistry::loadFromDirectory()` globs `*.json` (`src/Magna/Blocks/BlockRegistry.php`; methods `register`, `has`, `get`, `all`, `grouped`, `count`).
- Plugin: implement `Magna\Contracts\RegistersBlocks` (SDK `src/Contracts/RegistersBlocks.php`):

```php
public function blocks(): array; // list<\Magna\Blocks\BlockDefinition>
```

  `PluginContractWirer` registers each with `withSourcePlugin($manifest->name)` when the plugin is enabled. `sourcePlugin` is what makes a block eligible for addon view overrides.
- Views: `src/Magna/Blocks/BlocksServiceProvider.php` mounts `Blocks/resources/views` on the shared `magna::` namespace; the block view is `magna::blocks.<handle>`. Optional behaviour partial: `magna::block-behaviour.<handle>` (included beside whichever markup view wins; an override cannot drop it). Block views may not carry `<script>`.
- `php artisan magna:block:check <path-to-block.json>` **(pages plugin)**: parses via `BlockDefinition::fromFile`; exits non-zero on invalid JSON/handle/fields. Warns for a `required` field with no `default`, and when `<dir-of-blocks-dir>/resources/views/blocks/<handle>.blade.php` is absent (it computes `dirname($path, 2)`, so keep the `…/blocks/x.json` + `…/resources/views/blocks/x.blade.php` layout). Prints `requiresPermission` if set.

## 4. Rendering and data resolution

- **Views receive data; they never query.** Dynamic payloads are attached as `$block['_resolved']` on the transient view payload by `Magna\Blocks\Resolution\BlockDataResolver`, never stored.
- Resolver contract `Magna\Blocks\Resolution\ResolvesBlockData` (core, not an SDK contract):

```php
public function handle(): string;                    // block handle served
public function resolve(array $data): array;         // $data = stored field data → _resolved payload
```

  Shipped: `entries` (published-entry queries), `text` (sanitized richtext, `_resolved.body` — the only unescaped richtext path), `nav` (menu trees, from pages). A throwing resolver degrades to a gap. Per-render spend is bounded by `ResolverBudget` (`config('magna.render_budget')`: `max_resolvers` default 200, `max_milliseconds` 750, `slow_milliseconds` 250); it is `scoped` (Octane-safe).
- Richtext is sanitized on save and at render by `RichTextSanitizer`; the `text` block needs no `blocks.raw_html`.
- Headless: `?resolve=1` on `/api/v1/content/{type}[/{id}]` runs `DocumentResolver` and attaches `_resolved` per block; default `resolve=0` passes stored documents through `ReservedKeys::strip()`.
- URLs from block data go through `Magna\Blocks\Support\SafeUrl::sanitize()`.

## 5. Plugin extension contracts (SDK `Magna\Contracts\…`)

All are wired by `src/Magna/Plugins/PluginContractWirer.php` when the plugin is enabled. Builder registrations (blocks, data sources, dynamic tags, display conditions) use `vendor.name` style handles; site-kit section keys are `plugin:entity` (colon required). A disabled plugin leaves a safe gap, never an error.

### `RegistersDynamicTags` → `Magna\Blocks\DynamicTags\DynamicTag`

```php
// RegistersDynamicTags
public function dynamicTags(): array;   // list<DynamicTag>

// DynamicTag
public const CACHE_STATIC = 'static';   // shared-cache safe
public const CACHE_PAGE   = 'page';     // varies per page, not per visitor
public const CACHE_USER   = 'user';     // per visitor: page is not cached
public function handle(): string;       // 'chat.unread_count'
public function label(): string;
public function cacheability(): string; // one of CACHE_*
public function resolve(): string;      // presentation string; output is escaped
```

Bound in a field as `{"$bind": "tag.<handle>"}`. A missing tag renders `''` **and** makes the page uncacheable. `resolve()` runs on the public path: return only what the current visitor may see. Built-in, registered by the Pages plugin, not core: `site.year` (`CACHE_STATIC`). Registry: `DynamicTagRegistry` (`register`, `get`, `all`).

### `RegistersDataSources` → `Magna\Blocks\DataSources\DataSource`

```php
public function dataSources(): array;                     // list<DataSource>

public function handle(): string;                         // 'docs.latest'
public function label(): string;
public function fetch(array $config): array;              // list<array<string,string>>; $config = Loop block data
```

Items are flat string maps under conventional keys `title`, `url`, `description`, `date`, `image`; one Loop view renders any source, escaping everything and running `url`/`image` through `SafeUrl`. `fetch()` is public-path: anonymous-visitor-safe regardless of document config. The loop clamps to the block's limit (1–50). Optional companions in `src/Magna/Blocks/DataSources/`: `PaginatedDataSource::fetchPage(array $config, int $page, int $perPage): DataSourcePage` (`items`, `total`) and `DeclaresCacheability::cacheTags(array $config): array` / `nextChangeAt(array $config): ?DateTimeInterface`. Built-in, registered by the Pages plugin, not core: `pages.latest`.

### `RegistersDisplayConditions` → `Magna\Blocks\Conditions\DisplayCondition`

```php
public function displayConditions(): array;               // list<DisplayCondition>

public function handle(): string;                         // 'shop.has_items'
public function label(): string;
public function evaluate(array $condition, ?Authenticatable $user, \Illuminate\Support\Carbon $now): ConditionVerdict;
```

Stored in a node's `settings.conditions`. Pages ships `auth` and `schedule`. `ConditionVerdict` (constructor `visible`, `cacheable = true`, `expiresAt = null`) has factories `visible()`, `hidden()`, `until(bool $visible, ?Carbon $expiresAt)`, `hiddenUncacheable()`, `perVisitor(bool $visible)`. Anything that reads visitor state MUST return an uncacheable/per-visitor verdict. Never trust `$condition`'s shape. A throwing or unregistered condition hides the node and makes the page uncacheable. Registry: `DisplayConditionRegistry` (`register`, `get`, `has`, `all`).

### `RegistersSiteKitSections` → `SiteKitSection` (+ optional `RemovesSiteKitRows`)

```php
// RegistersSiteKitSections
public function siteKitSections(): array;                 // list<SiteKitSection>

// SiteKitSection
public function key(): string;                            // MUST contain ':' e.g. 'forms:forms'
public function export(): array;                          // list<array>, deterministic order
public function diff(array $rows): array;                 // array{added: list<string>, changed: list<string>, localOnly: list<string>}
public function apply(array $rows, ?string $actorId = null): int; // upsert, returns rows written

// RemovesSiteKitRows (separate interface so existing sections stay loadable)
public function keep(array $row): ?string;                // reason to keep, or null if removable
public function remove(array $rows, ?string $actorId = null): int;
```

Collected under the container binding `magna.site_kit.sections`. Rules: reference rows by stable human identity (handle/slug/name), never id; apply is an upsert inside the kit's single transaction; skip malformed rows, throw only for genuine failure (aborts the whole kit). `remove()` receives only rows `diff()` reports as neither added nor changed, and must skip anything `keep()` holds.

Other SDK capability contracts exist (`RegistersAdminResources`, `RegistersCommands`, `ProvidesFrontendPages`, …) — out of scope here.

## 6. Page-builder API **(pages plugin)**

Routes in `vendor/magna-cms/pages/routes/web.php`, prefix `pages-builder`, middleware `auth`, same session/CSRF as the panel (no bearer token).

| Route | Purpose |
|---|---|
| `GET /pages-builder/edit/{id}` | SPA shell (permission `pages.content`) |
| `GET /pages-builder/{id}` | Bootstrap payload: `document`, `registry`, `maxBlockDepth`, `tokens`, `capabilities` |
| `PATCH /pages-builder/{id}` | Apply a batch of edits |
| `GET /pages-builder/{id}/canvas` | Page rendered in builder mode (production renderer + node markers) |
| `POST /pages-builder/{id}/fragment` | One node re-rendered from posted, unsaved state |
| `GET /pages-builder/registry` | Installed block catalog |
| `POST /pages-builder/{id}/publish`, `/request-publish`, `/heartbeat`, `/take-over`, `/release` | Publish workflow and edit lock |

Patch protocol: JSON Patch operations `add | remove | replace | move` only (no `copy`/`test`). `add` at a list index **inserts before**; `remove` closes the gap. A batch is all-or-nothing: authorize every op, apply, then validate the whole result (ids, spans = 12, depth); failure = `422`. Pointers look like `/0/columns/0/blocks/0/data/text`.

Classification (`PatchClassifier`) → permission:

| Kind | Matches | Permission |
|---|---|---|
| content | under a block's `data` | `pages.content` |
| binding | `data` write whose value is `{"$bind":…}` | `pages.design` |
| content | `settings.label` | `pages.content` |
| style | under a node's `settings` (except `label`, `hidden`, `columnTemplate`) | `pages.design` |
| condition / lock | `settings` paths containing `conditions` / `locked` | `pages.design` |
| structure | positional writes in sections/columns/blocks/children; keys `id`, `type`, `block`, `span`, `part`; `settings.hidden`, `settings.columnTemplate` | `pages.layout` |

Unclassified paths **deny**. Replacing a whole `data` or `settings` object in one op is denied — write individual keys. Canvas markers are attributes on the existing element (`data-magna-node`, `data-magna-kind`), never wrappers, and never on the public site. A container block's view prints `$childrenHtml`.

## 7. Themes

### Package layout

```
themes/{vendor}/{name}/
├── theme.json
├── tokens.json                        # optional
├── views/system/layout.blade.php      # optional (a fallback shell exists; audit warns)
├── views/blocks/{handle}.blade.php    # per-block overrides
├── assets/                            # served via the asset route
└── starter/*.json                     # optional site-kit bundles (demo content)
```

Themes dir: `config('magna.themes_path')`, default `base_path('themes')` (`ThemeManager::directory()`). A theme is inert data: no boot, no enable step; activation is the setting `Magna\Themes\ThemeSettings::$active` (`?string`, vendor/name). A directory whose manifest `name` does not resolve to its own path is skipped by `ThemeManager::installed()`. A malformed theme is skipped, not fatal.

### `theme.json` — `ThemeManifest` (`src/Magna/Themes/ThemeManifest.php`)

```json
{
  "name": "acme/aurora",
  "displayName": "Aurora",
  "description": "…",
  "version": "1.0.0",
  "author": "Acme",
  "license": "MIT",
  "homepage": "https://example.com",
  "screenshot": "screenshot.png",
  "tags": ["portfolio"],
  "compat": { "magna": "^1.7", "plugins": { "magna-cms/pages": "^0.3" } },
  "blockSeeds": { "features": { "heading": "What we do" } },
  "demoContent": ["starter/site.json"]
}
```

- **Required:** `name` (lowercase `vendor/name`, exactly one slash, no dots; `ThemeManifest::isValidName()`) and non-empty string `version`. Missing → `InvalidThemeException`. `compat.magna` is *not* enforced as present: it defaults to `^1.0`.
- `name` must equal the package identity and the directory path.
- **`type`**: the literal strings are `"magna-theme"` (default, also anything unrecognised) and `"magna-theme-addon"` (`ThemeManifest::TYPE_THEME` / `TYPE_ADDON`). The value `"addon"` is **not** recognised — it silently yields a full theme.
- **Addon-only** (validated only when `type` is the addon constant): `extends` — required string, a valid theme name or `"*"`; `pairsWith` — required, non-empty list of plugin names; `priority` — int, default `0`. Missing/invalid ⇒ `InvalidThemeException`.
- `compat.plugins`: `{package: semver}`. Checked at **activation** (not install) against *enabled* plugin versions; an unmet floor refuses activation naming both versions. Entries with a non-`vendor/name` key or empty value are dropped. If the plugins table is unreadable (during install) the check is skipped. Declare a floor only for a feature the rendering genuinely needs (e.g. `settings.row.columnTemplate`): an older plugin silently drops unknown block settings.
- `blockSeeds`: `{handle: {fieldHandle: value}}`, merged *over* the registry seed when the builder inserts a block (`BuilderBootstrap::seedFor`). List-shaped (integer-keyed) seeds are dropped.
- `demoContent` is read by `ThemeContent` (not a `ThemeManifest` property): list of paths under `starter/`. Absent ⇒ every `starter/*.json` counts. Entries must be real `.json` files inside the theme's own `starter/`; others (e.g. `../x`) are refused.
- Core compat is re-checked at activation: `ThemeManager::activate()` refuses an addon, an incompatible theme, or unmet plugin floors, then saves the setting and refreshes rendered output.

### `ThemeManager` (`src/Magna/Themes/ThemeManager.php`)

`directory()`, `pathFor(string $name): string` (validates the name; throws `InvalidThemeException`), `installed(): array<string,ThemeManifest>`, `find(string)`, `active(): ?ThemeManifest` (never an addon), `activeAddons(): list<ThemeManifest>`, `activate(string)`, `deactivate()`, `remove(string $name, bool $removeDemo = false, ?string $actorId = null): array`, `content(): ThemeContent`, `contentUpdates(): ThemeContentUpdates`. Removing the active theme deactivates it first; with `$removeDemo` its untouched demo content is removed first and a failure aborts the removal.

`activeAddons()` = installed addons, compatible with core, whose `extends` is `"*"` or the active theme's name. Order: specific `extends` before `"*"`, then higher `priority`, then name.

### View resolution **(pages plugin)** — `Magna\Pages\Themes\ThemeViewResolver`

Block view chain: `addon → theme::blocks.{handle} → magna::blocks.{handle} → nothing`. An addon view is consulted only if the block's `sourcePlugin` is in that addon's `pairsWith`; **core blocks (sourcePlugin null) can never be overridden by an addon**. Layout: `theme::system.layout` else the plugin's built-in shell; addons never supply layouts. Missing view = empty output on the public site.

### Tokens — `tokens.json` → CSS variables (`ThemeTokens`)

```json
{ "colors": { "primary": { "value": "#2563eb", "dark": "#60a5fa", "label": "Primary" } },
  "layout": { "maxWidth": { "value": "1152px" } } }
```

Naming: `colors.X` → `--color-<kebab(X)>`; every other category → `--<kebab(key)>` (`layout.maxWidth` → `--max-width`). A bare scalar is accepted in place of `{value}`. A `dark` value is emitted for dark scheme only for tokens that declare one. Empty values and values containing `;`, `(`, `<` or `>` are dropped at render; the audit flags only `;` and `(`. Addon tokens are additive: keys the theme declares are ignored. The compiled `:root{…}` rule reaches the layout as `$tokensCss`.

### Layout shell variables

`views/system/layout.blade.php` receives: `$title`, `$siteName`, `$tokensCss`, `$headerMenu`, `$menu` (`fn(string $handle): array`), `$homeUrl` (not always `/`), `$pageUrl` (`fn(string $slug): ?string`, published pages only), `$headerPartHtml` / `$footerPartHtml` (render them instead of built-in chrome when non-empty), `$headHtml`, `$headProvides`, `$seoTitle`, `$metaDescription`, `$builderMode`, `$popupsHtml`, `$mainHtml`/`$sectionsHtml`, plus render internals (`$tree`, `$registry`, `$resolver`, `$blockViewFor`). Render the body with `@include('magna-pages::partials.sections')`. Reference implementation: `themes/magna-cms/launch`.

### Assets — `ThemeAssets` / `ThemeAssetController`

- Route `GET /theme-assets/{vendor}/{theme}/{path}` (name `magna.theme-assets`, `routes/web.php`; sessionless/cookie-free). Responses: `Cache-Control: public, max-age=31536000, immutable`, `X-Content-Type-Options: nosniff`.
- `ThemeAssets::resolve()` fences: valid installed theme; plain path segments (no empty/`.`/`..`/backslash/NUL); extension whitelist `ThemeAssets::TYPES` = `css js woff2 woff svg png jpg jpeg webp ico`; `realpath` strictly inside the theme directory. Anything else is 404 (so `.json`, `.map`, `.avif`, `.gif`, `.mp4` are NOT servable).
- Use `magna_theme_asset('assets/theme.css')` (`src/Magna/Themes/helpers.php`) or `ThemeAssets::urlForActive($path)`: returns the versioned URL of a file in the **active** theme with `?v=<md5 prefix 12>`; the hash makes the immutable cache safe. The path is relative to the theme root, so include `assets/`.

### Audit — what `magna:theme:check` enforces **(pages plugin)**

`php artisan magna:theme:check [vendor/name]` (omit to check all installed; errors ⇒ exit non-zero). Core only defines `Magna\Themes\ThemeAudit::errors(string $themeDirectory): list<string>`; the pages plugin binds it (`ThemePackageAudit` → `ThemeAuditor`). Zip uploads call it and **refuse** on any error; with no audit bound, uploads are refused outright. Rules (`Magna\Pages\Themes\ThemeAuditor`):

Errors:
- `theme.json` unreadable / invalid (any `InvalidThemeException`).
- `tokens.json` not valid JSON, or a token value containing `;` or `(`.
- Addon shipping any view outside `views/blocks/`.
- Raw `<?php`, `<?=`, `<?` in a view (`@php` blocks remain allowed but are scanned).
- Calls to: `eval exec shell_exec system passthru proc_open popen file_get_contents file_put_contents fopen unlink rmdir require require_once include include_once base64_decode` (Blade `@include` is fine).
- Query/container use: `Entry::type(`, `::query(`, `DB::`, `resolve(`, `app(<anything>)`, `app()->x` (the single exception is `app()->getLocale()`).
- `{!! … !!}` unless the expression is exactly one of `$tokensCss $headerPartHtml $footerPartHtml $popupsHtml $mainHtml $sectionsHtml $headHtml` (optionally `?? ''`/`?? ""`), or `$block['_resolved']['<key>']` (optionally `?? e(…)`).
- `<script>` in any `views/blocks/*` view.

Warnings: non-addon theme without `views/system/layout.blade.php`; an override of a core/plugin block view that drops inline `<script>` the default carries (when no `block-behaviour` view exists for that handle); an override that omits a `data-magna-*` hook present in the default view.

### Installing / updating

- `ThemeZipInstaller::install(string $zipPath, ?string $actorId = null): string` (upload): refuses backslash zip entries (PowerShell `Compress-Archive`), extracts via `PackageExtractor` (zip-slip, symlinks, size ceiling), requires `theme.json` at the root, runs the audit, then `ThemeInstaller::place()`. Uses cache lock `magna.themes.install`.
- `ThemeInstaller::place(string $contentRoot, ?string $expectedName = null, ?string $actorId = null): string` is the single route (marketplace and upload): validates compat and expected name, backs up the old version to `storage/app/magna-themes/backups` (last 3 kept), swaps the directory, records the version. **Never activates**. An update of the *active* theme keeps it active and carries content (below).
- `ThemeSiteKit::bundles($themeDir)` lists `starter/*.json`; `updateNotice()` is what an update says when no content updater exists.

### Theme content (demo content) — core contracts, plugin implements

| Contract | Behaviour |
|---|---|
| `ThemeContentImporter::importMissing(array $kit, ?string $actorId = null): array` | Install-time demo import: only adds what is missing (page by slug+locale, menu by handle if empty, pattern by name); existing rows are `skipped`; home/404 set only if unset; never touches maintenance mode. |
| `ThemeContentUpdater::update(array $base, array $kit, ?string $actorId = null): array{updated,added,kept}` and `replace(array $kit, array $keys, ?string $actorId = null): int` | Update-time **three-way** merge (outgoing theme bundle = base, site, incoming bundle): site = base ⇒ take new; site = incoming ⇒ nothing; edited ⇒ **kept** and listed. Never deletes. `replace()` = "Use theme version", leaving the replaced version restorable. |
| `ThemeContentRemover::preview(array $kit): array` / `removeUntouched(array $kit, ?string $actorId = null): array` | Removes only rows still identical to the bundle and not needed by anything else; reports `keep` with a reason. |

Entry keys look like `page:pricing@` or `menu:primary`. `ThemeContent` (`import`, `bundles`, `available`, `removeDemo`) reads bundles (`.json`, ≤ 25 MB, only inside `starter/`); `ThemeContentUpdates` snapshots the outgoing bundles *before* files are swapped and remembers kept entries until resolved. Implementations: `SiteKit/ThemeKitImporter`, `ThemeKitUpdater`, `ThemeKitRemover` **(pages plugin)**. Nothing records where content came from: the bundle is the record, so removal must run while the theme's files still exist.

## 8. Theme addons

Manifest: `"type": "magna-theme-addon"`, `extends`, `pairsWith`, optional `priority`. Applies automatically alongside its host (no activation; cannot be activated as the theme). Scaffold: `php artisan magna:theme-addon:make <vendor/name> --extends=<host or *> --pairs-with=<plugin> [--pairs-with=…]` **(pages plugin)** — requires at least one `--pairs-with`; `--extends` defaults to `*` (only the first `--extends` is used); writes `theme.json` (version `0.1.0`, `compat.magna ^1.0`), empty `views/blocks/`, and `tokens.json` (`{"colors":{}}`); fails if the directory exists. Reference: `themes/magna-cms/studio-pages-kit` (extends `magna-cms/theme-studio`, pairs with `magna-cms/pages`). `pairsWith` values are compared with the plugin's manifest `name`.

## 9. Site kits **(pages plugin)**

Class `Magna\Pages\SiteKit\SiteKit` (`vendor/magna-cms/pages/src/SiteKit/SiteKit.php`), `VERSION = 1`. `assertKit()` rejects anything whose `format !== "magna-site-kit"` or `version !== 1`.

```jsonc
{
  "format": "magna-site-kit", "version": 1,
  "pages":     [ { "status": "published", "title": "Home", "slug": "home", "path": "home", "locale": "",
                   "meta_title": "…", "meta_description": "…", "blocks_data": { /* block document */ },
                   "page_settings": {}, "template": "…" } ],
  "templates": [ /* same row shape, entry type pages_template: template parts */ ],
  "menus":     [ { "handle": "primary", "name": "Primary", "tree": [ /* menu items, page refs by slug */ ] } ],
  "patterns":  [ { "name": "…", "kind": "…", "document": { } } ],
  "settings":  { "home_page_slug": "home", "not_found_page_slug": "404",
                 "maintenance_mode": false, "collection_mounts": [] },
  "forms:forms": [ /* plugin section rows */ ]
}
```

- Entry row keys exported: `status` plus `title slug path locale translation_group template kind meta_title meta_description blocks_data page_settings` (nulls omitted). Page rows have no `parent` key (Pages 0.9.4-alpha).
- Everything cross-references by **slug/handle**. Media is referenced by id and is **not bundled** — promote media separately.
- Plugin sections: top-level keys containing `:`, claimed via `RegistersSiteKitSections`. A key no enabled plugin claims is skipped and reported (`unknownKeys()`), never fatal.

Commands (all pages plugin):

| Command | Effect |
|---|---|
| `php artisan magna:site:export <path>` | Writes the current site as a kit (`SiteKit::build()`), pretty JSON. |
| `php artisan magna:site:diff <path>` | Reports what applying would change for pages, templates, menus and plugin sections (added / changed / local-only) without writing; also reports unknown sections. Patterns and settings (incl. `maintenance_mode`) are not reported. |
| `php artisan magna:site:sync <path>` | **Upsert** in one transaction (whole kit or nothing), flushes the page cache, prints counts per kind and per plugin section, warns on skipped unknown sections. Never deletes pages or other rows absent from the kit, **but** a menu named in the kit has all its items deleted and replaced. **It overwrites** pages that exist under the same slug+locale and writes `maintenance_mode`, so diff first on a site whose pages were edited. |

Kit apply variants inside `SiteKit`: `apply()` (sync, upsert) vs `applyMissing()` (demo import: add-only). Theme install/update use the latter and the three-way updater, not `sync`.

## 10. Gotchas

- `"type": "addon"` in theme.json is ignored (full theme). Use `"magna-theme-addon"`.
- `ThemeAssets` has a closed extension whitelist; an asset with another extension 404s with no hint.
- `magna_theme_asset()` resolves against the *active* (host) theme, even from an addon view. For addon files use `route('magna.theme-assets', ['vendor' => '<addon-vendor>', 'theme' => '<addon-package>', 'path' => 'assets/…'])`.
- Updating a theme that is not active changes files only; its content is carried only when the active theme is the one updated.
- A required block field with no default and no seedable type makes the block uninsertable.
- Inflated CSS selector specificity (qualifying `.split.wide-left > …`) silently defeats your media queries; name the thing (a container `cssClass`) and keep selectors short.
- Column `span` is integer twelfths; encode other ratios in theme CSS.
- Never edit `tokens.json` values to contain `(` (e.g. `calc()`, `var()`, `rgb()`): they are rejected. Use hex values.

## Rules for agents

Do:
- Verify block JSON with `magna:block:check` and themes with `magna:theme:check <vendor/name>` before declaring done; both come from the pages plugin, so enable it first.
- Give every `required` block field a `default` unless its type is seedable.
- Keep theme views presentation-only: escape with `{{ }}`; use `$pageUrl`, `$menu`, `$block['_resolved']`; pass block-data URLs through `SafeUrl::sanitize()`; make every view render with all optional fields empty.
- Reference theme assets through `magna_theme_asset()` and keep CSS in asset files (cacheable pages).
- Declare `compat.plugins` only for a plugin feature the rendering truly needs.
- Declare dynamic-tag/condition/data-source cacheability honestly; per-visitor ⇒ `CACHE_USER` / per-visitor verdict.
- Reference site-kit rows by slug/handle/name; give plugin sections a namespaced key (`plugin:entity`).
- Run `magna:site:diff` before `magna:site:sync` against any site with live content.

Don't:
- Don't put `<script>`, raw PHP, `app()`, `resolve()`, `Entry::type()`, `::query()`, `DB::` or unlisted `{!! !!}` in theme views.
- Don't ship PHP, migrations or providers in a theme; logic belongs in a plugin.
- Don't expect an addon to restyle a core block or supply a layout.
- Don't store keys starting with `_` in documents, or invent ids by id-format assumption (uniqueness is the only rule).
- Don't replace a whole `data`/`settings` object in one patch op; write individual keys.
- Don't use `Compress-Archive` for theme zips (backslash entries are refused); use forward slashes.
- Don't change a public contract signature in the SDK (`vendor/magna-cms/plugin-sdk/src/Contracts/`) or a core domain `Contracts/` directory (e.g. `src/Magna/Blocks/Contracts/`) without checking plugin callers.
