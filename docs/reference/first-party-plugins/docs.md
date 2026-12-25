# Magna Docs plugin (`magna-cms/docs`)

> Written against Magna core 1.7.x (SDK 1.9.x).

Public surface of the first-party **Magna Docs** plugin: hierarchical documentation pages grouped in collections, a server-rendered reader at `/docs`, a JSON delivery API, translations, and portable export/import/sync. Read this before integrating with, extending, or scripting against the docs plugin. For generic plugin mechanics see [`../plugin-runtime-and-distribution.md`](../plugin-runtime-and-distribution.md) and [`../../architecture/extension-points.md`](../../architecture/extension-points.md).

Source of truth: `plugins-dev/magna/docs/` (`magna.json`, `src/DocsPlugin.php`, `routes/api.php`, `routes/web.php`, `src/Transfer/*`, `src/Commands/*`), plus core `src/Magna/Plugins/PluginRouteRegistrar.php` and `src/Magna/Auth/Http/Middleware/MagnaApiMiddleware.php`.

## 1. Manifest facts

| Key | Value |
|---|---|
| name | `magna-cms/docs` (route slug `docs`) |
| displayName / version | Magna Docs / `1.3.4` |
| entry | `Magna\Docs\DocsPlugin` (extends `Magna\Plugins\Plugin`) |
| compat | `magna: ^1.0`, `php: ^8.3` |
| provides | `apiRoutes: true`, `adminNavigation: true` |
| license | MIT |
| uninstall | drops tables `docs_page_translations`, `docs_collection_translations`, `docs_pages`, `doc_collections`; no content types |

### Permissions

| Key | Meaning (as enforced in code) |
|---|---|
| `docs.pages.view` | See the Pages and Collections admin resources (`canViewAny`). |
| `docs.pages.manage` | Create/edit/delete pages and collections; open the Import/Export page. |

The settings page is gated by the **core** permission `settings.manage`, not by a docs permission.

## 2. SDK contracts implemented

`DocsPlugin implements RegistersAdminResources, RegistersCommands, RegistersDashboardWidgets, RegistersSettingsPages`.

| Contract | Contributes |
|---|---|
| `RegistersAdminResources::adminResources()` | `DocCollectionResource`, `DocPageResource` |
| `RegistersCommands::commands()` | `DocsSyncCommand`, `DocsExportCommand`, `DocsImportCommand` |
| `RegistersDashboardWidgets::dashboardWidgets()` | `DocsStatsWidget` |
| `RegistersSettingsPages::settingsPages()` | `DocsSettingsPage` (must stay first: the "Settings" button in Installed Plugins links to index 0), `DocsTransferPage` |

`boot()` also: loads views as namespace `docs` (`resources/views`), loads `routes/web.php` into the `web` group, registers the translation namespace `docs` (`docs::docs.<key>`, files in `resources/lang/<locale>`), and registers the SEO integration (section 3).

Core mounts `routes/api.php` under `api/v1/docs` with the `api` middleware group. `docs` is the slug taken from the manifest `name`; a slug on core's reserved list is refused.

## 3. What it provides to other plugins and themes

### SEO integration (soft dependency)

When `Magna\Seo\Registry\SeoSourceRegistry` exists and is bound, docs registers `Magna\Docs\Seo\DocsSeoSource` (handle `docs`, label `Docs`) via `afterResolving`. Neither plugin requires the other: all `Magna\Seo\*` names sit behind `class_exists` guards.

`DocsSeoSource implements Magna\Seo\Contracts\SeoSubjectSource`:

| Method | Behaviour |
|---|---|
| `handle()` | `'docs'` |
| `resolve(string $id): ?SeoSubject` | published page by id, else `null` |
| `chunk(callable $callback, int $size = 500): void` | all published pages in id order |
| `modelClass()` | `null` (docs keeps its own meta; there is no SEO meta row) |
| `subjectFor(DocPage $page): SeoSubject` | key `docs:{id}`, `SubjectType::Doc`, url `route('docs.web.show', slug)`, locale `en`, `indexable: true`, hreflang `alternates` (`en` + one `?lang=xx` per translation) |

