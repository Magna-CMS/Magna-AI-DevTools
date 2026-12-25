# HTTP API reference — Management API (`/api/v1/manage`)

> Written against Magna core 1.7.x (SDK 1.9.x).

Every route registered by `src/Magna/Management/routes/api.php`: entries, revisions, media and folders, content types, settings, users and roles, webhooks and deliveries. Shared conventions (auth, error envelope, pagination, CORS, rate limits) are in [http-api.md](http-api.md) §1; credentials in [api-credentials-and-app-connections.md](api-credentials-and-app-connections.md). Permission keys: [settings-and-permissions.md](settings-and-permissions.md).

Source of truth: `src/Magna/Management/` (`routes/api.php`, `Controllers/*`, `ManagementServiceProvider.php`), `src/Magna/Content/EntryManager.php`, `Content/SchemaValidator.php`, `Content/Http/Resources/EntryResource.php`, `Media/Http/Resources/*`, `Users/Http/Resources/UserResource.php`, `Webhooks/**`, `Settings/*`.

## Cross-cutting rules

- **Middleware:** group `api` + `DenyManagementCrossOriginMiddleware`, then `magna.api:management` on prefix `manage`. Server-to-server only (cross-origin browser calls → 403).
- **Authorization:** each action calls `Gate::authorize('<permission>')` against the credential's **user**. A superadmin passes everything; an unregistered permission key is denied and logged (`Gate::before`). API-key pairs resolve no user, so expect 403 on all gated routes; use bearer tokens (see http-api.md §1).
- **Content permissions** are per type and registered when the type registers: `content.{handle}.{view|create|update|publish|delete}`. Entry routes authorize **before** resolving the type, so a caller with no content permission gets 403 for both real and unknown handles (no handle enumeration); after authorization an unknown handle is 404 `Content type '{type}' not found.`.
- **IDs** are lower-case ULIDs; path ids are lower-cased before lookup, so upper-case works.
- **Responses:** single resources `{"data": {...}}`; lists `{"data": [...], "meta": {...}}`; deletes `204` no body. Pagination meta: `{current_page, per_page, total, last_page}`; `per_page` is clamped to 1–`ApiSettings::max_per_page` (default 25, max 100).
- **422 shapes differ:** entry endpoints return `{"errors": {...}}` only; endpoints using `$request->validate()` return the framework `{"message": "...", "errors": {...}}`.
- **Audit:** entries, media upload/delete, content-type changes, settings, role assignment, token changes write `AuditLog`. Users update, webhooks and media folders do **not** (current behaviour).
- **Mass assignment:** entry writes pass only schema-defined fields (`SchemaValidator` returns `validated()` keys only), so unknown keys such as `status`, `author_id`, `id` in a body are ignored.

## 1. Entries

Resource shape (`EntryResource`): base keys `id, type, status, locale, author_id, draft_of, published_at, created_at, updated_at` + every column field of the type. Encrypted fields read back as the placeholder (never plaintext); `blocks` values lose `_`-prefixed keys. Status values: `draft`, `published`, `scheduled`, `archived`.

| Method + URI | Permission | Purpose |
|---|---|---|
| `GET /manage/entries/{type}` | `content.{type}.view` | List, newest `updated_at` first, offset-paginated (`per_page`, `page`). All statuses included. No filter/sort parameters |
| `POST /manage/entries/{type}` | `content.{type}.create` | Create |
| `GET /manage/entries/{type}/{id}` | `content.{type}.view` | Show |
| `PUT /manage/entries/{type}/{id}` | `content.{type}.update` | Partial update |
| `DELETE /manage/entries/{type}/{id}` | `content.{type}.delete` | Delete (also removes relations and revisions) → 204 |
| `POST /manage/entries/{type}/{id}/publish` | `content.{type}.publish` | Publish or schedule |
| `POST /manage/entries/{type}/{id}/unpublish` | `content.{type}.publish` | Set status `archived` |
| `POST /manage/entries/{type}/{id}/draft` | `content.{type}.update` | Create a draft copy of a published entry → 201 |
| `GET /manage/entries/{type}/{id}/revisions` | `content.{type}.view` | List revisions, newest first, fixed 25/page |
| `POST /manage/entries/{type}/{id}/revisions/{revision}/restore` | `content.{type}.update` | Restore a revision |

