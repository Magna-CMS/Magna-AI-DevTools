# HTTP API reference — conventions, Delivery, tokens, core web surface, plugin routes

> Written against Magna core 1.7.x (SDK 1.9.x).

Scope: every HTTP route Magna core registers outside the admin panel (Filament/Livewire internals are not covered), the conventions shared by all `/api/v1` endpoints, the Delivery API, the token endpoints, and a pointer table of first-party plugin routes. The **management API** (`/api/v1/manage/*`) is in [http-api-management.md](http-api-management.md). Credential types and how to create them are in [api-credentials-and-app-connections.md](api-credentials-and-app-connections.md); Delivery query semantics also appear in [content-and-delivery.md](content-and-delivery.md) §6 (this file is the route-level reference).

Source of truth: `src/Magna/Delivery/` (`routes/api.php`, `Controllers/`, `DeliveryQueryBuilder.php`, `CursorPaginator.php`, `ETagService.php`, `ResponseCacheService.php`, `OpenApiGenerator.php`, `OpenApi/`), `src/Magna/Auth/` (`routes/*.php`, `Http/Middleware/`, `Http/Controllers/ApiTokenController.php`, `MagnaToken.php`), `src/Magna/Management/`, `src/Magna/Settings/ApiSettings.php`, `config/cors.php`, `bootstrap/app.php`, per-subsystem `routes/` and service providers.

## 1. Conventions

### Base, groups, auth middleware

| Item | Value |
|---|---|
| Base path | `/api/v1` (Delivery, Auth-token and Management providers each mount their `routes/api.php` under `api/v1` in the `api` group) |
| Plugin API routes | A plugin's `routes/api.php` is mounted at `/api/v1/<plugin-slug>/…` (see [plugin-development/routes-and-api.md](../plugin-development/routes-and-api.md)) |
| Delivery auth | `magna.api:delivery` — delivery-scope bearer token **or** delivery API-key pair |
| Management auth | `magna.api:management` — management-scope bearer token **or** management API-key pair |
| `magna.api` (no scope) | any valid token/key; used by some plugin routes |
| Browser guard | `DenyManagementCrossOriginMiddleware` on every management route (incl. `/tokens`, `/openapi.json`, `/preview-token`) |
| Always JSON | `shouldRenderJsonWhen(request->is('api/*') \|\| expectsJson())` in `bootstrap/app.php` |

Credentials: `Authorization: Bearer <token>` (Sanctum personal access token, class `MagnaToken`) or `X-Magna-Key` + `X-Magna-Secret`. If a bearer token is present it wins; the key pair is tried only when there is NO bearer token and an `X-Magna-Key` header exists. Details, key formats and storage rules: [api-credentials-and-app-connections.md](api-credentials-and-app-connections.md).

Scope rules (identical for tokens and keys): a `management` credential on a delivery route and a `delivery` credential on a management route both answer **403**. Delivery routes do **not** accept management credentials.

### Token abilities

A token created by `POST /tokens` gets Sanctum abilities `[<scope>]` — exactly `delivery` or `management` — plus a `scope` column kept in lockstep. `MagnaApiMiddleware` checks `scope` first and then `$token->can($requiredScope)` as defence in depth. There are no finer-grained token abilities: *what a management token may do is decided by the owning user's permissions* (`Gate::authorize('content.{type}.update')`, etc.), not by the token.

> **Management API-key pairs authenticate no user.** The key middleware only sets the `magna_api_key` request attribute. Routes that call `Gate::authorize(...)` (all of `/manage/*` and `preview-token`) therefore deny a key pair (expected 403); use a management **bearer token** for `/manage/*`. Of the management-guarded routes only `GET /openapi.json` is verified to work with a key pair (`tests/Feature/Delivery/ApiKeyAuthTest.php`). Treat the rest as unverified at runtime.

### Error envelope and status codes

Errors are JSON. Two shapes exist:

```json
{ "message": "Human-readable reason." }
```
```json
{ "errors": { "field": ["Message."] } }
```

