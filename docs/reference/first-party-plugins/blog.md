# Magna Blog (`magna-cms/blog`)

> Verified against Magna core 1.7.6 and Plugin SDK 1.9.0 (2026-12-26), Blog plugin 1.7.3.

Blog authoring (posts, nested categories, tags, series, comments, reactions, revisions, scheduling), a token-protected delivery API for headless frontends, and — when [Magna Pages](pages.md) is installed — public post/archive pages. Namespace `MagnaCms\Blog` (note: not `Magna\`). Full user docs ship in the plugin's `docs/01..12-*.md` and README; this file is the integration surface only.

Source: https://github.com/Magna-CMS/Blog (`src/BlogPlugin.php`, `routes/api.php`, `routes/web.php`, `config/blog.php`, `src/Settings/BlogSettings.php`, `src/Observers/PostObserver.php`, `src/Webhooks/BlogWebhookDispatcher.php`, `src/Support/*`, `src/Frontend/*`, `src/Blocks/*`). Related: [content-and-delivery.md](../content-and-delivery.md), [blocks-builder-themes.md](../blocks-builder-themes.md), [platform-services.md](../platform-services.md).

## 1. Manifest facts

| Key | Value |
|---|---|
| name / version | `magna-cms/blog` / `1.7.3`, license MIT |
| compat | `magna >=1.6.2 <2.0`, `php ^8.3` |
| entry | `MagnaCms\Blog\BlogPlugin` |
| provides | `apiRoutes: true`, `adminNavigation: true` |
| uninstall tables | `blog_reactions, blog_comments, blog_post_meta, blog_post_tag, blog_post_author, blog_posts, blog_series, blog_tags, blog_categories`; no content types |

| Permission | Meaning |
|---|---|
| `blog.posts.view` / `.create` / `.edit` / `.delete` / `.publish` / `.restore` | per-action post rights; own-post rule applies via `PostPolicy` → `PostAccess` |
| `blog.posts.edit-others` | lifts the ownership restriction (edit others' posts) |
| `blog.categories.manage`, `blog.tags.manage`, `blog.series.manage` | taxonomy resources |
| `blog.comments.manage` | comment moderation |
| `blog.settings.manage` | Blog settings page |

## 2. SDK contracts implemented

| Contract | Contribution |
|---|---|
| `RegistersAdminResources` | `PostResource, CategoryResource, TagResource, SeriesResource, CommentResource` |
| `RegistersSettingsPages` | `BlogSettingsPage` |
| `RegistersCommands` | six `blog:*` commands (§5) |
| `RegistersBlocks` | blocks `blog-posts`, `blog-faq` |
| `RegistersDataSources` | `PostsSource` ×2 (handles `blog.posts`, `blog.featured`) |
| `ProvidesFrontendPages` | `[...ArchiveFrontendPages::make(), PostFrontendPage::make()]`; inert without Pages |
| `RegistersWebhookEvents` | `blog.post.published`, `blog.post.updated`, `blog.post.deleted` |
| `RegistersCaptchaSurfaces` | `CaptchaSurface(key: 'blog.comments', label: 'Blog comment form', group: 'Blog', keypair: CaptchaKeypair::Portal, defaultEnabled: false)` |
| `RegistersSiteKitSections` | `blog:posts` (`RemovablePostsSection` when `RemovesSiteKitRows` exists, else `PostsSection`) |
| `HandlesPersonalData` | `exportPersonalData(Authenticatable)` / `erasePersonalData(Authenticatable)` via `PersonalDataService` (authors and commenters) |

`register()`: merges `config/blog.php` as `blog`; singletons `MetaRegistry`, `EditorJsSanitizer`, `SpamCheck` (Honeypot, or Akismet-wrapping-honeypot per `blog.comments.spam_driver`). `boot()`: views `blog::` plus block views on the shared `magna::` namespace from `resources/block-views` only; translation namespace `blog::` from `lang/` (en, hi, kn, ml, ta); Filament assets `blog-editor` (JS/CSS) and `blog-admin-nav`; observers (`PostObserver`, `PostPublicationObserver`, `CategoryObserver`, `CommentObserver`, `TagObserver`); `Gate::policy(Post::class, PostPolicy::class)`; `PostSeoMeta::registerSource($app)` (no-op without the SEO plugin); in `booted()` registers `BlogPostsBlockResolver` and `FaqBlockResolver` with `BlockDataResolver` and schedules commands (§5).

## 3. Extension points provided

| Point | Detail |
|---|---|
| Block `blog-posts` (category `blog`) | fields `heading` text, `feed` select (`latest`/`featured`, default `latest`), `limit` number (default 6, capped at 50), `pagination` select (`none`/`pages`); with `pages`, `?page=N` (≤100) and core `magna-pagination` |
| Block `blog-faq` ("Styled FAQ") | `items` repeater (`question`, `answer`), `template` select (from `BlockSchema::FAQ_TEMPLATES`), `open_first`, `schema` (FAQ structured data yes/no) |
| Data sources | `blog.posts` ("Blog — latest posts"), `blog.featured`; implement `fetch`, `fetchPage`, `cacheTags` (tag `blog:posts`), `nextChangeAt`; usable in the Pages Loop block |
| Frontend page names | `blog.archive`, `blog.archive.category`, `blog.archive.tag`, `blog.archive.author`, `blog.post` (path = permalink pattern, default `/blog/{slug}`; tokens `{slug}` required, `{year}`, `{month}`, `{day}`, `{category}`) |
| `MetaRegistry` (container singleton) | `define(string $key, string $label, MetaType $type = MetaType::String, bool $public = false)`; `all()`, `has()`, `get()`, `publicKeys()`. Other plugins resolve it to declare custom post meta; last definition wins; only `public` keys (also via setting `public_meta`) appear in the API |
| Editor.js tools (JS) | `window.magnaBlog.registerTool('name', { class, inlineToolbar })` before an editor mounts; allowlists (block types, templates, languages) live in PHP (`Editor\BlockSchema`) and are shared by `EditorJsSanitizer` and `BlockRenderer`. Checklist: plugin `docs/07-blog-adding-a-block.md` |
| Config | `blog.editor.tools` (tool order), `blog.reactions.types` (empty disables reactions, endpoint 404s) |
| Webhooks | payload keys `post_id, slug, status, title` for published/updated; `post_id, slug` for deleted (the dispatcher adds `event`, `timestamp`). Autosaves fire nothing |
| Events fired | `PublicUrlsMoved::dispatch($moves, 'magna-cms/blog')` (permalink pattern change; feeds Pages redirects), `SubjectChanged(url, 'magna-cms/blog')` (SEO) |
| Cache events | `PurgePublicBlogCache` dispatches `Magna\Frontend\Events\PublicContentChanged::tagged([...], 'magna-cms/blog')` with tags `blog:post:{id}` and `blog:posts` (`PostsSource::CACHE_TAG`); Pages purges its guest cache on it. Plugins that render blog data should tag their cached output with the same tags |
| Captcha surface | key `blog.comments` (constant `CommentSubmissionHandler::CAPTCHA_SURFACE`); enforced on the Web channel via core's `Captcha` rule when a captcha plugin enables it |
| Feed | `GET /blog/feed.xml` (RSS) |
| Theme CSS hooks | `<article>` inside `.magna-frontend-page--content`; `.post-title .post-meta .featured .post-body .post-nav`; comments `section.post-comments#comments` and `form.post-comments__form` (full class list in plugin README) |

## 4. Settings

Class `MagnaCms\Blog\Settings\BlogSettings`, group `blog` (edited at Blog → Settings, permission `blog.settings.manage`). No secret fields; the Akismet key is env-only (`AKISMET_KEY`, config `blog.comments.akismet.key`).

(Table below is generated; rerun `php bin/render-table.php <inventory.json> settings --origin=plugin:blog`.)

| Field | Type | Default | Note |
|---|---|---|---|
| `default_status` | string | `'draft'` | |
| `default_author_id` | ?string | null | |
| `posts_per_page` | int | 15 | |
| `default_locale` | string | `'en'` | default language for new posts |
| `enable_scheduling` | bool | true | |
| `enable_revisions` | bool | true | |
| `max_revisions` | int | 20 | |
| `auto_generate_slug` | bool | true | |
| `allow_manual_slug` | bool | true | |
| `permalink_pattern` | string | `'/blog/{slug}'` | change triggers redirects via `PublicUrlsMoved` |
| `front_title` | string | `'Blog'` | |
| `front_description` | ?string | null | |
| `front_layout` | string | `'list'` | `list` or `magazine` |
| `autosave_interval` | int | 5 | |
| `custom_fonts` | array | `[]` | uploaded fonts for the editor |
| `public_meta` | array | `[]` | meta keys exposed by the API (custom fields private by default) |
| `default_category_id` | ?int | null | |
| `allow_empty_excerpt` | bool | true | |
| `generate_reading_time` | bool | true | |
| `enable_comments` | bool | true | |
| `require_login_to_comment` | bool | false | "login" = Magna panel account |
| `comment_moderation` | string | `'pending'` | `pending` or `auto` |
| `comments_close_after_days` | int | 0 | 0 = never |

Env/config (`config/blog.php`): `BLOG_COMMENT_HONEYPOT`, `BLOG_COMMENT_MIN_SECONDS`, `BLOG_COMMENT_SPAM_DRIVER` (`honeypot`|`akismet`), `AKISMET_KEY`, `AKISMET_SITE`, `BLOG_DEFAULT_LOCALE`.

## 5. CLI and schedule

| Command | Args/options | Purpose |
|---|---|---|
| `blog:export` | `--out=` | export posts, taxonomies, meta to a JSON bundle (default `storage/app/blog-export.json`) |
| `blog:import` | `file` | import a bundle (idempotent, matched by slug) |
| `blog:import-wxr` | `file` | import WordPress WXR |
| `blog:reindex` | — | rebuild `search_text` for all posts |
| `blog:publish-scheduled` | — | publish due scheduled posts; scheduled `everyMinute()->withoutOverlapping()` |
| `blog:flush-views` | — | persist cache-buffered view counts; scheduled `everyFiveMinutes()->withoutOverlapping()` |

Requires the Laravel scheduler running.

## 6. HTTP routes

Delivery API: prefix `/api/v1/blog`, middleware `magna.api` (API token; no scope is required by the routes, use a delivery token; per-token limit). Only published, public posts.

| Method | URI | Name | Extra middleware |
|---|---|---|---|
| GET | `/api/v1/blog/posts` | `blog.posts.index` | — |
| GET | `/api/v1/blog/posts/{slug}` | `blog.posts.show` | — |
| GET | `/api/v1/blog/categories` | `blog.categories.index` | — |
| GET | `/api/v1/blog/tags` | `blog.tags.index` | — |
| GET | `/api/v1/blog/posts/{slug}/comments` | `blog.comments.index` | — |
| GET | `/api/v1/blog/posts/{slug}/comments/stamp` | `blog.comments.stamp` | rate-limited |
| POST | `/api/v1/blog/posts/{slug}/comments` | `blog.comments.store` | rate-limited |
| POST | `/api/v1/blog/posts/{slug}/reactions` | `blog.reactions.store` | rate-limited |

`GET posts` query params (`PostIndexRequest`): `search` (≤120), `category`, `tag`, `series`, `locale`, `author`, `year` (1970–2100; required with `month`), `month` (1–12), `featured` (bool), `sort` ∈ `-published_at` (default), `published_at`, `title`, `-title`, `-views`, `views`; `per_page` 1–100. Comment POST body: `body` (≤5000), `parent_id`, `_ts` (signed stamp from the `stamp` route; send it), honeypot field (default `website`), `author_name` + `author_email` (required for guests). Reaction POST toggles a type from `blog.reactions.types`; visitors are fingerprinted (non-reversible).

Web routes: `POST /_blog/comments/{post}` (`blog.public-comments.store`, web group, rate-limited, `{post}` numeric), `GET /_blog/comments/{post}/sign-in` (`blog.public-comments.sign-in`), `GET /blog/feed.xml` (`blog.feed`, public). Authenticated editor helpers (`web` + `auth`, then `blog.posts.create` or `.edit` check): `GET /blog/editor/link-preview`, `GET /blog/editor/rss` (both via SSRF-guarded `SafeHttpFetcher`), `POST /blog/editor/attaches` (file ≤10 MB, via `MediaIngestor`), `GET /blog/editor/preview/{post}` (`can('view', $post)`). Public pages (`blog.post`, archives) exist only through Pages.

## 7. Admin pages / resources

| Kind | Class | Slug |
|---|---|---|
| page | `MagnaCms\Blog\Filament\Pages\BlogSettingsPage` | `blog-settings` |
| resource | `PostResource` (full-screen Editor.js builder; list/create/edit) | `posts` |
| resource | `CategoryResource`, `TagResource`, `SeriesResource`, `CommentResource` (manage pages) | `categories`, `tags`, `series`, `comments` |

## 8. Database

Tables: `blog_categories`, `blog_tags`, `blog_posts` (title, unique slug, excerpt, `content` json Editor.js doc, featured image, category, `status` default `draft`, `visibility` default `public`, hashed `password`, `published_at`, plus later columns: `allow_comments`, `search_text`, featured/views, review note, `locale`, generated excerpt), `blog_post_tag`, `blog_comments`, `blog_post_meta`, `blog_reactions`, `blog_series`, `blog_post_author` (co-authors). A migration seeds the default "Uncategorised" category. Enums: `PostStatus`, `PostVisibility`, `CommentStatus`, `MetaType`.

## Rules for agents

- Use the `MagnaCms\Blog` namespace, not `Magna\`, when referencing Blog classes.
- Add blocks to the editor via `window.magnaBlog.registerTool` plus the PHP allowlists in `BlockSchema`; never emit editor HTML that bypasses `EditorJsSanitizer`.
- Declare custom post meta through the `MetaRegistry` singleton; keep it private unless it must be public in the API.
- Never expose drafts, scheduled, private or password posts in new endpoints; reuse `PublicPostLookup`/`PostsSource` rules.
- Do not call `blog:*` jobs by hand in production workflows that need the scheduler; ensure `schedule:run` is active.
- New outbound fetches must go through `SafeHttpFetcher`/`UrlGuard`; never `Http::get` a user-supplied URL.
- Subscribe to `blog.post.*` through core webhooks; do not add events with names outside `webhookEvents()`.
- New public write endpoints must be throttled and carry the signed stamp + honeypot; keep the captcha surface `blog.comments` working.
- Changing slug/date/category/locale of published posts must keep emitting `PublicUrlsMoved` so redirects are created.
- Never rename `blog_*` tables without updating `magna.json` uninstall list.
