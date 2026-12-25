# Magna Pages (`magna-cms/pages`)

> Verified against Magna core 1.7.6 and Plugin SDK 1.9.0 (2026-12-26), Pages plugin 0.9.4-alpha.

The plugin that turns a headless Magna install into a rendered website: it serves public pages, owns the visual page builder, templates (headers/footers/parts/popups/collection templates), menus, redirects, a guest page cache, global styles, review/publish workflow, edit locks, experiments, site kits and theme tooling. It is the largest first-party plugin; this file maps its public surface and integration points. Builder internals, block document format, theme layout and site-kit file format are in [blocks-builder-themes.md](../blocks-builder-themes.md) — not repeated here. User docs ship in the plugin's `docs/01..10-pages-*.md`.

Source: https://github.com/Magna-CMS/Magna-Pages (`magna.json`, `src/PagesPlugin.php`, `src/PagesSettings.php`, `routes/web.php`, `routes/api.php`, `schemas/*.json`, `database/migrations/*`, `src/Http/Controllers/*`, `src/Builder/*`, `src/Render/*`, `src/Cache/*`, `src/SiteKit/*`, `src/Themes/*`).

## 1. Manifest facts

| Key | Value |
|---|---|
| name / version | `magna-cms/pages` / `0.9.4-alpha`, license `proprietary` (source is public) |
| compat | `magna >=1.6.2 <2.0`, `php ^8.3` |
| entry | `Magna\Pages\PagesPlugin` |
| provides | `settingsPages`, `adminNavigation`, `contentTypes: ["page","pages_template"]` (no `apiRoutes` flag, yet `routes/api.php` is loaded: `/api/v1/pages/...`) |
| content types | `page` (localizable, draftable, hierarchical), `pages_template` (localizable, draftable) from `schemas/*.json` |

| Permission | Meaning (from plugin docs; enforced by `Gate::authorize` in controllers) |
|---|---|
| `pages.content` | Pages screen; open builder; edit field data inside blocks; comments; view/restore revisions; request publication; library/pattern/revision reads |
| `pages.layout` | structural edits (add/remove/move sections, columns, blocks); save/delete patterns; create header/footer from builder |
| `pages.design` | styles, bindings, display conditions, node locks, page settings, site-wide tokens (Design drawer), install header/footer from library, scheduled design changes |
| `pages.publish` | publish from builder; Review queue approve/return; Experiments |
| `pages.settings` | Site settings, Menus |

Per-patch authorization is by operation kind (`PatchClassifier` → `PatchAuthorizer`); `PageTreeAuthorizer` re-checks whole documents posted to canvas, preview and library endpoints. Blocks may add `requiresPermission` (e.g. core HTML block needs `blocks.raw_html`).

## 2. SDK contracts implemented

| Contract | Contribution |
|---|---|
| `RegistersAdminNavigation` | group "Site": Pages (`pages.content`), Review queue and Experiments (`pages.publish`), Scheduled design (`pages.design`), Menus and Site settings (`pages.settings`) |
| `RegistersSettingsPages` | `PagesSettingsPage, MenusPage, PagesIndexPage, ReviewQueuePage, ExperimentsPage, StyleSchedulesPage` |
| `RegistersBlocks` | blocks `loop`, `embed`, `locale-switcher`, `nav` |
| `RegistersDataSources` | `LatestPagesSource` |
| `RegistersDynamicTags` | `CurrentYearTag` |
| `RegistersCommands` | ten commands (§5) |

`boot()` also: loads views as `magna-pages` and shared `magna`; registers block resolvers `NavBlockResolver`, `LoopBlockResolver`, `EmbedBlockResolver` with `BlockDataResolver`; binds `ProvidesDocumentPreview` → `ThemedDocumentPreview`, `GuardsDocumentEdits` → `LivewireEditGuard`; binds core theme-content contracts (`ThemeContentImporter/Updater/Remover` → `ThemeKitImporter/Updater/Remover`, `ThemeAudit` → `ThemePackageAudit`) when those interfaces exist; feeds `SiteKit` from container key `magna.site_kit.sections`; registers `DocumentHead` singleton and `PagesSeoIntegration`; listens to `EntryUpdated/Published/Unpublished/Deleted`, `SettingsSaved` (groups general, theme, seo → flush site cache), `PublicContentChanged`, `PublicUrlsMoved` (→ `RecordMovedUrlRedirects`); `Entry::updating` → `RecordSlugRenameRedirect`; schedules `magna:pages:cache-prune` hourly.

## 3. Extension points provided