| Status | When | Body |
|---|---|---|
| 400 | Delivery: bad filter/sort/cursor/`with`; `SchemaException` anywhere under `api/*`; untrusted Host | `{"message": …}` |
| 401 | Missing/invalid/expired token or key; suspended owner; deleted tokenable | `{"message": …}` (`Missing or invalid API token.`, `API token has expired.`, `Missing API credentials. Provide X-Magna-Key and X-Magna-Secret headers.`, `Invalid or revoked API credentials.`, `This account is suspended.`) |
| 403 | Wrong scope; `Gate::authorize` denied; cross-origin management call; bad preview token | `{"message": …}` (framework default `This action is unauthorized.` for gate denials) |
| 404 | Unknown content type / record (`{Label} not found.`) | `{"message": …}` |
| 409 | Content type handle already exists | `{"message": …}` |
| 422 | Management: entry validation → **`{"errors": {…}}` only** (no `message`); FormRequest-style `$request->validate()` → framework default `{"message": …, "errors": {…}}`; other business-rule 422s → `{"message": …}` | see per-route |
| 429 | Per-credential rate limit exceeded | `{"message":"Too many requests."}` + `Retry-After: <seconds>` |
| 500 | Delivery serialization failure; content-type DDL failure (generic message, detail in server log) | `{"message": …}` |
| 503 | Delivery API disabled (`ApiSettings::api_enabled = false`) or database unreachable (`Retry-After` set) | `{"message": …}` |

### Rate limits

- Enforced in `RespondsToApiClients::rateLimited()` per credential: key `api_token:{id}` or `api_key:{id}`, window 60 s, via `RateLimiter`.
- Limit = the credential's `rate_limit_per_minute`, else defaults `magna.token_rate_limit.delivery` = **1000**, `.management` = **120** (env `MAGNA_TOKEN_RATE_LIMIT_DELIVERY` / `_MANAGEMENT`).
- **No `X-RateLimit-*` headers are emitted.** The only signal is the 429 response with `Retry-After`. Do not write clients that read `X-RateLimit-Remaining`.
- Plugin/web routes use Laravel `throttle:N,1` (per-IP by default); see the tables below. `/health` and `/openapi.json` have no extra throttle.

### Pagination

| API | Style | Parameters | Meta |
|---|---|---|---|
| Delivery lists | **cursor** (keyset) | `per_page`, `cursor`, `sort` | `meta: {next_cursor, has_more, per_page}` |
| Management lists (entries, users, webhook deliveries) | **offset** (Laravel paginator) | `per_page`, `page` | `meta: {current_page, per_page, total, last_page}` |
| Management revisions | offset, **fixed 25** per page, `page` honoured, no `per_page` | | same meta |
| Management folders, webhooks, content-types, tokens | not paginated | | — |

`per_page` default = `ApiSettings::default_per_page` (**25**), hard ceiling `ApiSettings::max_per_page` (**100**). Out-of-range values are **clamped silently** (min 1), never rejected; a non-numeric Delivery `per_page` falls back to the default. Both settings are admin-editable.

Delivery cursor: opaque URL-safe base64. Sorting by `id` encodes the bare entry id; any other sort column encodes `{"s": <value>, "i": <id>}` with `id` as tie-breaker. A malformed cursor → 400 `Invalid or malformed cursor.`. Default order is `id` descending (newest first, ULIDs are time-ordered). Follow `meta.next_cursor` while `meta.has_more` is true; keep the same `sort` and filters across pages.

### Caching headers and conditional requests (Delivery only)

Successful Delivery responses carry:

| Header | Value |
|---|---|
| `ETag` | `"<sha256 of body>"` (quoted) |
| `Cache-Control` | `public, s-maxage=60, stale-while-revalidate=300` |
| `Surrogate-Key` | space-separated tags, e.g. `type:article entry:<id> media:<id> locale:fr` |
| `X-Cache` | `HIT` (served from body cache) or `MISS` |

Send `If-None-Match: <etag>` → **304** with empty body and the `ETag` header when the stored ETag for that exact request still matches (comparison is an exact string match, a single value; weak validators/lists are not parsed). ETag and body-cache keys include the request path, the sorted query string and a hash of the caller's token abilities, so delivery and (ability-different) callers never share entries. Body cache TTL 300 s + 600 s grace copy; invalidated per content type on entry publish/update/delete/unpublish and globally on media create/delete. Preview requests (`preview=1` + token) bypass the body cache. Management responses are not cached or ETagged.

