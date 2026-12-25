# API credentials — connecting apps to Magna

> Verified against Magna core 1.7.6 and Plugin SDK 1.9.0 (2026-12-26).
> Source of truth: `src/Magna/Auth/ApiKey.php`,
> `src/Magna/Auth/ApiKeyService.php`, `src/Magna/Auth/Http/Middleware/`,
> `src/Magna/Auth/Http/Controllers/ApiTokenController.php`,
> `src/Magna/Admin/Resources/ApiKeyResource.php`.

External apps (mobile apps, a headless frontend, an accounting system, a sync service)
authenticate to Magna's HTTP APIs with one of two credential types. Both carry
a **scope**: `delivery` (read published content) or `management` (read/write
through the management API).

| Credential | Shape | Created by | Best for |
|---|---|---|---|
| **API key pair** (client id + secret) | `X-Magna-Key` + `X-Magna-Secret` headers | Admin panel → API keys (permission `tokens.manage`) | Server-to-server integrations owned by the site, not by a person |
| **Bearer token** | `Authorization: Bearer <token>` (Sanctum personal access token) | `POST /api/v1/tokens` by an authenticated user with a management token | Acting as a specific user; short-lived automation |

## API key pair — the "client id and secret"

- **Key** (public identifier, the "client id"): `mag_del_<32 hex>` for
  delivery scope, `mag_mgt_<32 hex>` for management scope. The prefix shows the
  scope at a glance.
- **Secret**: 64 hex chars (256 bits). **Shown exactly once** at creation;
  only its SHA-256 hash is stored (`secret_hash`), compared with
  `hash_equals`. A lost secret cannot be recovered — revoke and generate a new
  pair.
- Fields on `api_keys`: `name`, `key`, `secret_hash`, `scope`,
  `rate_limit_per_minute`, `allowed_origins`, `last_used_at`, `expires_at`,
  `is_active`, `created_by_id`.
- Creation: admin panel API-keys screen (name, scope, optional rate limit,
  optional expiry — blank means non-expiring). Programmatically:

```php
$credentials = app(\Magna\Auth\ApiKeyService::class)->generate([
    'name' => 'Mobile app',
    'scope' => 'delivery',          // or 'management'
    'rate_limit_per_minute' => 600, // optional
    'expires_at' => now()->addYear(), // optional
], $creatorUser);

// $credentials = ['key' => 'mag_del_…', 'secret' => '…', 'record' => ApiKey]
```

  `generate()` and `revoke()` are audit-logged (`api_keys.created`,
  `api_keys.revoked`) with only a 12-char key prefix — never the secret. The
  panel's Disable/Enable toggle and Delete action bypass `revoke()` and are
  **not** audit-logged.
- Revocation: `ApiKeyService::revoke(ApiKey $record, User $actor)` sets
  `is_active = false` (soft-disable; the row stays for the audit trail).

### Calling the API with a key pair

```http
GET /api/v1/content/article HTTP/1.1
Host: example.com
X-Magna-Key: mag_del_0123456789abcdef0123456789abcdef
X-Magna-Secret: <64-hex-char secret>
```

### What the server checks, in order (`ApiKeyMiddleware`)

1. Both headers present — else **401** `Missing API credentials. Provide X-Magna-Key and X-Magna-Secret headers.`
2. Key exists, `is_active`, not past `expires_at`, secret hash matches — else **401** `Invalid or revoked API credentials.`
3. Scope matches the route — management routes reject delivery keys (**403** `A management-scope key is required for this endpoint.`); delivery routes reject management keys (**403** `A delivery-scope key is required for this endpoint.`).
4. Rate limit per key: `rate_limit_per_minute`, defaulting to **1000/min delivery, 120/min management**.
5. `last_used_at` updated; the resolved key is available downstream as `$request->attributes->get('magna_api_key')`.

`MagnaApiMiddleware` (the `magna.api:<scope>` alias used on the API route
groups) accepts EITHER a bearer token or a key pair, with identical scope
rules.

## Bearer tokens

- Routes (management scope required; cross-origin browser calls refused):
  `POST /api/v1/tokens`, `GET /api/v1/tokens`, `DELETE /api/v1/tokens/{id}`. A delivery
  token can never mint tokens — by design.
- `POST` body: `name` (required), `scope` (`delivery`|`management`),
  `rate_limit_per_minute` (optional, 1–10000). Response 201 returns the
  plaintext `token` once, plus `id`, `name`, `scope`, `expires_at`.
- Expiry is forced: management tokens `magna.token_expiry.management`
  (default **30 days**), delivery tokens `magna.token_expiry.delivery`
  (default **365 days**).
- Tokens belong to the user who created them; deleting the user's tokens
  (e.g. on GDPR erasure) revokes access.

## Browser and CORS rules

- The **management API refuses cross-origin browser requests** (403 from
  `DenyManagementCrossOriginMiddleware`) — management credentials belong on a
  server, never in browser JavaScript or a shipped mobile bundle.
- Delivery routes use the CORS policy in `config/cors.php`.
- `allowed_origins` is an optional per-key origin allowlist for delivery keys,
  enforced from core 1.7.8. Requests without an `Origin` header are not
  restricted, so it limits browser use of a leaked key and is not
  authentication.

## Choosing and storing credentials (rules for agents)

- Public clients (browser frontends, mobile apps): **delivery scope only**
  (cross-origin browsers: bearer token, not a key pair).
  Anything embedded in a client can be extracted; treat a delivery secret
  shipped in an app as public and protect write paths elsewhere.
- Management scope only on servers you control, stored in that server's
  secret store / environment — never committed, never logged, never in a
  URL or query string.
- One key per integration, named for it, with a rate limit and an expiry —
  so it can be revoked without breaking others.
- A plugin that stores credentials for a THIRD-PARTY service (a payment
  gateway's client id/secret, an OAuth app's client secret, an SMTP password)
  stores them in a typed Settings class with the secret properties marked
  `#[Secret]` (encrypted at rest, redacted in the settings audit log) and
  edited through `RegistersSettingsPages` — never in `.env`, never in a
  plain database column. See `reference/platform-services.md` → Settings.
- Never log, echo, export (site kits, backups intended for sharing) or return
  a secret in an API response after creation.
- Tests: create keys through `ApiKeyService::generate()` in the test and send
  the returned plaintext pair; never hardcode real credentials in fixtures.

## Not the same thing

- **Magna Account connection** (`src/Magna/AccountCentre/`): the site's own
  link to the Magna hub for updates/licences — an internal handshake with a
  `#[Secret]` token in `AccountCentreSettings`. Not an API plugins or apps
  should use.
- **Third-party OAuth "client id/secret" for your own plugin**: if your plugin
  signs users in with an external provider (Google, Microsoft, GitHub), use
  Laravel Socialite in the plugin and keep the provider's client id/secret in
  the plugin's Settings class as above.