| Point | How other plugins/themes use it |
|---|---|
| Blocks | register via `RegistersBlocks` or `block.json` (`magna:block:check`); see [blocks-builder-themes.md](../blocks-builder-themes.md) §3–4. Pages-added blocks: `loop` (data source select via `DataSourceOptions`, `limit`, `pagination`), `embed` (`url` link, `caption`), `locale-switcher`, `nav` (`menu` select via `MenuOptions`) |
| Data sources | `RegistersDataSources` → `DataSource` objects appear in the Loop block; Pages ships `LatestPagesSource` |
| Dynamic tags | `RegistersDynamicTags` → `DynamicTag`; Pages ships `CurrentYearTag` |
| Display conditions | `auth`, `schedule` shipped; `DisplayConditionRegistry` accepts more (see reference) |
| Block data resolvers | `BlockDataResolver::register(ResolvesBlockData)` (what Forms and Blog do) |
| Frontend pages | plugins implementing `ProvidesFrontendPages` (e.g. Blog) are mounted by `FrontendPageResponder`; a Pages page published at the same path wins |
| Collection mounts | setting `collection_mounts` `[{type, prefix}]` serves `/{prefix}` archive and `/{prefix}/{slug}` for content types whose schema is `publiclyRenderable`; collection templates are `pages_template` rows with `kind=collection` |
| Site kits | plugins add rows via `RegistersSiteKitSections`/`SiteKitSection` (key must be `plugin:entity`; duplicate keys fail). `magna:site:export|diff|sync` handle pages, templates, menus, site settings plus registered sections |
| Theme content | core contracts bound here: demo-content install/update/remove and theme audit (`magna:theme:check`) |
| Cache | Pages caches guest GET/HEAD pages (header `X-Magna-Cache`: `hit`, `miss` or `bypass`). Invalidate by dispatching `Magna\Frontend\Events\PublicContentChanged::tagged([...tags], 'your/plugin')`; announce moved URLs with `PublicUrlsMoved::dispatch($moves, 'your/plugin')` so redirects are recorded |
| SEO | `Seo\PagesSeoIntegration::register`, `PagesSeoSource`/`PagesSeoHead` feed the optional SEO plugin; `Render\DocumentHead` collects head fragments |
| Consent | setting `integrations` `[{handle,label,category,src}]`; `necessary` loads always, `analytics`/`marketing` render inert until consent; only `https://` sources survive `ConsentScripts` |
| Layout parts | headers/footers/parts/popups are `pages_template` entries (`kind` ∈ part, page, collection, popup, system; `role` ∈ generic, header, footer; `behaviour` json) |

Content type fields. `page`: `title` (text, required), `slug` (slug from title), `meta_title`, `meta_description`, `template` (text), `blocks_data` (blocks), `page_settings` (json). `pages_template`: `title`, `slug` (handle), `kind`, `role`, `behaviour`, `blocks_data`, `page_settings`.

Events fired by this plugin for others to hook: none declared. It listens only (§2).

## 4. Settings

Class `Magna\Pages\PagesSettings`, group `pages` (Site → Site settings, `pages.settings`). No secret fields. Generated from the inventory:

| Field | Type | Default | Meaning |
|---|---|---|---|
| `home_page_id` | ?string | null | page entry served at `/` |
| `not_found_page_id` | ?string | null | page rendered for unknown URLs; null = plain 404 |
| `maintenance_mode` | bool | false | guests get 503 holding page (`Retry-After: 600`); authenticated panel users still browse the real site |
| `navigation_feedback` | bool | true | progress bar / instant-navigation feel |
| `color_scheme` | string | `'system'` | how the site reads (follows visitor preference by default) |
| `default_header_id` | ?string | null | default header (`pages_template` id) |
| `default_footer_id` | ?string | null | default footer |
| `collection_mounts` | array | `[]` | `[{type, prefix}]`, validated on read |
| `integrations` | array | `[]` | consent-gated third-party scripts (see §3) |

Global design tokens are stored separately (`pages_global_styles`, §8) and edited through the builder Design drawer; the active theme declares which variables are accepted.

## 5. CLI commands and schedule

| Command | Args/options | Purpose |
|---|---|---|
| `magna:block:check` | `path` | validate a `block.json` |
| `magna:pages:cache-prune` | — | delete expired page-cache entries (scheduled hourly) |
| `magna:pages:demo` | `--force` | install the demo site (pages, menu, home page, Launch theme) |
| `magna:pages:e2e-user` | `--password=` | create the Playwright test user (test environments only) |
| `magna:pages:prune-fixtures` | `--dry-run --quiet-unless-found` | delete pages left behind by the e2e suite |
| `magna:site:export` / `diff` / `sync` | `path` | site-kit bundle export / compare / apply (upserts only) |
| `magna:theme-addon:make` | `name --extends= --pairs-with=` | scaffold a theme addon |
| `magna:theme:check` | `[theme]` | audit theme packages (manifest, tokens, view rules) |

Note: several of these (`magna:block:check`, `magna:site:*`, `magna:theme*`) exist only when Pages is enabled. See also [cli-commands.md](../cli-commands.md).

## 6. HTTP routes

Public:

| Method | URI | Name | Notes |
|---|---|---|---|
| GET | `/api/v1/pages/menus/{handle}` | `pages.api.menus.show` | no auth by design (same public navigation as the site); `handle` `[a-z0-9_-]+`; 404 `{"message":"Menu not found."}`; JSON `{handle, name, items:[{label,url,target,title_attr,css_class,rel,description,children}]}` |
| POST | `/pages-experiments/track` | `pages.experiments.track` | public, CSRF exempt, rate-limited; body `experiment`, `variant`, `event` (`exposure`\|`conversion`); always 204; counts only for variants already registered in `pages_experiment_stats` |
| any (fallback) | `/{fallbackPlaceholder}` | `pages.web.show` | `PageController`: maintenance gate → page cache → locale-prefix split (`/fr/about`) → redirects → page/collection/frontend-page resolution → 404 page |

