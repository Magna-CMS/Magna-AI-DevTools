# Magna SEO plugin (`magna-cms/seo`)

> Verified against Magna core 1.7.6 and Plugin SDK 1.9.0 (2026-12-26), SEO plugin 1.3.1.

Public surface of the first-party **Magna SEO** plugin: titles, descriptions, canonicals, robots, Open Graph / Twitter, JSON-LD, XML sitemaps, `llms.txt`, redirects and 404 log, on-page analysis and a site scan. Read this before making your content plugin SEO-aware, adding checks, or integrating a frontend. Generic plugin mechanics: [`../plugin-runtime-and-distribution.md`](../plugin-runtime-and-distribution.md); extension-point catalogue: [`../../architecture/extension-points.md`](../../architecture/extension-points.md).

Source: https://github.com/Magna-CMS/Magna-SEO (`magna.json`, `src/SeoPlugin.php`, `routes/web.php`, `config/seo.php`, `src/Contracts/*`, `src/Events/SubjectChanged.php`, `src/Registry/SeoSourceRegistry.php`, `src/Redirects/*`, `src/Settings/SeoSettings.php`).

## 1. Manifest facts

| Key | Value |
|---|---|
| name / version | `magna-cms/seo` / `1.3.1` (display "Magna SEO") |
| entry | `Magna\Seo\SeoPlugin` |
| compat | `magna: ^1.0`, `php: ^8.3` |
| provides | `apiRoutes: true`, `adminNavigation: true` |
| uninstall tables | `seo_not_found_log`, `seo_redirects`, `seo_scan_issues`, `seo_scans`, `magna_seo_meta` |

### Permissions

| Key | Gates (as found in code) |
|---|---|
| `seo.meta.edit` | `SeoContentPage` (content SEO list) |
| `seo.settings.manage` | `SeoSettingsPage`, `SeoSetupPage`, settings actions |
| `seo.redirects.manage` | `SeoRedirectResource`, `SeoNotFoundResource` |
| `seo.scans.run` | `SeoDashboardPage`, `SeoHealthPage` (run a scan) |
| `seo.integrations.manage` | declared in the manifest |

## 2. SDK contracts implemented

`SeoPlugin extends Plugin implements DecoratesDeliveryResponse, ExtendsEntryForm, ExtendsEntryTable, RegistersAdminResources, RegistersCommands, RegistersSettingsPages`.

| Contract | Contribution |
|---|---|
| `ExtendsEntryForm::entryFormExtensions(string $contentType)` | Appends the per-entry SEO panel (Livewire component `magna-seo-panel`, `SeoPanel`) to every content type form |
| `ExtendsEntryTable::entryTableColumns / entryTableFilters` | SEO and readability traffic-light columns/filters in entry lists |
| `DecoratesDeliveryResponse::decorateDeliveryEntry(string $contentType, string $entryId, array &$payload)` | Adds `$payload['seo']` to delivery API entries (section 3.5) |
| `RegistersSettingsPages::settingsPages()` | `SeoDashboardPage`, `SeoContentPage`, `SeoSettingsPage`, `SeoHealthPage`, `SeoSetupPage` |
| `RegistersAdminResources::adminResources()` | `SeoRedirectResource`, `SeoNotFoundResource` |
| `RegistersCommands::commands()` | eight `seo:*` commands (section 5) |