**Create/update body:** a flat JSON object of the type's field handles (`{"title":"Hello","body":"…"}`). Validation (`SchemaValidator`): each field's type rules; `required` fields are required on create only; on update only fields present are validated (`nullable` otherwise). Create also reads optional `locale` (must be one of `LocalizationSettings::available_locales`, else 422 `{"errors":{"locale":[…]}}`; empty = no locale); `locale` is ignored on update. Auto-slug fills a missing `slug`. A set encrypted field sent back as the redaction placeholder is dropped (= unchanged). Create: author = caller; status `draft` for draftable types, otherwise immediately `published`. Update of a **published** entry first records a revision. Errors: 422 `{"errors":…}`, 400 `{"message":…}` (schema/hierarchy rule violations such as slug path collisions).

**Publish body:** optional `publish_at` (any string `Carbon::parse` accepts). A future time → status `scheduled`; otherwise published now. Publishing a draft copy (an entry with `draft_of`) merges it into its source entry. `publish_at` is not validated: an unparseable value is not a clean 422 (behaviour not verified).

**Unpublish:** 422 `{"message":"Entry is not published."}` unless status is `published`.

**Draft:** 422 `{"message":"Can only create a draft of a published entry."}` unless published. Response 201 is the new draft entry (`draft_of` = source id).

**Revisions item:** `{id, entry_id, entry_type, author_id, payload{field handle → value}, created_at}`. `payload` is a raw snapshot of column fields — see "Known gaps" (encrypted fields). **Restore:** `{revision}` is the revision id; 404 `Revision not found.` if it does not belong to that entry; snapshots the current state as a restore point first, so a restore is reversible; returns the entry.

## 2. Media and folders

Permissions are the three registered by the Management provider: `media.view`, `media.upload`, `media.delete`. There is **no media list endpoint**; use Delivery media fields or the admin panel.

| Method + URI | Permission | Purpose |
|---|---|---|
| `POST /manage/media` | `media.upload` | Upload (multipart) → 201 |
| `GET /manage/media/{media}` | `media.view` | Show |
| `DELETE /manage/media/{media}` | `media.delete` | Delete → 204 |
| `GET /manage/media/folders` | `media.view` | All folders by name (not paginated) |
| `POST /manage/media/folders` | `media.upload` | Create folder → 201 |
| `DELETE /manage/media/folders/{folder}` | `media.delete` | Delete folder → 204 |

**`POST /manage/media`** (`multipart/form-data`): `file` (required file), `alt` (string, optional), `title` (string, optional), `folder_id` (string, optional; passed to the ingestor as is). Missing/unreadable file → 422 `{"message":"No file uploaded."}` / `Could not read uploaded file.`; disallowed MIME or ingest failure → 422 `{"message":…}` (MIME allow-list, size limits per type from `MediaSettings`, image/SVG handling in `MediaIngestor`/`MediaTypePolicy`). Fires `MediaCreated` (invalidates Delivery caches, webhook `media.created`).

**Media resource:** `{id, disk, path, original_filename, mime_type, size, width, height, alt, title, url, srcset, folder_id, created_at, updated_at}`. `url` is built by `MediaUrlResolver` (signed or public depending on disk/type).

**`POST /manage/media/folders`** body: `name` required string ≤255; `parent_id` nullable string. A `parent_id` that does not exist is silently treated as no parent (root). Response: `{id, name, parent_id, created_at}`. The stored path is derived from the name with non `[a-z0-9-_]` characters replaced by `-`; uniqueness is not enforced.

## 3. Content types

Schema changes run DDL on the content table. Permissions reuse settings keys.

| Method + URI | Permission | Purpose |
|---|---|---|
| `GET /manage/content-types` | `settings.view` | List all registered types (not paginated) |
| `POST /manage/content-types` | `settings.manage` | Create a type + table → 201 |
| `GET /manage/content-types/{handle}` | `settings.view` | Show |
| `PUT /manage/content-types/{handle}` | `settings.manage` | Replace the schema and sync the table |

Request body (note **camelCase** on input, snake_case on output): `handle` (create only; update takes it from the URL), `displayName` (required non-empty), `localizable` (bool, default false), `draftable` (bool, default **true**), `fields` (array of `{handle, type, required?, encrypted?, localizable?, …type-specific options}`; every key other than `handle`/`type`/`required` becomes a type option). Field type names and options: [content-and-delivery.md](content-and-delivery.md) §1. `PUT` additionally accepts `allow_destructive` (bool, default false) to permit column drops/changes the syncer would otherwise refuse.