Builder (all behind `auth`; every action additionally `Gate::authorize(<permission>)`; same session and CSRF as the panel, no bearer token). Route families under `/pages-builder`:

| Family | Routes (names `pages.builder.*`) | Gate |
|---|---|---|
| SPA shell and assets | `edit/{id}`, `app/{path}` (asset allow-list by extension), `bridge.js` | `pages.content` |
| Document | `GET {id}` (bootstrap), `PATCH {id}` (batched edits), `PUT {id}/settings`, `canvas`, `fragment`, `registry` | content; design/layout per patch kind |
| Lock and publish | `heartbeat`, `take-over`, `release`, `publish`, `request-publish` | content / `pages.publish` |
| Review queue | `requests`, `requests/{id}/approve`, `requests/{id}/return` | `pages.content` or `pages.publish` per action |
| Revisions | `{id}/revisions`, `.../preview`, `.../restore` | content |
| Comments | `{id}/comments` (GET, POST), `.../resolve` | content |
| Checks | `{id}/a11y`, `{id}/performance` | content |
| Patterns | `patterns` (CRUD), `patterns/{id}/instance` | content read; layout write |
| Library | `library`, `library/collections/{slug}`, `library/{slug}/instance|preview|install-chrome`, `chrome` | content; design for install |
| Global styles | `GET/PUT styles` | content read; `pages.design` write |
| Media | `GET/POST media` | `media.view` / `media.upload` |
| Preview | `POST /pages-preview` (`pages.web.preview`, `auth`) | `blocks.preview` |

Locks expire without a heartbeat; saving, publishing, page settings and restore need the lock. These endpoints are plugin-internal (consumed by the bundled SPA); do not build integrations on them.

## 7. Admin pages

| Page | Slug | Group | Permission |
|---|---|---|---|
| `PagesIndexPage` (tree, create, publish) | `pages-index` | Site | `pages.content` |
| `ReviewQueuePage` | `pages-review-queue` | Site | `pages.publish` |
| `ExperimentsPage` | `pages-experiments` | Site | `pages.publish` |
| `StyleSchedulesPage` | `pages-style-schedules` | Site | `pages.design` |
| `MenusPage` | `pages-menus` | Site | `pages.settings` |
| `PagesSettingsPage` | `pages-settings` | Site | `pages.settings` |

No Filament resources. Content editing outside the builder uses core's entry form (respects the same edit lock).

## 8. Database

Content in core entry tables `magna_entries_page`, `magna_entries_pages_template`. Plugin tables (from migrations and uninstall list): `pages_redirects`; `pages_menus`, `pages_menu_items`, `pages_menu_revisions`; `pages_cache`, `pages_cache_keys`; `pages_document_locks`; `pages_patterns`; `pages_global_styles`, `pages_style_revisions`; `pages_publish_requests`; `pages_comments`; `pages_changesets`, `pages_changeset_items`; `pages_experiment_stats`; `pages_style_schedules`. Uninstall drops all of these and the two content types.

## 9. Extending correctly

- Add a block: return a `BlockDefinition` from `blocks()` (or ship `block.json`), put its view on the shared `magna::blocks.*` namespace from a directory that holds nothing else, add a `ResolvesBlockData` resolver when it needs data, then run `php artisan magna:block:check`.
- Add data to the Loop block: implement `DataSource` and `RegistersDataSources`; implement cache tags and `nextChangeAt` so scheduled content refreshes.
- Anything that varies per visitor must use an uncacheable/per-visitor condition verdict or it will be baked into the shared guest cache.
- Ship demo content or kits through `SiteKitSection` rows keyed `plugin:entity`; refer to records by handle/slug, never by id.

## Rules for agents

- Never add an unauthenticated route under `/pages-builder`; every builder action needs `auth` plus a `Gate::authorize` on one of the five `pages.*` permissions.
- Never put per-visitor data (CSRF tokens, user names) into cached page output; use `<x-magna::form-token/>`-style deferred fetch or an uncacheable condition.
- Never bypass `PatchAuthorizer`/`PageTreeAuthorizer` by writing `blocks_data` directly from a controller that is reachable by non-designers.
- Do not rely on `/pages-builder/*` as an API; it is internal and may change. Use the menus API and core content API.
- After changing public URLs dispatch `PublicUrlsMoved`; after changing public content dispatch `PublicContentChanged::tagged`.
- Keep `integrations` sources `https://`; analytics/marketing scripts must stay consent-gated.
- Do not run `magna:pages:e2e-user` or `magna:pages:prune-fixtures` on production data.
- Do not edit or hand-write `magna_entries_page*` rows; use the entry API so revisions, redirects and cache purge fire.
- When a block needs special rights set `requiresPermission` on its definition rather than checking in the view.