Core wiring done in `boot()`: web routes loaded into the `web` group (win over a renderer's catch-all); `HandleSeoRedirects` pushed as **global** HTTP middleware unless config `seo.not_found.enabled === false`; listeners on core entry events: `EntryCreated/Updated/Deleted/Published/Unpublished` -> `PurgeGeneratedFiles`; the same except `EntryCreated` -> `PingIndexNow`; `WarnOnWeakPublish` on `EntryPublished`; `SeoMeta` saved/deleted and `SettingsSaved` for group `seo` purge generated files and fire core `PublicContentChanged::all('magna-cms/seo')` (when that class exists) so a page-caching renderer can flush; a queued weekly site scan scheduled from `seo.scan.schedule`.

## 3. What SEO provides to other plugins and themes

### 3.1 Register a content source (the main integration)

Implement `Magna\Seo\Contracts\SeoSubjectSource` and register it in the singleton `Magna\Seo\Registry\SeoSourceRegistry` from your plugin's `boot()`. Zero edits to SEO are needed; SEO is capability-detected, so guard on `class_exists`.

```php
interface SeoSubjectSource {
    public function handle(): string;                       // unique, URL-safe; also the sitemap child name
    public function label(): string;
    public function resolve(string $id): ?SeoSubject;       // null when missing or not publicly renderable
    public function chunk(callable $callback, int $size = 500): void; // MUST chunk the query
    public function modelClass(): ?string;                  // class-string<Model> or null
}
```

Registry rules (`SeoSourceRegistry::register`): handle must be non-empty, match `^[a-z0-9]+(-[a-z0-9]+)*$`, and **must not end in `-<digits>`** (that suffix is the sitemap page number); duplicate handles throw `InvalidArgumentException`. Resolution (`resolve`, `resolvePath`) is fail-safe and returns null on a throwing source.

Safe registration pattern (as used by the docs plugin; works whatever the boot order):

```php
if (class_exists(\Magna\Seo\Registry\SeoSourceRegistry::class)) {
    $register = static function (\Magna\Seo\Registry\SeoSourceRegistry $r) use ($app): void {
        if (! $r->has('docs')) { $r->register($app->make(MySource::class)); }
    };
    $app->resolved(\Magna\Seo\Registry\SeoSourceRegistry::class)
        ? $register($app->make(\Magna\Seo\Registry\SeoSourceRegistry::class))
        : $app->afterResolving(\Magna\Seo\Registry\SeoSourceRegistry::class, $register);
}
```

Optional companions on the same class:

| Interface | Method | Purpose |
|---|---|---|
| `Magna\Seo\Contracts\ResolvesSubjectsByPath` | `subjectForPath(string $path, int $page = 1): ?SeoSubject` | A renderer that draws your URL asks the registry who owns the path (`resolvePath`); path is site-relative with leading slash, locale prefix included, no query string |
| `Magna\Seo\Contracts\ProvidesFeeds` | `feeds(): list<array{title:string,url:string}>` | Absolute RSS/Atom URLs listed in llms.txt under your section |

`Magna\Seo\Subjects\SeoSubject` (final readonly) constructor: `key, SubjectType type, url, title, locale, bool indexable, DateTimeImmutable updatedAt, plainText = '', ?excerpt = null, ?publishedAt = null, alternates = [], images = [], breadcrumbs = [], ?SeoAuthor author = null, raw = [], ?modelId = null`. `SubjectType` cases: `Article`, `Page`, `Doc`, `Term`, `Author`, `Archive`, `Home`. `alternates` is `locale => absolute URL`; the first entry is taken as `x-default`. `raw['meta_title']` carries a source-supplied title.

### 3.2 `SubjectChanged` event

`Magna\Seo\Events\SubjectChanged` (final readonly): `__construct(public string $url, public string $source = '')`. Content that does not live in core entries (blog posts, docs) dispatches it when a subject goes live, changes while live, or disappears. Listeners: `PingIndexNow` (buffers the URL when IndexNow auto-submit is on) and `PurgeGeneratedFiles` (drops cached sitemaps and llms.txt). Guard the dispatch on SEO being installed (`class_exists(SubjectChanged::class)`). `$url` must be absolute.

### 3.3 Extension interfaces

| Interface | Method |
|---|---|
| `Magna\Seo\Contracts\ScanCheck` | `run(array $subjects): array` (site scan; `ScanIssue`s) |
| `Magna\Seo\Contracts\AnalysisCheck` | `analyse(AnalysisInput $input): AnalysisResult` (on-page analysis) |
| `Magna\Seo\Contracts\SchemaNodeFactory` | `make(SchemaContext $context): list<array<string,mixed>>` (schema.org nodes) |

Current limitation (verified in `SeoPlugin::register`): the check lists (`ContentAnalyser`, `SiteScanner`) and `SchemaGraphBuilder` factory list are constructed inside container closures with fixed arrays. There is no registration API for third-party checks or schema factories; adding one means changing SEO. Built-in schema factories: WebSite, Identity (Organization/Person), WebPage, Article, Blog, Breadcrumb, Image, Faq, HowTo, SoftwareApplication.

### 3.4 Head rendering for renderers/themes

`Magna\Seo\Head\SeoHeadRenderer::head(SeoSubject $subject, ?SeoMeta $override = null): HeadPayload` and `::render(...): string` resolve and print the `<head>` tags (title, description, canonical, robots, hreflang, Open Graph, Twitter, JSON-LD). `MetaResolver` and `SchemaGraphBuilder` are container-bound. Per-entity overrides live in `Magna\Seo\Models\SeoMeta` (`magna_seo_meta`, polymorphic via `seoable_type` + `seoable_id`, unique pair; `seoable_*` are not mass-assignable, set them through `SeoMetaRepository`). Title/description templates use tokens such as `%%title%%`, `%%sep%%`, `%%sitename%%`, `%%excerpt%%`.

### 3.5 Delivery API decoration

For entry payloads SEO sets `$payload['seo']` = `HeadPayload::toArray()` plus `head_html` (pre-rendered head tags). The mapper looks up the first present field from `config('seo.entry.*_fields')` (title/excerpt/body/image) and builds the URL from `seo.entry.url_patterns` (tokens `{type} {slug} {id} {locale} {year} {month} {day}`; default `'*' => '/{type}/{slug}'`). A content type with no pattern has no public URL and is treated as non-indexable. The delivery `seo` object does **not** apply per-entry overrides saved in the SEO panel (`SeoMeta`); only settings, type defaults and entry fields.

### 3.6 Blade / blocks / content types

No Blade components, blocks, dynamic tags or content types are registered. SEO's views (namespace `seo`) are admin-only.

## 4. Settings

`Magna\Seo\Settings\SeoSettings`, group `seo`, edited at `seo-settings` (`seo.settings.manage`). Key fields (full list via `render-table settings --origin=plugin:seo`):

| Field | Type | Default | Secret | Note |
|---|---|---|---|---|
| `site_name` | string | `''` | no | `%%sitename%%` token; falls back to CMS name |
| `title_separator` | string | `-` | no | `%%sep%%` |
| `default_title_template` | string | `%%title%% %%sep%% %%sitename%%` | no | |
| `default_description_template` | string | `%%excerpt%%` | no | |
| `type_defaults` | array | `[]` | no | per content type overrides |
| `knowledge_graph_type` | string | `organization` | no | `organization` or `person` |
| `organization_name`, `organization_logo`, `person_name`, `social_profiles`, `website_alternate_name`, `search_url_template` | mixed | empty | no | schema identity; logo is a media ULID; search template uses `{search_term_string}` |
| `twitter_site`, `twitter_card_type`, `default_og_image`, `site_icon`, `theme_color` | string | empty | no | |
| `noindex_non_production` | bool | `true` | no | noindex on non-production environments |
| `llms_txt_enabled` / `llms_txt_summary` / `llms_full_enabled` | bool/string/bool | `true` / `''` / `false` | no | `/llms.txt`, `/llms-full.txt` |
| `allow_ai_training`, `allow_ai_search`, `allow_ai_user_fetch` | bool | `true` | no | drive per-crawler `Disallow` blocks in robots.txt |
| `indexnow_key` | string | `''` | no | public by design (hosted at `/{key}.txt`) |
| `indexnow_auto_submit` | bool | `false` | no | |
| `search_console_site`, `search_console_client_id` | string | `''` | no | |
| `search_console_client_secret` | string | | **yes** | |
| `search_console_refresh_token` | string | | **yes** | |
| `bing_webmaster_api_key` | string | | **yes** | encrypted at rest |
| `crux_api_key` | string | | **yes** | Core Web Vitals field data (optional) |
| `setup_completed` | bool | `false` | no | setup wizard state |
| `google_/bing_/pinterest_/yandex_site_verification` | string | `''` | no | verification meta tokens |

Config (`config/seo.php`, merged under `seo`): `entry.*` field maps and `url_patterns`, `description_length` (155), `sitemap.cache_ttl` (3600) and `sitemap.max_urls` (5000), `scan.thin_content_words`, `scan.schedule` (cron, default `0 3 * * 0`; null/empty disables), `scan.page_weight.*`, `llms.cache_ttl`, `llms.full_max_characters`, `robots.static_path`, `redirects.max_hops` (5), `not_found.{enabled,sample_rate,max_rows,ignore_prefixes}`, `indexnow.{endpoint,batch_delay,batch_window}`.

Outbound calls (only when configured): IndexNow endpoint (default `https://api.indexnow.org/indexnow`), Bing Webmaster submit, Google Search Console OAuth/API, Chrome UX Report. Never put these keys in config files or logs.

## 5. CLI commands and schedule

| Command | Arguments | Options | Description |
|---|---|---|---|
| `seo:analyse` | `[source] [id]` | `--keyword=` `--all` | On-page analysis against a focus keyword; `--all` scores every page of every source and stores results |
| `seo:bing` | | | Submit indexable URLs to Bing Webmaster Tools |
| `seo:import` | `file` | `--type=` `--apply` | Import SEO meta from a WordPress WXR export (Yoast, Rank Math, AIOSEO, SEOPress); report-only without `--apply` |
| `seo:indexnow` | | | Submit all indexable URLs to IndexNow |
| `seo:redirects` | `action file` | | `action` is `import` or `export` (CSV) |
| `seo:robots` | | `--restore` | Move static `robots.txt`/`favicon.ico` in `public/` aside so SEO serves them, or restore |
| `seo:scan` | | `--strict` `--queue` | Static site scan over all registered sources; `--strict` exits non-zero on any issue |
| `seo:scorecard` | | | Check technical-SEO invariants |

Jobs: `RunSiteScanJob` (default queue, 1 try, 900 s timeout), `FlushIndexNowQueueJob` (2 tries). Scheduled: `RunSiteScanJob` named `seo:scan`, `withoutOverlapping`, cron from `seo.scan.schedule` (needs a queue worker).

## 6. HTTP routes (public, web group, no auth)

| Method | URI | Name | Notes |
|---|---|---|---|
| GET | `/robots.txt` | `seo.robots` | Dynamic; includes `Sitemap:` line and AI-crawler blocks from settings; a static file in `public/` shadows it |
| GET | `/sitemap.xml` | `seo.sitemap.index` | Index of per-source children; cached (`sitemap.cache_ttl`) |
| GET | `/sitemap-{source}.xml`, `/sitemap-{source}-{page}.xml` | `seo.sitemap.child`, `seo.sitemap.child.page` | `source` = registry handle (`[a-z0-9-]+`), `page` digits |
| GET | `/llms.txt`, `/llms-full.txt` | `seo.llms.index`, `seo.llms.full` | Markdown map; gated by settings |
| GET | `/favicon.ico`, `/apple-touch-icon.png` | `seo.favicon`, `seo.apple-touch-icon` | Redirect to the site icon, 404 if unset |
| GET | `/seo/redirect-hint?path=` | `seo.redirect.hint` | Rate-limited. For headless frontends. 422 if `path` missing; 404 `{"redirect":null}` if no rule; else `{"redirect":{"to":...,"status":...}}`. Does not count hits |
| GET | `/{key}.txt` | `seo.indexnow.key` | Key must match `[0-9a-f]{8,128}` and equal the configured key (constant-time compare) else 404 |

There is no SEO REST API and no `routes/api.php` (although the manifest sets `provides.apiRoutes`). Redirect behaviour: `HandleSeoRedirects` is global middleware that acts only on 404s (and `NotFoundHttpException`) of cacheable methods; a matching rule returns `redirect()->away(target, status)`, a 410 rule returns an empty 410, otherwise the 404 is logged (sampled, capped, evicted by least-recent). Rules are `exact` or `regex` (capture groups `$1..` substituted into the target), chains collapse up to `redirects.max_hops`, and a target is accepted only if it is a `/path` (not `//`) or an `http(s)` URL.

## 7. Admin

Navigation group "SEO": pages `seo-dashboard`, `seo-content`, `seo-settings`, `seo-health`, `seo-setup`; resources `seo-redirects` (`SeoRedirectResource`, manage page), `seo-not-founds` (`SeoNotFoundResource`, list). Redirect rule fields: `source_path`, `match_type`, `target`, `status_code`, `preserve_query`, `is_active`, `notes`.

## 8. Database tables

`magna_seo_meta`, `seo_scans`, `seo_scan_issues`, `seo_redirects` (indexed by `source_hash`, `is_active`+`match_type`), `seo_not_found_log` (unique `path_hash`). `seo_scans` also stores `score` and `check_stats`.

## 9. Extending correctly

- Make content SEO-visible by registering one `SeoSubjectSource` (3.1) and dispatching `SubjectChanged` (3.2). Do not write to SEO tables directly, and do not depend hard on SEO.
- Choose a source `handle` once: it is a public sitemap file name.
- Return `null` from `resolve()` for anything not publicly visible; set `indexable` false for noindex content.
- A headless frontend should read `payload.seo.head_html` / fields and call `/seo/redirect-hint` before rendering a 404.

## Rules for agents

- Never add a Composer/manifest dependency on `magna-cms/seo`; use `class_exists` guards and the registry.
- Register handles lowercase, dash-separated, never ending in `-<number>`; never register the same handle twice without a `has()` check.
- `chunk()` must stream in batches; never load the whole content set.
- Dispatch `SubjectChanged` with an absolute URL, only when SEO exists; do not edit sitemap or llms output by hand.
- Keep a literal path segment before any capture group in a redirect target.
- Keep `seo_redirects` targets to `/path` or `https://` URLs; never store `javascript:` or `data:` targets.
- Treat `search_console_*`, `bing_webmaster_api_key`, `crux_api_key` as secrets: never print, log, commit or document real values.
- Do not assume you can add scan/analysis checks or schema factories from another plugin: there is no registration API.
- Re-run `seo:scorecard` and `seo:scan` after changing URL patterns, handles or settings that affect output.