### CORS

- `config/cors.php` covers only `api/v1/content/*`, `api/v1/health`, `api/v1/openapi.json`. Methods `GET, HEAD, OPTIONS`; allowed origins from env `DELIVERY_CORS_ALLOWED_ORIGINS` (comma list, default `*`); allowed request headers `Authorization, Content-Type, Accept, X-Requested-With`; `supports_credentials=false`; preflight `max_age` 3600.
- Exposed response headers: `ETag, Surrogate-Key, X-Cache, Cache-Control, X-Magna-Request-Id`. Note `X-Magna-Key`/`X-Magna-Secret` are **not** in `allowed_headers`, so key pairs cannot be sent from a browser cross-origin: browser clients use a delivery bearer token.
- `/api/v1/manage/*`, `/tokens`, `/preview-token` get no CORS headers and `DenyManagementCrossOriginMiddleware` returns **403** `{"message":"Cross-origin requests are not permitted on the management API."}` when an `Origin` header is present and is not the request's own origin (compared against the request host via `OriginResolver`, not `APP_URL`). Requests without an `Origin` header (server-to-server, curl) pass.
- Plugins may register their own CORS handling on their own routes (e.g. the message-lite plugin's `AllowConfiguredOrigins`); core's guard applies only to the routes above.

## 2. Delivery API

All four content routes live in `src/Magna/Delivery/routes/api.php`. Common preamble (`DeliveryController::beginRequest`): API enabled check (503) → content type exists (404 `Content type '{type}' not found.`) → `If-None-Match` check (304).

### Routes

| Method + URI | Name | Auth | Purpose |
|---|---|---|---|
| `GET /api/v1/health` | `magna.delivery.health` | none | `{"status":"ok"}` liveness probe (no DB access) |
| `GET /api/v1/content/{type}` | `magna.delivery.list` | `magna.api:delivery` | Paginated list of **published** entries |
| `GET /api/v1/content/{type}/{id}` | `magna.delivery.single` | `magna.api:delivery` | One entry by ULID or slug |
| `POST /api/v1/content/{type}/{id}/preview-token` | `magna.delivery.preview-token` | `magna.api:management` + cross-origin guard; `Gate content.{type}.view` | Mint a draft-preview token |
| `GET /api/v1/openapi.json` | `magna.delivery.openapi` | `magna.api:management` + cross-origin guard (no Gate) | OpenAPI 3.1 document |

### `GET /content/{type}` — query parameters

| Param | Behaviour |
|---|---|
| `filter[field]=v` / `filter[field][op]=v` | ops `eq neq lt lte gt gte like in nin`. Allowed columns: `id status locale published_at author_id created_at updated_at` + the type's non-encrypted column fields; anything else → 400 `Unknown or disallowed filter column: 'x'.`. Bad op → 400 listing permitted ops. `in`/`nin` take arrays (`filter[id][in][]=a&filter[id][in][]=b`). `like` = literal contains (`\ % _` stripped, ≤256 chars, string only). Note `status` is allowed but the base query already forces `published`. |
| `sort=field` / `sort=-field` | allowed: `id published_at created_at updated_at` + column fields; else 400 `Invalid sort column: 'x'.` Default `id` desc |
| `per_page`, `cursor` | see Pagination |
| `fields=a,b` | restricts column and relation fields; base keys `id type status locale published_at created_at updated_at` always present |
| `with=rel1,rel2` | loads relation fields as `[{id,type,status}]`; unknown/non-relation handle → 400 `Unknown relation field: 'x'.` (the parameter is `with`, not `include`) |
| `locale=xx` | localizable types only; chain requested → `LocalizationSettings::fallback_locale` → `GeneralSettings::default_locale` → `''`; first locale with ≥1 matching row wins |
| `resolve=1` | runs `blocks` fields through the block resolver, attaching `_resolved` (`BlocksDocumentResolution`) |

Response `200`:

```json
{
  "data": [ { "id": "01j…", "type": "article", "status": "published", "locale": "en",
              "published_at": "…", "created_at": "…", "updated_at": "…", "title": "Hello" } ],
  "meta": { "next_cursor": "…", "has_more": true, "per_page": 25 },
  "included": {}
}
```

Payload rules (`EntryTransformer`): encrypted fields are **omitted**; media fields expand to `{id,url,alt,title,width,height,mime_type,srcset}` (missing → `null`/dropped); `blocks` values lose `_`-prefixed reserved keys; enabled plugins implementing `DecoratesDeliveryResponse` may add keys. `included` is always `{}`.

### `GET /content/{type}/{id}`

- `{id}` matching `^[0-9A-Z]{26}$` (case-insensitive) is a ULID (lower-cased for lookup); otherwise it is a slug **if** the type has a field handled `slug`, else 404 `Entry not found.`.
- Query: `fields`, `with`, `locale`, `resolve` as above; filters/sort/pagination are ignored.
- Returns `{"data": {...}}` for a published entry; 404 `Entry not found.` otherwise (also for drafts).
- **Preview:** `?preview=1&preview_token=<token>` additionally allows `draft` entries. Both must be present; with `preview=1` and no token the request behaves as a normal public request. A token that is invalid, expired, or minted for a different entry/type → **403** `Invalid or expired preview token.` (the entry is looked up first, so an unknown id is 404 before the token is checked).

### `POST /content/{type}/{id}/preview-token`

Requires a management **bearer token** whose user holds `content.{type}.view` (`Gate::authorize`, evaluated before the type lookup, so unknown types answer 403 not 404).

| Field | Rules |
|---|---|
| `ttl_seconds` (JSON, optional) | numeric; default 3600; clamped to `1 … 604800` (7 days); non-numeric → 3600 |

`{id}` here is the entry **id** (ULID); slugs are not resolved (`findOrFail` by key). Response `200`:

```json
{ "token": "<base64>.<hmac>", "entry_id": "01j…", "entry_type": "article", "expires_at": "2026-01-01T00:00:00+00:00" }
```

Tokens are stateless HMAC-SHA256 signatures over `{entry_id, entry_type, exp}` keyed with `APP_KEY`. They cannot be revoked individually; rotating `APP_KEY` invalidates all of them (and sessions/encryption — do not do it for this reason alone). Keep TTLs short and mint server-side.

### `GET /openapi.json`

- Handler `OpenApiController` → `OpenApiGenerator::generate()`: an **OpenAPI 3.1.0** document titled "Magna CMS Delivery API" with `BearerAuth` (`http`/`bearer`) security scheme, per-content-type paths and schemas built by `OpenApi\DeliveryPaths` (`/api/v1/content/{handle}`, `…/{id}`, `…/{id}/preview-token`) and `OpenApi\ResponseShapes`, plus a `PaginationMeta` schema.
- Types are **filtered to those the calling user can `content.{handle}.view`**; with no authenticated user (API-key pair, or offline generation) all types are listed.
- Regenerated per request from the live `SchemaRegistry`, so adding a content type changes the document.
- It does **not** list `/health`, `/tokens`, any `/manage/*` route (the management spec exists as `generateManagement()` / `generateFull()` and is pinned by `OpenApiSnapshotTest` but is **not exposed over HTTP**), nor any plugin route. Plugins cannot add paths to it; document plugin APIs in the plugin's own docs.
- It requires a **management** credential even though it describes the delivery API. Public clients cannot fetch it.

## 3. Token endpoints

Routes in `src/Magna/Auth/routes/api.php`; middleware `magna.api:management` + `DenyManagementCrossOriginMiddleware`. A delivery token can never mint tokens. Tokens always belong to the authenticated **user**; with an API-key pair there is no user, so these routes are for bearer tokens (`$user->createToken`).

| Method + URI | Purpose |
|---|---|
| `POST /api/v1/tokens` | Create a token for the caller |
| `GET /api/v1/tokens` | List the caller's own tokens |
| `DELETE /api/v1/tokens/{id}` | Revoke one of the caller's own tokens (integer `id`) |

No permission/Gate is checked: any management-scope user can mint and list their own tokens. Scoping is by `$user->tokens()`, so one user cannot see or delete another's (cross-user delete → 404).

**`POST /tokens` body**

| Field | Rules |
|---|---|
| `name` | required, string, max 255 |
| `scope` | required, `in:delivery,management` |
| `rate_limit_per_minute` | nullable, integer, 1–10000 (null/0 → role default 1000/120) |

Expiry is **forced** by scope, not requested: `magna.token_expiry.management` (default 30 days, env `MAGNA_TOKEN_EXPIRY_MANAGEMENT`) / `.delivery` (default 365, `MAGNA_TOKEN_EXPIRY_DELIVERY`). Response `201`:

```json
{ "token": "<plain text token (Sanctum plainTextToken)>", "id": 12, "name": "CI", "scope": "management", "expires_at": "2026-02-01T00:00:00+00:00" }
```

The plaintext `token` is shown **once**; only a hash is stored. Creation and revocation write `tokens.created` / `tokens.revoked` audit entries.

`GET /tokens` → `{"data": [{id,name,scope,expires_at,last_used_at,created_at}]}` newest first (no secret). `DELETE` → `{"message":"Token revoked."}` or 404 `Token not found.`.

## 4. Core web (non-API) HTTP surface

Registered by core providers; "auth" = session `auth` middleware. `throttle:N,1` = N requests per minute (Laravel default per-IP/user key). Admin panel (Filament) routes and Livewire endpoints are omitted. The full generated route list: `php bin/render-table.php <inventory.json> routes --origin=core` (note: the tool's Middleware column currently drops leading characters, so read middleware from the tables below or the route files).

### Auth (`/auth/*`, `src/Magna/Auth/routes/web.php`)

| Method + URI | Name | Middleware | Notes |
|---|---|---|---|
| `GET /auth/login` | `auth.login` | guest | redirects to the admin panel login |
| `GET /auth/register` | `auth.register` | guest | redirects to login |
| `POST /auth/register` | `auth.register.store` | guest, `throttle:6,1` | 404 unless `GeneralSettings::registration_enabled`; rules: name ≤255, unique email ≤255, `confirmed` password via `PasswordRules::defaults()`; new user has **no role**; logs in immediately unless `SecuritySettings::require_email_verification` |
| `GET /auth/forgot-password` | `password.request` | guest | form |
| `POST /auth/forgot-password` | `password.email` | guest, `throttle:6,1` | sends reset link |
| `GET /auth/reset-password/{token}` | `password.reset` | guest | form |
| `POST /auth/reset-password` | `password.update` | guest, `throttle:10,1` | |
| `GET /auth/two-factor-challenge` | `auth.two-factor.challenge` | guest | |
| `POST /auth/two-factor-challenge` | `auth.two-factor.challenge.verify` | guest, `throttle:5,1` | |
| `POST /auth/logout` | `auth.logout` | auth, `EnsureTwoFactorEnrolled` | |
| `GET /auth/verify-email` | `verification.notice` | auth, 2FA-enrolled | |
| `GET /auth/verify-email/{id}/{hash}` | `verification.verify` | auth, 2FA-enrolled, `signed`, `throttle:6,1` | |
| `POST /auth/email/verification-notification` | `verification.send` | auth, 2FA-enrolled, `throttle:6,1` | |
| `POST /auth/two-factor/enrol` · `POST /auth/two-factor/confirm` · `DELETE /auth/two-factor` | `auth.two-factor.{enrol,confirm,disable}` | auth, 2FA-enrolled | self-service 2FA |
| `GET`/`POST /auth/two-factor/recovery-codes` | `auth.two-factor.recovery-codes[.regenerate]` | auth, 2FA-enrolled | |
| `GET`/`POST /auth/two-factor-setup` | `auth.two-factor.setup[.store]` | auth, 2FA-enrolled | |

Sign-in itself is the admin panel's login page (`AdminPanelProvider::loginRoute()`), not a route in this table.

### Well-known, media, assets, misc

| Method + URI | Name | Middleware / auth | Purpose |
|---|---|---|---|
| `GET /.well-known/security.txt` | `well-known.security-txt` | web, none | RFC 9116 text (`Contact`, `Policy`, `Expires`=now+1y), `Cache-Control: public, max-age=86400`. The defence plugin registers the same URI (`defence.security-txt`); which one answers depends on registration order — not verified |
| `GET /_media/{media}` | `magna.media.serve` | `signed` URL (no session) | Streams a media file by ULID; optional `?preset=<name>` selects a conversion (404 if unknown). SVG always forced to download. Generate URLs with `MediaUrlResolver`, never hand-build |
| `GET /_media/pub/{media}` | `magna.media.serve.public` | none (unsigned) | Only for **public-disk** media that must not render inline (SVG and other `MediaTypePolicy` non-inline types); anything else → 404. Forces `Content-Disposition: attachment`, `X-Content-Type-Options: nosniff` |
| `GET /_backups/{backupRun}/download` | `magna.backup.download` | web, auth, `can:backup.manage` | Streams a successful backup archive; `?copy=secondary` selects the offsite copy; 404 for failed runs/missing files |
| `GET /_magna/form-token` | `magna.form-token` | web (session) | `{"token": "<csrf token>"}` with `Cache-Control: no-store, private, max-age=0`; used by cached pages to fetch a CSRF token for forms |
| `POST /magna-preview/blocks` | `magna.blocks.preview` | web, auth, `Gate blocks.preview` | Admin block-editor live preview (renders submitted block tree after `PageTreeAuthorizer`); not an integrator API |
| `GET /theme-assets/{vendor}/{theme}/{path}` | `magna.theme-assets` | none; session/CSRF middleware stripped | Serves static files from an installed theme's public assets |
| `GET /plugin-icons/{vendor}/{package}` | `plugins.icon` | auth (no permission) | Serves a plugin's manifest-declared icon (path-contained) |
| `POST /system/debug-mode` | `magna.admin.debug-mode` | web, auth, `Gate settings.manage` + super admin | Admin form post (not Livewire) toggling debug mode |
| `GET /dashboard` | `dashboard` | auth | redirects to `/` |

### Install (`/install/*`, `src/Magna/Install/routes.php`)

All under `web`, `EnsureNotInstalled` (404/redirect once installed), `throttle:30,1`: `GET /install`, `GET|POST /install/site`, `GET|POST /install/database`, `GET|POST /install/account`; plus `GET /install/complete` (web only; success page, 404 after 15 minutes post-install, redirects to `/install` if not installed). Behaviour and hardening: see `security-and-operations.md` (another reference doc in this set). Integrators never call these.

### Licensing and Account Centre (admin-only form posts)

| Method + URI | Name | Auth |
|---|---|---|
| `POST /licensing/redeem` · `/licensing/start-trial` · `/licensing/install` · `/licensing/update` · `/licensing/verify` | `licensing.{redeem,start-trial,install,update,verify}` | auth + `Gate licensing.manage` in each action |
| `GET /licensing/invoice/{invoice}` (numeric) | `licensing.invoice` | auth + `licensing.manage` |
| `GET /account-centre/connect/{provider}` (`google`, `github`, `microsoft` only; else 404) | `account-centre.connect` | auth + `settings.manage` |
| `GET /account-centre/callback` | `account-centre.callback` | auth + `settings.manage` |
| `POST /account-centre/disconnect` | `account-centre.disconnect` | auth + `settings.manage` |

These are UI-driven redirects/posts for the site's own connection to the Magna hub; plugins and apps must not call them. Payloads are intentionally not documented.

### Preview

There is no generic page-preview route in core besides `/magna-preview/blocks` (above). Draft content previews for headless clients use the Delivery `preview=1&preview_token=` flow (§2). Plugins add their own (e.g. the pages plugin's `POST /pages-preview`, auth).

## 5. First-party plugin routes (public/API only)

Admin/Filament pages and builder internals are skipped. Plugin routes registered via `routes/api.php` are mounted at `/api/v1/<slug>/`. Deep docs: `first-party-plugins/<slug>.md`.

### blog — [first-party-plugins/blog.md](first-party-plugins/blog.md)

| Route | Auth / throttle | Purpose |
|---|---|---|
| `GET /api/v1/blog/posts`, `/posts/{slug}` | `magna.api` (any valid token) | published posts |
| `GET /api/v1/blog/categories`, `/tags` | `magna.api` | taxonomies |
| `GET /api/v1/blog/posts/{slug}/comments` | `magna.api` | list comments |
| `POST /api/v1/blog/posts/{slug}/comments` | `magna.api`, `throttle:20,1` | add a comment |
| `GET /api/v1/blog/posts/{slug}/comments/stamp` | `magna.api`, `throttle:60,1` | anti-spam stamp for the comment form |
| `POST /api/v1/blog/posts/{slug}/reactions` | `magna.api`, `throttle:60,1` | add a reaction |
| `POST /_blog/comments/{post}`, `GET /_blog/comments/{post}/sign-in` | web; POST `throttle:10,1` | server-rendered public comment form |
| `GET /blog/feed.xml` | none | RSS feed |

(`magna.api` without a scope accepts management tokens too, despite a route-file comment saying delivery-scope.) Editor helpers `/blog/editor/*` are admin-only (`auth`).

### docs — [first-party-plugins/docs.md](first-party-plugins/docs.md)

| Route | Auth / throttle | Purpose |
|---|---|---|
| `GET /api/v1/docs/pages`, `/pages/{slug}`, `/tree` | `magna.api` | documentation pages and nav tree |
| `GET /docs`, `/docs/{slug}`, `/docs/search`, `/docs/sitemap.xml`, `/docs/asset/{file}` | none | public docs site |
| `POST /docs/feedback` | `throttle:20,1` | page feedback |

### defence — [first-party-plugins/defence.md](first-party-plugins/defence.md)

| Route | Auth / throttle | Purpose |
|---|---|---|
| `GET /api/v1/defence/captcha/config` | `throttle:60,1`, no auth | public captcha site key for a surface |
| `GET`/`POST /defence/challenge` | web | block-challenge page and solve |
| `GET /defence/canary/{token}` | none | canary-token hit recorder |
| `GET /.well-known/security.txt` | none | plugin-generated security.txt |
| `GET /defence/console/{delta,hour-events,export}` | auth, `can:defence.reports`, `throttle:30,1` | dashboard data/export |
| configured honeypot paths | none | trap routes (registered at boot from settings) |

### message-lite — [first-party-plugins/message-lite.md](first-party-plugins/message-lite.md)

All routes: `/api/v1/message-lite/…`, middleware `AllowConfiguredOrigins` + **`magna.api:management`** (a management token owned by the end user; per-user data scoping is the plugin's job). Plugin CORS is inert unless `message-lite.cors_origins` lists the origin. `OPTIONS /{path}` answers preflight.

| Route | Throttle | Purpose |
|---|---|---|
| `GET /conversations`, `/conversations/unread`, `/conversations/{c}`; `PATCH /conversations/{c}`; `POST /conversations/{c}/{read,muted,typing}` | typing `60,1` | thread list/state |
| `GET`/`POST /conversations/{c}/messages`; `PATCH`/`DELETE …/messages/{m}`; `GET …/messages/{m}/attachments/{a}` | POST `30,1` | messages |
| `POST …/messages/{m}/report`; `GET /reports` | report `20,1` | moderation |
| `GET`/`POST`/`DELETE /blocks[/{blockedUserId}]` | | user blocks |
| `POST`/`DELETE /device-tokens` | | push tokens |
| `POST /presence`; `GET /conversations/{c}/presence` | | presence |
| `POST /broadcasting/auth` | | realtime channel auth |

No route creates a conversation by design (host code opens threads).

### pages — [first-party-plugins/pages.md](first-party-plugins/pages.md)

| Route | Auth / throttle | Purpose |
|---|---|---|
| `GET /api/v1/pages/menus/{handle}` (`[a-z0-9_-]+`) | none | public navigation tree |
| `POST /pages-experiments/track` | `throttle:60,1` | experiment event tracking |
| `POST /pages-preview` | auth | page preview |
| `GET /{fallbackPlaceholder}` | none | catch-all page renderer (registered last) |
| `/pages-builder/*` | auth | visual builder SPA and its JSON endpoints (internal; not an integration API) |

### seo — [first-party-plugins/seo.md](first-party-plugins/seo.md)

| Route | Auth / throttle | Purpose |
|---|---|---|
| `GET /sitemap.xml`, `/sitemap-{source}.xml`, `/sitemap-{source}-{page}.xml` | none | sitemaps |
| `GET /robots.txt`, `/llms.txt`, `/llms-full.txt` | none | crawler/LLM discovery files |
| `GET /favicon.ico`, `/apple-touch-icon.png` | none | site icons |
| `GET /seo/redirect-hint` | `throttle:60,1` | 404 redirect suggestion |
| `GET /{key}.txt` | none | IndexNow key file |

### forms — [first-party-plugins/forms.md](first-party-plugins/forms.md)

| Route | Auth / throttle | Purpose |
|---|---|---|
| `POST /forms/{handle}` | `throttle:10,1`, web (session + CSRF) | public form submission; fetch a token from `GET /_magna/form-token` on cached pages |

## 6. Examples

Placeholders only; keep real secrets in environment variables.

```bash
# 1. Delivery list: filtered, sorted, cursor-paginated
curl -s 'https://example.com/api/v1/content/article?filter[status][eq]=published&filter[title][like]=magna&sort=-published_at&per_page=10&fields=title,slug&with=author' \
  -H 'Authorization: Bearer YOUR_DELIVERY_TOKEN'
# next page: append &cursor=<meta.next_cursor>

# 2. Conditional request with the ETag from a previous response
curl -si 'https://example.com/api/v1/content/article/my-slug' \
  -H 'Authorization: Bearer YOUR_DELIVERY_TOKEN' -H 'If-None-Match: "ETAG_FROM_PREVIOUS_RESPONSE"'   # 304 when unchanged

# 3. Mint a management token (needs an existing management token), then a preview token
curl -s -X POST 'https://example.com/api/v1/tokens' \
  -H 'Authorization: Bearer YOUR_MANAGEMENT_TOKEN' -H 'Content-Type: application/json' \
  -d '{"name":"ci-deploy","scope":"delivery","rate_limit_per_minute":600}'
curl -s -X POST 'https://example.com/api/v1/content/article/ENTRY_ULID/preview-token' \
  -H 'Authorization: Bearer YOUR_MANAGEMENT_TOKEN' -H 'Content-Type: application/json' -d '{"ttl_seconds":900}'
# then: GET /api/v1/content/article/ENTRY_ULID?preview=1&preview_token=PREVIEW_TOKEN  (delivery token)

# 4. Delivery with an API-key pair
curl -s 'https://example.com/api/v1/content/article' \
  -H 'X-Magna-Key: mag_del_XXXXXXXX' -H 'X-Magna-Secret: YOUR_SECRET'
```

## Rules for agents

- Use `with=` (not `include`) for relations and `cursor` (not `page`) on Delivery lists; use `page` on management lists.
- Treat `per_page` as clamped, never as validated; never assume more than `max_per_page` rows come back.
- Never call `/manage/*`, `/tokens` or `/preview-token` from browser JavaScript or a mobile bundle; they are cross-origin-denied and need management credentials that belong on a server.
- Use delivery-scope credentials for anything shipped to a client; do not rely on `allowed_origins` or CORS as access control.
- Use a management bearer token (not an API-key pair) for `/manage/*`: permissions are checked against the token's user.
- Do not parse `X-RateLimit-*` headers (none exist); back off on 429 using `Retry-After`.
- Do not expect `/openapi.json` to describe `/manage/*`, `/tokens` or plugin routes; read the reference docs instead.
- When a plugin adds a public API route, declare scope explicitly (`magna.api:delivery` or `:management`) and a `throttle:`; plain `magna.api` accepts any token.
- Treat preview tokens as non-revocable bearer secrets: mint on demand, short TTL, never log or cache them (preview responses bypass the body cache for this reason).
- Generate media URLs with `MediaUrlResolver`; never hand-build `/_media/…` links (signed URLs are tamper-checked).
- Never put credentials, tokens or preview tokens in query strings you log or share (preview tokens are the unavoidable exception: pass them only server-to-server).