Result: published docs pages appear in SEO's sitemap index (child `sitemap-docs.xml`), llms.txt and site scan. Additionally `SeoDefaultShareImage` registers a view composer on `docs::layout` that passes `siteShareImage` (SEO's default social image) as fallback share image when SEO's settings class exists.

See [`seo.md`](seo.md) for the receiving side.

### Events / hooks

The plugin fires **no** events of its own and defines no registry other plugins can add to (no event classes or `Registers*` points in `src/`). Eloquent model events (`saved`, `deleted`) on `DocPage`/`DocCollection` flush the tree cache via `DocTree::flush()`; code that writes through the query builder must call `Magna\Docs\Support\DocTree::flush()` itself.

### Blade / blocks / content types

No Blade components, tags, blocks, dynamic tags or content types are registered. Views are overridable only by file (`docs::layout`, `docs::pages.show`, `docs::pages.index`, partials `docs::partials.sidebar`, `docs::partials.sidebar-links`).

### Data model (integration-relevant)

`DocPage` (`docs_pages`, fillable): `collection_id, parent_id, title, slug, excerpt, featured_image, meta_title, meta_description, content, status, order, is_published, published_at, show_featured_image`. `content` is **Markdown**. A page is public when `status = 'published'`.
`DocCollection` (`doc_collections`, fillable): `title, slug, description, icon, color, order, is_public`.
Translations: `DocPageTranslation` (`locale, title, excerpt, meta_title, meta_description, content`), `DocCollectionTranslation` (`locale, title, description`). English is the page row itself; other locales are translation rows. Supported locale list: `Magna\Docs\Support\DocLocales::LABELS`.

Markdown rendering (`MarkdownRenderer::toHtml`): CommonMark core + heading permalinks + tables, `html_input = strip`, `allow_unsafe_links = false`. Raw HTML in content is stripped; the output is rendered unescaped, so do not weaken these options.

## 4. Settings

`Magna\Docs\Settings\DocsSettings`, group `docs`. Edited at admin page `docs-settings` (requires `settings.manage`).

<!-- generated: php bin/render-table.php <inventory.json> settings --origin=plugin:docs -->

| Field | Type | Default | Secret | Note |
|---|---|---|---|---|
| `custom_domain` | string | `''` | no | Custom domain for the docs frontend. Empty = serve at `/docs`. |
| `site_name` | string | `''` | no | Branding name in the docs header; falls back to CMS `site_name`. |
| `logo_path` | string | `''` | no | Public-disk path; falls back to CMS logo. |
| `favicon_path` | string | `''` | no | Falls back to CMS favicon. |
| `og_image_path` | string | `''` | no | Public-disk share image for `og:image` / `twitter:image`. |
| `copyright_text` | string | `''` | no | Footer text; empty = hidden. |
| `show_credit` | bool | `true` | no | Footer "Made with Magna Docs" credit link. |
| `editor_roles` | array | `[]` | no | Role handles intended to create/edit pages. |

No secret fields. Behaviour note (current code): `custom_domain` and `editor_roles` are stored and shown in the settings form, but no code outside the settings page reads them. Page editing is gated by the `docs.pages.*` permissions, not by `editor_roles`; `/docs` is always served at that path. Do not rely on either setting for access control or routing. Export deliberately omits both.

## 5. CLI commands

<!-- generated: render-table commands --origin=plugin:docs -->

| Command | Arguments | Options | Description |
|---|---|---|---|
| `magna:docs:export` | | `--output=` `--collection=` `--no-drafts` `--no-media` `--settings` | Export collections, pages, translations and media to a portable `.zip`. |
| `magna:docs:import` | `archive` | `--conflict=` `--dry-run` `--no-media` `--settings` | Import an archive. |
| `magna:docs:sync` | | `--source=` `--collection=` `--dry-run` | Sync canonical Markdown into the docs site. |