Response item: `{handle, display_name, localizable, draftable, fields:[{handle, type, required}]}` (options and `encrypted` are not echoed). Errors: invalid schema → 422 `{"message":…}`; duplicate handle → 409 `Content type '{handle}' already exists.`; DDL failure → 500 with a generic message (detail in the server log; the change is rolled back). Audited as `content_type.created` / `content_type.updated`.

## 4. Settings

Only three groups are exposed: `general` (`GeneralSettings`), `mail` (`MailSettings`), `storage` (`StorageSettings`).

| Method + URI | Permission | Purpose |
|---|---|---|
| `GET /manage/settings` | `settings.view` | `{"data": {"general": {…}, "mail": {…}, "storage": {…}}}`; `#[Secret]` properties are returned as `"[secret]"` |
| `PUT /manage/settings` | `settings.manage` | Update one group |

**`PUT` body:** `{"group": "general|mail|storage", "values": {"property": value, …}}`. Unknown group → 422 `{"message":"Unknown settings group 'x'."}`. Each key in `values` that exists as a property on the settings class is assigned and the group saved; unknown keys are silently ignored. There is **no per-property validation** here beyond PHP property types (a wrong type is a server error, not a 422). Response `{"data": {…masked group…}}`. Audited as `settings.changed` (secrets masked). Do not echo a GET payload back: masked `"[secret]"` values would be written as literal values.

## 5. Users and roles

| Method + URI | Permission | Purpose |
|---|---|---|
| `GET /manage/users` | `users.view` | List newest first, offset-paginated, roles eager-loaded |
| `GET /manage/users/{user}` | `users.view` | Show |
| `PUT /manage/users/{user}` | `users.manage` | Update name / email / status |
| `POST /manage/users/{user}/roles` | `roles.manage` | Assign a role |

**User resource:** `{id, name, email, status (active|suspended), roles:[names], email_verified_at, created_at, updated_at}`. There is no create/delete user endpoint.

**`PUT /users/{user}`** (all optional, `sometimes`): `name` string ≤255, `email` valid email ≤255 (**not** checked for uniqueness in this controller; a duplicate is a database error), `status` `in:active,suspended`. Changing `email` resets `email_verified_at` to null. Suspending revokes the user's tokens (model hook). Not audit-logged and not restricted for super admins (see Known gaps).

**`POST /users/{user}/roles`** body: `role` required string = role **name**. 404 `Role 'x' not found.` if unknown. Assigning a super-admin role requires the acting user to be a super admin, else 403 `Only a super admin can assign a super-admin role.` Response `{"message":"Role 'x' assigned."}`; audited as `roles.assigned`. There is no endpoint to revoke a role or create roles.

## 6. Webhooks

Permission for **all** webhook routes: `webhooks.manage`. Webhook payload format, signing and retry policy belong to the webhooks subsystem (`src/Magna/Webhooks`); summarized here from code.

| Method + URI | Purpose |
|---|---|
| `GET /manage/webhooks` | List subscriptions, newest first (not paginated) |
| `POST /manage/webhooks` | Create → 201 |
| `GET /manage/webhooks/{webhook}` | Show |
| `PUT /manage/webhooks/{webhook}` | Update |
| `DELETE /manage/webhooks/{webhook}` | Delete → 204 |
| `GET /manage/webhooks/{webhook}/deliveries` | Delivery log, newest first, offset-paginated |
| `POST /manage/webhooks/{webhook}/deliveries/{delivery}/retry` | Re-queue a non-delivered delivery |

**Create body:** `url` required, valid URL ≤2048, must pass `NotPrivateUrlRule`; `events` required array, min 1, each a string; `description` nullable string ≤500. The `secret` is generated server-side (32 random chars) and `active` = true. **Update** (`sometimes`): `url`, `events`, `active` (boolean), `description`. The secret cannot be set or rotated through the API.

**Event keys** (`WebhookController::CORE_EVENTS`): `entry.created`, `entry.published`, `entry.updated`, `entry.unpublished`, `entry.deleted`, `media.created`, `media.deleted`; plugins may register more. The API does **not** check `events.*` against that list.

**Subscription resource:** `{id, url, secret, events, active, description, created_at, updated_at}` — the secret is included in every response.