No scheduled tasks are registered by this plugin.

### `magna:docs:sync`

Signature: `magna:docs:sync {--source=} {--collection=sdk} {--dry-run}`. `--source` defaults to `base_path('../magna-plugin-sdk/docs')`. Each immediate subdirectory is a collection, its `*.md` files are pages; top-level `*.md` go to the `--collection` slug. A numeric prefix (`01-name`, `20-file.md`) sets order and is stripped from the slug. Idempotent: pages are matched by slug; existing page order is only overwritten when the filename carries an explicit numeric prefix. New and updated pages are created `status = published`. Slugs are page-global (`docs_pages.slug` is unique), so the same filename in two collections collides.

### `magna:docs:import` / `export`

`--conflict=update|skip|duplicate` (default `update`; invalid value returns failure). `duplicate` imports clashing slugs with a suffix (`intro-2`). Always run `--dry-run` first on a site with content. Settings are applied only with `--settings`. Export `--output=` is the target path; `--collection=` limits collections; `--no-drafts` skips non-published pages.

### Archive format (`Magna\Docs\Transfer\DocsArchive`)

Format id `magna-docs-export`, `VERSION = 1` (readers accept `<= 1`). Zip layout:

| Entry | Content |
|---|---|
| `manifest.json` | `format`, `version`, `exported_at`, `generator`, `source.storage_url_prefix`/`storage_path_prefix`, `options`, `counts`, `checksums` |
| `collections.ndjson` | one collection per line: `slug,title,description,icon,color,order,is_public,translations[]` |
| `pages.ndjson` | one page per line: `slug,title,collection(slug),parent(slug),order,status,is_published,published_at,excerpt,meta_title,meta_description,featured_image,show_featured_image,content,created_at,updated_at,translations[]` |
| `media.ndjson` | one media descriptor per line (`path`, `file`) |
| `settings.json` | optional branding snapshot |
| `media/<sha1>.<ext>` | content-addressed binaries |

Records are keyed by **slug**, never by database id. Limits: `MAX_ENTRIES = 200000`, `MAX_UNCOMPRESSED_BYTES = 4 GiB`, batches of 200.