**SSRF protection** (`WebhookUrlGuard`): URL scheme must be `http`/`https`; the host is resolved (A/AAAA) and **every** address must be public (private and reserved ranges, including loopback and link-local, are rejected: 422 with the rule message under `errors.url`). At send time the target is validated again and the connection is **pinned** to the validated IP (`CURLOPT_RESOLVE`), redirects are disabled and the timeout is 10 s, so DNS rebinding and redirect hops cannot reach internal hosts. A site that must call an internal receiver cannot register it through this API.

**Delivery requests** carry headers `X-Magna-Signature-256: sha256=<hmac>` where the HMAC-SHA256 is computed over `"{timestamp}.{raw body}"` with the subscription secret, and `X-Magna-Timestamp: <unix seconds>`; body `application/json`. Receivers should verify the signature with a constant-time compare and reject stale timestamps. Retries: up to 6 attempts, backoff 60/120/240/480/960 s.

**Delivery resource:** `{id, subscription_id, event, status, attempts, last_attempt_at, response_code, response_body, created_at, updated_at}` (`response_body` truncated to 2000 chars on write). **Retry:** 422 `Delivery already succeeded.` if delivered; otherwise resets to `pending`/0 attempts, dispatches `DispatchWebhookJob`, returns `{"message":"Delivery re-queued.","data":{…}}`. Both delivery routes scope by subscription (`subscription_id`), so a delivery id from another webhook is 404.

## 7. Examples

```bash
# Create an entry (management bearer token, server-side only)
curl -s -X POST 'https://example.com/api/v1/manage/entries/article' \
  -H 'Authorization: Bearer YOUR_MANAGEMENT_TOKEN' -H 'Content-Type: application/json' \
  -d '{"title":"Hello","slug":"hello"}'

# Publish it now (omit publish_at) or schedule it
curl -s -X POST 'https://example.com/api/v1/manage/entries/article/ENTRY_ULID/publish' \
  -H 'Authorization: Bearer YOUR_MANAGEMENT_TOKEN' -H 'Content-Type: application/json' \
  -d '{"publish_at":"2027-01-01T09:00:00Z"}'

# Upload media
curl -s -X POST 'https://example.com/api/v1/manage/media' \
  -H 'Authorization: Bearer YOUR_MANAGEMENT_TOKEN' \
  -F 'file=@./photo.jpg' --form-string 'alt=A photo' --form-string 'title=Photo'

# Register a webhook (secret is returned in the response)
curl -s -X POST 'https://example.com/api/v1/manage/webhooks' \
  -H 'Authorization: Bearer YOUR_MANAGEMENT_TOKEN' -H 'Content-Type: application/json' \
  -d '{"url":"https://receiver.example.net/hooks/magna","events":["entry.published"],"description":"Rebuild"}'
```

## Known gaps in current behaviour

Documented neutrally so clients do not depend on them; do not build features that assume they will stay.

- Revision `payload` is the raw snapshot of column fields and is returned unredacted, whereas entry resources redact encrypted values. Treat revisions as sensitive and do not expose the endpoint to untrusted users.
- Users update, media-folder create/delete and all webhook mutations leave no audit entry.
- `PUT /users/{user}` has no special protection for super-admin accounts beyond `users.manage`.
- Settings `PUT` accepts any existing property without validation; webhook `events` are not validated against known events.
- API-key pairs cannot satisfy permission gates (no user); use bearer tokens.

## Rules for agents

- Use a management **bearer token** from a user whose role holds only the permissions the integration needs; never a superadmin's token for routine sync.
- Never call these routes from a browser or app bundle; the cross-origin guard returns 403 and the credential must stay server-side.
- Send entry bodies as flat field-handle objects and rely on the type's validation; do not send `status`, `id` or `author_id` (ignored) and change status only through `publish` / `unpublish` / `draft`.
- Handle both 422 shapes: `errors` only (entries) and `message` + `errors` (validate()-based routes).
- Never round-trip `GET /manage/settings` into `PUT` (masked secrets would be saved); send only the properties you change.
- Treat the webhook `secret` as a credential: store it in the receiver's secret store, verify `X-Magna-Signature-256` over `timestamp.body`, and reject stale `X-Magna-Timestamp`.
- Do not try to register private/internal webhook URLs or redirecting receivers; they are refused by design.
- Send content-type bodies with camelCase `displayName` and expect snake_case `display_name` back; pass `allow_destructive` only when you have reviewed the schema diff (`magna:schema:diff`).
- Paginate with `page` + `per_page` and stop at `meta.last_page`; never assume `per_page` above 100 is honoured.
- Do not assume audit coverage for users, folders or webhooks; add your own change log if you need one.