Import hardening (verified in `ArchiveReader`, `DocsArchive::isSafeEntry`, `SlugRules`, `MediaRestorer`): entry names containing `\`, NUL, `..`, `.` segments, absolute paths or drive letters are rejected; only the five fixed names and `media/[A-Za-z0-9._-]+` are accepted; slugs must match `^[A-Za-z0-9][A-Za-z0-9._-]{0,190}$`; media is never written directly but goes through core `Magna\Media\MediaIngestor` (MIME sniffing, allowlist, SVG sanitising) from a temp name built with `basename()`. A bad entry throws `InvalidArchiveException`. No path traversal was found in this path.

## 6. HTTP routes

### Public web (no auth, web group)

| Method | URI | Name | Notes |
|---|---|---|---|
| GET | `/docs` | `docs.web.index` | Renders the first page of the sidebar tree as the home; empty state if none. |
| GET | `/docs/{slug}` | `docs.web.show` | Published page; `?lang=xx` selects a translation (remembered in cookie `docs_lang`); response carries `Vary: Cookie`. 404 for unknown/unpublished. |
| GET | `/docs/search?q=` | `docs.web.search` | JSON array (max 8) of `{title, slug, excerpt, url}`; empty array when `q` is under 2 characters. |
| GET | `/docs/sitemap.xml` | `docs.web.sitemap` | `application/xml` urlset of published pages. |
| GET | `/docs/asset/{file}` | `docs.web.asset` | Whitelist: `docs.css`, `prism.js`, `prism-tomorrow.css`. |
| POST | `/docs/feedback` | `docs.web.feedback` | Body `slug`, `vote` (`yes`\|`no`). Exempt from CSRF (cacheable pages), `throttle:20,1`. 422 `{ok:false}` for bad vote or non-published slug; 200 `{ok:true,count}`. Counts live in cache keys `docs:feedback:{slug}:{vote}`. |

Rendered pages include JSON-LD `TechArticle`, canonical, and `hreflang` alternates.

### Delivery API (middleware `magna.api`)

Mounted at `/api/v1/docs`. `magna.api` requires a valid bearer token (any scope when no scope argument is given) or an `X-Magna-Key` / `X-Magna-Secret` pair; missing/invalid credentials are rejected with 401, and a per-token rate limit applies. The route-file comment says "left open" but the middleware is applied, so a token is required.

| Method | URI | Name | Response |
|---|---|---|---|
| GET | `/api/v1/docs/tree` | `docs.tree` | `{"data": DocTree::build()}` (collections with nested pages) |
| GET | `/api/v1/docs/pages` | `docs.pages.index` | `{"data":[{id,parent_id,title,slug,excerpt,updated_at}]}` published pages, ordered by `order` |
| GET | `/api/v1/docs/pages/{slug}` | `docs.pages.show` | `{"data":{title,slug,excerpt,content,breadcrumb,updated_at}}`; `content` is raw Markdown, English only; 404 if not published |

Only `status = published` pages are returned; collection `is_public` is **not** checked by these endpoints or by `/docs/{slug}` (it only filters the sidebar tree).

## 7. Admin

| Kind | Class | Slug |
|---|---|---|
| resource | `DocCollectionResource` | `doc-collections` |
| resource | `DocPageResource` | `doc-pages` |
| page | `DocsSettingsPage` | `docs-settings` |
| page | `DocsTransferPage` (export/import UI; runs inline, not queued) | `docs-transfer` |
| widget | `DocsStatsWidget` (dashboard) | n/a |

Navigation group: "Magna Docs".

## 8. Database tables

`docs_pages`, `doc_collections`, `docs_page_translations`, `docs_collection_translations`. Unique keys: `docs_pages.slug`, `doc_collections.slug`, (`doc_page_id`,`locale`), (`doc_collection_id`,`locale`). Translation rows cascade on parent delete. Caches: `docs:tree:{locale}:{fingerprint}`, `docs:html:{pageId}:{locale}:{updatedTs}` (30 days), `docs:feedback:*`.

## 9. Extending correctly

- Add docs content by writing `DocPage`/`DocCollection` rows (Eloquent, so caches flush) or by producing an archive and running `magna:docs:import --dry-run` then the real import.
- To surface your own content in the SEO sitemap, implement `SeoSubjectSource` and register it with `SeoSourceRegistry` the same way (see [`seo.md`](seo.md)); do not edit docs' source.
- Build an external frontend against `/api/v1/docs/*` with a delivery-scope token; render Markdown yourself with raw HTML disabled.

## Rules for agents

- Treat `content` as untrusted Markdown. Never switch `html_input` away from `strip` or enable unsafe links in `MarkdownRenderer`.
- After any write that bypasses Eloquent (query builder, raw SQL), call `DocTree::flush()`.
- Use slugs as the cross-install key; never export or hard-code database ids.
- Validate every imported or synced slug against `^[A-Za-z0-9][A-Za-z0-9._-]{0,190}$`; never build file paths from archive fields.
- Always `--dry-run` an import first; never import an archive of unknown origin without `--no-media` unless media ingestion is acceptable.
- Do not rely on `editor_roles`, `custom_domain` or collection `is_public` for access control; enforce visibility with `status` and the `docs.pages.*` permissions.
- Keep `DocsSettingsPage` first in `settingsPages()`.
- Do not add a hard dependency on `magna-cms/seo`; keep `class_exists` guards.
- Keep the feedback route CSRF-exempt and throttled; do not store personal data in its cache keys.
- Do not document or call endpoints not listed above; this plugin has no write API.
