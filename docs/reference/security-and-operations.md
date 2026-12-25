# Security surface, installer, backups and core updates

> Written against Magna core 1.7.x (SDK 1.9.x).

What a plugin, theme or integrator touches in Magna's security and operations layer: response headers, the admin CSP, two-factor authentication, throttles, API protections, the first-run installer, the Backup Manager and the core updater. It documents how to configure and integrate, and what never to do. It does not describe internals that only matter to someone attacking them.

Source of truth: `src/Magna/Auth` (`Http/Middleware/*`, `routes/web.php`, `routes/api.php`, `LoginThrottle.php`, `PasswordRules.php`, `AuthServiceProvider.php`), `src/Magna/Settings/SecuritySettings.php`, `src/Magna/Settings/BackupSettings.php`, `src/Magna/Config/defaults/{magna,trustedproxy}.php`, `bootstrap/app.php`, `src/Magna/Install`, `src/Magna/Backup`, `src/Magna/Updater`, `src/Magna/Admin/AdminPanelProvider.php`; first-party `defence` plugin for its header settings.

Related docs: login checks and captcha contracts are in [platform-services.md](platform-services.md) ("Auth: login checks and captcha"); API keys and tokens in [api-credentials-and-app-connections.md](api-credentials-and-app-connections.md); core update flow in [plugin-runtime-and-distribution.md](plugin-runtime-and-distribution.md) section 10; block permissions in [blocks-builder-themes.md](blocks-builder-themes.md).

---

## 1. Security headers, HTTPS and proxies

### 1.1 `SecurityHeadersMiddleware` (core)

`Magna\Auth\Http\Middleware\SecurityHeadersMiddleware`, alias `magna.security-headers`. `bootstrap/app.php` appends it to the **`web`** group and the **`api`** group, so every response from those groups carries the headers. It runs on the way out (after the controller) and is not configurable by any setting.

| Header | Value emitted | Notes |
|---|---|---|
| `X-Content-Type-Options` | `nosniff` | always set |
| `X-Frame-Options` | `DENY` | set **only if the response has not already set it** (the Pages builder canvas sets its own framing policy) |
| `Referrer-Policy` | `strict-origin-when-cross-origin` | always set |
| `Permissions-Policy` | `camera=(), microphone=(), geolocation=()` | always set |
| `Content-Security-Policy` | `object-src 'none'; base-uri 'self'` | set **only if the response has no CSP** (the admin panel and themes that set their own keep theirs). `script-src` is deliberately not set on public pages |
| `Strict-Transport-Security` | `max-age=31536000; includeSubDomains` | always set by core code; browsers ignore it over plain HTTP |

### 1.2 Settings that control HTTPS and sessions

`Magna\Settings\SecuritySettings` (admin Settings screen; read with `SecuritySettings::get()`):

| Property | Type / default | Effect |
|---|---|---|
| `force_https` | `bool` `false` | `ForceHttpsMiddleware` (prepended to the `web` group) answers a non-secure request with a **301** to the `https://` URL of the same URI. Fails open (no redirect) when the settings table is unreadable (installer). Not applied to the `api` group |
| `require_email_verification` | `bool` `false` | registration redirects to the verification notice instead of logging the user in |
| `session_lifetime` | `int` `120` (minutes) | overrides `config('session.lifetime')` at provider boot (web requests only; skipped in console) |

Session config (`config/session.php`): `SESSION_DRIVER` default `database`, `SESSION_LIFETIME` 120, `SESSION_EXPIRE_ON_CLOSE` false, `SESSION_HTTP_ONLY` true, `SESSION_SAME_SITE` `lax`, `SESSION_SECURE_COOKIE` unset. In `production`, `SecureSessionCookieMiddleware` (global stack) sets `session.secure = true` per request when `request()->isSecure()`. `AuthenticateSession` is on the `web` group: a password change invalidates the user's other sessions.

### 1.3 Defence plugin header settings (optional, first-party `defence`)

`Magna\Defence\DefenceSettings` fields: `headers_enabled` (bool, default `false`), `header_content_type_options` (bool), `header_referrer_policy` (string, empty = off), `header_frame_options` (`''` | `'SAMEORIGIN'` | `'DENY'`; anything else is treated as off), `hsts_enabled` (bool, default `false`), `hsts_max_age` (int seconds, default `300`), `hsts_include_subdomains` (bool, default `false`).

The plugin's `Magna\Defence\Http\Middleware\SecurityHeadersMiddleware` is pushed onto the `web` group (`pushMiddlewareToGroup('web', ...)`). When `headers_enabled` is true it sets the headers above (HSTS only when `hsts_enabled` and `$request->isSecure()`). It fails open (reports the exception, returns the response untouched).

Interaction with core: both middlewares `set()` headers on the way out. Core's is registered earlier (outer), so by source order core's post-processing runs **last** and its unconditional headers (`Referrer-Policy`, `Strict-Transport-Security`, `X-Content-Type-Options`) are written after the plugin's. `X-Frame-Options` is only written by core when absent, so the plugin's value wins. This ordering is derived from reading registration code and was not verified at runtime: do not assume a Defence HSTS value or referrer policy replaces core's; check actual response headers.

### 1.4 Trusted proxies and hosts

- `config/trustedproxy.php` forwards to `src/Magna/Config/defaults/trustedproxy.php`. Single key: `proxies`.
- Env `TRUSTED_PROXIES`: unset or empty -> `null` (trust nothing); `*` -> trust all; otherwise a comma-separated list of addresses or CIDR ranges. Prefer an explicit list. `*` also trusts `X-Forwarded-Host`, so use it only behind a single trusted proxy that strips inbound forwarding headers.
- Behind a proxy or CDN without this set: `request()->ip()` is the proxy's IP (audit log and login throttling see the wrong address) and `isSecure()` is false.
- Trusted hosts: `bootstrap/app.php` calls `trustHosts()`; allowed = `APP_URL` host plus subdomains plus the comma-separated `magna.security.trusted_hosts` (env `MAGNA_TRUSTED_HOSTS`). Any other `Host` gets a 400 before absolute URLs (reset links) are built. Before install every host is allowed. A site reached at an extra address must list it in `MAGNA_TRUSTED_HOSTS`.

---

## 2. Content Security Policy

### 2.1 Admin CSP (`AdminCspMiddleware`)

`Magna\Auth\Http\Middleware\AdminCspMiddleware`, alias `magna.admin-csp`. Attached to the Filament panel (`AdminPanelProvider`: `->middleware(['web', AdminCspMiddleware::class])`), so it covers **panel routes only** (not `/auth/*`, `/api/*`, `/_backups/*`, or theme pages). A response that already has a `Content-Security-Policy` header is left alone.

Policy emitted (exact directives):

```
default-src 'self'; script-src 'self' 'unsafe-inline' 'unsafe-eval'[ https://challenges.cloudflare.com];
style-src 'self' 'unsafe-inline'; img-src 'self' data: blob: <marketplace-hub-origin>;
font-src 'self' data:; connect-src 'self' blob:; worker-src 'self' blob:;
frame-src 'self'[ https://challenges.cloudflare.com]; frame-ancestors 'none';
form-action 'self'; base-uri 'self'; object-src 'none'
```

The Turnstile host is added to `script-src` and `frame-src` only while the bound `Magna\Contracts\CaptchaProvider::enabled()` is true. The hub origin comes from a core constant.

**There is no nonce mechanism.** Livewire/Alpine need `'unsafe-inline'` and `'unsafe-eval'`, so inline scripts currently run without a nonce. Do not rely on that: write plugin admin code as if CSP were strict.

What a plugin's admin views and scripts must do:

- Ship JS/CSS as same-origin files (Filament asset registration, Vite output under your own public path). Never load scripts, styles, fonts or frames from a CDN or third-party host: they are blocked by `script-src`/`style-src`/`font-src`/`frame-src`.
- Never `fetch`/XHR/WebSocket to a foreign origin from admin pages: `connect-src` is `'self' blob:`. Proxy through your own server route.
- Images from foreign origins are blocked (only `self`, `data:`, `blob:` and the hub origin). Ingest remote images into the media library instead of hotlinking.
- Do not set your own `Content-Security-Policy` on panel responses unless you are deliberately replacing the whole policy (a response CSP disables this middleware for that response).
- Forms must post to the same origin (`form-action 'self'`); the panel cannot be framed (`frame-ancestors 'none'`).
- Prefer no inline `<script>`/`style=` even though currently permitted; do not use `eval`/`new Function` in your own code.

### 2.2 Public pages and themes

- Core gives public pages only the floor `object-src 'none'; base-uri 'self'` (section 1.1). It does **not** set `script-src`, `frame-ancestors` or `default-src` for themes.
- A theme or controller that wants a stricter policy sets `Content-Security-Policy` on its response; core will not overwrite it. Inventory every script, style, font, frame and connect origin the theme and its plugins use before enabling `script-src`.
- A theme that must be framed (preview, canvas) sets its own `X-Frame-Options` on the response; core only sets `DENY` when absent.

### 2.3 `blocks.raw_html` permission

Permission key `blocks.raw_html` ("Use the html/text block types, which render content unescaped"). `Magna\Blocks\PageTreeAuthorizer::authorize($data, $actor)` rejects a blocks payload containing any block whose handle is in `PageTreeAuthorizer::RAW_HTML_BLOCK_HANDLES` (`['html']`) unless the actor has the permission. A `null` actor (CLI/system context) is allowed. Rich text goes through `RichTextSanitizer` and does not need the permission. Details in [blocks-builder-themes.md](blocks-builder-themes.md).

Rules: grant `blocks.raw_html` only to fully trusted roles; any plugin block whose partial prints field data with `{!! !!}` and is not sanitized must be added to the same gate, not exempted; never render user-supplied HTML unsanitized in a theme.

---

## 3. Authentication surface

### 3.1 Routes (prefix `/auth`, `web` group)

Defined in `src/Magna/Auth/routes/web.php`. The panel's Filament login is the single sign-in page; `GET /auth/login` and `GET /auth/register` only redirect there.

| Method | URI | Name | Middleware beyond `web` |
|---|---|---|---|
| GET | `/auth/login` | `auth.login` | `guest` |
| GET | `/auth/register` | `auth.register` | `guest` |
| POST | `/auth/register` | `auth.register.store` | `guest`, `throttle:6,1` |
| GET | `/auth/forgot-password` | `password.request` | `guest` |
| POST | `/auth/forgot-password` | `password.email` | `guest`, `throttle:6,1` |
| GET | `/auth/reset-password/{token}` | `password.reset` | `guest` |
| POST | `/auth/reset-password` | `password.update` | `guest`, `throttle:10,1` |
| GET | `/auth/two-factor-challenge` | `auth.two-factor.challenge` | `guest` |
| POST | `/auth/two-factor-challenge` | `auth.two-factor.challenge.verify` | `guest`, `throttle:5,1` |
| POST | `/auth/logout` | `auth.logout` | `auth`, `EnsureTwoFactorEnrolled` |
| GET | `/auth/verify-email` | `verification.notice` | `auth`, `EnsureTwoFactorEnrolled` |
| GET | `/auth/verify-email/{id}/{hash}` | `verification.verify` | `auth`, `EnsureTwoFactorEnrolled`, `signed`, `throttle:6,1` |
| POST | `/auth/email/verification-notification` | `verification.send` | `auth`, `EnsureTwoFactorEnrolled`, `throttle:6,1` |
| POST | `/auth/two-factor/enrol` | `auth.two-factor.enrol` | `auth`, `EnsureTwoFactorEnrolled` |
| POST | `/auth/two-factor/confirm` | `auth.two-factor.confirm` | `auth`, `EnsureTwoFactorEnrolled` |
| DELETE | `/auth/two-factor` | `auth.two-factor.disable` | `auth`, `EnsureTwoFactorEnrolled` |
| GET | `/auth/two-factor/recovery-codes` | `auth.two-factor.recovery-codes` | `auth`, `EnsureTwoFactorEnrolled` |
| POST | `/auth/two-factor/recovery-codes` | `auth.two-factor.recovery-codes.regenerate` | `auth`, `EnsureTwoFactorEnrolled` |
| GET | `/auth/two-factor-setup` | `auth.two-factor.setup` | `auth`, `EnsureTwoFactorEnrolled` |
| POST | `/auth/two-factor-setup` | `auth.two-factor.setup.store` | `auth`, `EnsureTwoFactorEnrolled` |

Throttle values above are exact (`throttle:max,minutes` per route). The 2FA management routes, the mandatory-setup POST and logout have **no route throttle**; only routes listed with `throttle:` above are throttled. Registration is a first-party POST only; themes submit it from their own markup.

### 3.2 Two-factor authentication (TOTP)

- Service: `Magna\Auth\TwoFactorService` (`generateSecret()`, `getQrCodeUrl()`, `getQrCodeSvg()`, `verify($secret, $code)`, `generateRecoveryCodes(?int $count)`, `redeemRecoveryCode($codes, $input)`). Config `magna.two_factor`: `issuer` (env `APP_NAME`), `recovery_codes` (env `MAGNA_2FA_RECOVERY_CODES`, default 8), `window` (env `MAGNA_2FA_WINDOW`, default 1).
- User columns: `two_factor_secret` (cast `encrypted`), `two_factor_recovery_codes` (cast `encrypted:array`), `two_factor_confirmed_at`. `two_factor_secret` and `two_factor_recovery_codes` are in the model's hidden attributes.
- **Login flow:** the Filament login page checks the password, then if the user has `two_factor_confirmed_at` set, stores `auth.two_factor_user_id` and `auth.two_factor_remember` in the session and redirects to `GET /auth/two-factor-challenge`. `POST /auth/two-factor-challenge` takes `code` (TOTP) or `recovery_code`. A TOTP code accepted once is refused again for 5 minutes (cache key per user and code). A recovery code is consumed on use. Every failure calls `LoginThrottle::hit('two-factor:{userId}')`; success clears it. Only `completeLogin()` establishes the session.
- **Enrolment (JSON, session-authenticated):** `POST /auth/two-factor/enrol` generates and stores a new unconfirmed secret and returns `{secret, qr_code}`; `POST /auth/two-factor/confirm` with `code` returns `{recovery_codes}` (422 `{"message":"Invalid code."}` or `"No pending 2FA enrollment."`); `DELETE /auth/two-factor` with `password` disables 2FA, clears secret and codes and deletes all of the user's API tokens (422 `"Invalid password."`); `GET /auth/two-factor/recovery-codes` returns `{recovery_codes}`; `POST` to the same URI regenerates them. Both recovery endpoints return 422 `"2FA is not confirmed."` when not enrolled.
- **Mandatory enrolment:** the flag is the boolean column **`roles.requires_two_factor`** (migration `add_requires_two_factor_to_roles_table`, default `false`). `Magna\Auth\Http\Middleware\EnsureTwoFactorEnrolled` (alias `magna.two-factor-enrolled`) lets a user through if `two_factor_confirmed_at` is set or none of their roles has the flag. Otherwise: routes named `auth.two-factor.setup`, `auth.two-factor.setup.store`, `auth.logout` pass; JSON requests get **403** `{"message":"Two-factor authentication setup is required before continuing."}`; everything else redirects to `auth.two-factor.setup`. It is attached to the admin panel via `->authMiddleware([Authenticate::class, EnsureTwoFactorEnrolled::class])` and to the authenticated `/auth` group. The role editing UI for this flag was not located in core source; set it through the `Role` model/seed if needed (not verified further).
- There is also alias `magna.two-factor` (`EnsureTwoFactorAuthenticated`); its behaviour was not verified for this doc.

What a plugin must do so it does not break 2FA:

- Put any authenticated surface behind the panel (Filament resources/pages) or a route group using `['web', 'auth', 'magna.two-factor-enrolled']`. A route with only `web` + `auth` is reachable by a user whose role requires 2FA but who has not enrolled.
- Never log a user in by calling `Auth::login()` yourself after a password check. Use the panel login or run a challenge. A portal with its own sign-in must honour `two_factor_confirmed_at` the same way the panel login does.
- Never read, copy, log or export `two_factor_secret` or `two_factor_recovery_codes`; never add them to API resources.
- Do not add your own TOTP or recovery implementation; call `TwoFactorService`.

### 3.3 Login throttle, checks and captcha

- `Magna\Auth\LoginThrottle` (singleton): exponential backoff `base * 2^(excess failures)` capped at a maximum. Two counters per attempt, either of which locks: per identity (`id:` + sha256 of the lower-cased identifier; limit `max_attempts`) and per IP (`ip:` + sha256 of `request()->ip()`; limit `max_attempts * 4`). Keys are `login.attempts:*` / `login.lock:*` in the default cache store. Methods: `isLocked(string)`, `availableIn(string)` (seconds), `hit(string)`, `hitIp(string)` (IP scope only; used for captcha failures so an attacker cannot lock someone else's identity), `clear(string)`.
- Config `magna.login`: `max_attempts` (env `MAGNA_LOGIN_MAX_ATTEMPTS`, 5), `base_lockout_seconds` (`MAGNA_LOGIN_BASE_LOCKOUT_SECONDS`, 30), `max_lockout_seconds` (`MAGNA_LOGIN_MAX_LOCKOUT_SECONDS`, 900). The throttle is only as good as the IP it sees: configure trusted proxies (1.4).
- Used by the Filament login page and the 2FA challenge. Inject it for any custom sign-in: check `isLocked($identifier)` before verifying, `hit()` on failure, `clear()` on success.
- Pre-authentication checks (captcha, etc.) are plugin-registered `Magna\Contracts\LoginCheck` implementations with `RegistersLoginChecks`; the login page runs those whose `surface()` matches. Contracts and examples: [platform-services.md](platform-services.md) section "Auth: login checks and captcha".
- Passwords: `Magna\Auth\PasswordRules::defaults()` (Laravel `Password`: min length, letters, numbers, optional symbols, optional HIBP k-anonymity check). Config `magna.password`: `min_length` (`MAGNA_PASSWORD_MIN_LENGTH`, 12), `require_symbols` (`MAGNA_PASSWORD_REQUIRE_SYMBOLS`, false), `check_compromised` (`MAGNA_PASSWORD_CHECK_COMPROMISED`, true). Use `PasswordRules::defaults()` in any plugin form that sets a password; never hand-roll `min:8`.
- Hashing (`config/hashing.php`): driver `HASH_DRIVER` default `argon2id` (`ARGON_MEMORY` 65536, `ARGON_THREADS` 1, `ARGON_TIME` 4); bcrypt rounds `BCRYPT_ROUNDS` 12; `rehash_on_login` true. The installer writes `HASH_DRIVER=bcrypt` when PHP lacks Argon2id. Always hash through `Hash::make()`/model casts.

---

## 4. API security summary

Credentials, key pairs and bearer tokens are documented in [api-credentials-and-app-connections.md](api-credentials-and-app-connections.md). Protections applied by core:

| Protection | Where | Behaviour |
|---|---|---|
| Scope check | `magna.api[:scope]` (`MagnaApiMiddleware`) and `magna.api.key[:scope]` (`ApiKeyMiddleware`) | scope `management` rejects delivery credentials, scope `delivery` rejects management credentials, empty scope accepts either. 403 messages: `A management-scope token is required for this endpoint.` / `A delivery-scope token is required for this endpoint.` |
| Missing/invalid/expired token | same | 401 `Missing or invalid API token.` / `API token has expired.` |
| Sanctum abilities | `MagnaApiMiddleware` | token must also `can($requiredScope)`, else 403 `This token's abilities do not include "{scope}".` |
| Per-credential rate limit | `RespondsToApiClients::rateLimited()` | key `api_token:{id}`, 60-second window; exceeded -> 429 `{"message":"Too many requests."}` with `Retry-After`. Limit = token `rate_limit_per_minute`, else `magna.token_rate_limit.management` (120) or `.delivery` (1000) |
| Suspended user | `MagnaApiMiddleware` | 401 `This account is suspended.`; tokens are also revoked when an account is suspended |
| Management cross-origin deny | `DenyManagementCrossOriginMiddleware`, applied to the whole `/api/v1` management route group in `AuthServiceProvider` | any `Origin` header that is not the request's own origin gets 403 `{"message":"Cross-origin requests are not permitted on the management API."}`. Delivery routes use `config/cors.php` instead and must not use this middleware |
| Token management routes | `/api/v1/tokens` (`POST`, `GET`, `DELETE /{id}`) under `magna.api:management` | delivery tokens cannot mint tokens |
| Token revocation | 2FA disable and password reset delete the user's tokens | |
| Security headers | `SecurityHeadersMiddleware` is on the `api` group | section 1.1 |

Token-authenticated API limiting is the per-credential limiter above (no `throttle:` middleware was found on the token routes). A new plugin API route must use `magna.api` with an explicit scope; never leave a management mutation without the `management` scope.

---

## 5. Installer and first run

Source: `src/Magna/Install` (`routes.php`, `Http/InstallController.php`, `Installer`, `Requirements`, `EnvWriter`, `DatabaseInstaller`, `Http/Middleware/*`).

### 5.1 Routes

| Method | URI | Middleware | Purpose |
|---|---|---|---|
| GET | `/install` | `web`, `EnsureNotInstalled`, `throttle:30,1` | step 1: requirements; mints and shows the install token |
| GET | `/install/site` | same | step 2: site form; needs query/field `install_token` matching the stored token |
| POST | `/install/site` | same | writes site `.env` keys |
| GET | `/install/database` | same | step 3 form |
| POST | `/install/database` | same | probes the connection, writes DB `.env` keys, migrates, seeds roles |
| GET | `/install/account` | same | step 4 form (redirects to step 3 if tables/roles are missing) |
| POST | `/install/account` | same | creates the super-admin, writes the lock |
| GET | `/install/complete` | `web` only | success screen; 404 once more than 15 minutes have passed since install |

`EnsureNotInstalled` does `abort_if(Installer::isInstalled(), 404)`. `RedirectIfNotInstalled` (in the web group) redirects every non-`/install` request to `/install` until installed. Inventory route lists filter on `/install`: unrelated routes such as `/licensing/install` are not part of the wizard.

### 5.2 Wizard steps and checks

1. **Requirements** (`Requirements::check()`): required: PHP >= 8.3.0, extensions `pdo`, `mbstring`, `openssl`, `ctype`, `fileinfo`, `curl`, `dom`, `tokenizer`; `storage/`, `bootstrap/cache/` and the `.env` file writable. Recommended (never block): core files writable (one-click updates), Argon2id, `intl`, `gd`, `zip`, HTTPS, Redis. Continue is enabled only when `requiredPass()` holds.
2. **Site**: validates `name` (max 100), `url` (http/https), optional `production`. Writes `APP_NAME`, `APP_URL`, `APP_ENV` (`production` or `local`), `APP_DEBUG` (`false` / `true`).
3. **Database**: `driver` in `sqlite`, `pgsql`, `mysql`, `mariadb`; host/port/database/username required except for SQLite. Probes via a `magna` connection (`getPdo()`); failures give friendly messages. SQLite path must end in `.sqlite`, live under the base path and outside `public/`, else the default `database/database.sqlite` is used. Then writes `DB_CONNECTION` and (SQLite) `DB_DATABASE`, or (server DBs) `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`; writes `HASH_DRIVER=bcrypt` if Argon2id is unavailable; clears cached config; runs `migrate --force` and `db:seed --class=Database\Seeders\RoleSeeder --force`.
4. **Account**: `name`, `email`, `password` (min 12, confirmed). Creates the user (status active) and `assignRole('super-admin')`, calls `Installer::markInstalled()`, runs `storage:link --force` (failure ignored), and after the response sends an update check-in (failure ignored). The installer's password rule is `min:12` only; it does not use `PasswordRules`.
5. **Complete**: redirect to `/install/complete`.

`APP_KEY` is generated by `InstallServiceProvider` on boot when absent (written to `.env` via `EnvWriter`).

### 5.3 What the installer writes and how it is locked

- `.env` keys (by name): `APP_KEY`, `APP_NAME`, `APP_URL`, `APP_ENV`, `APP_DEBUG`, `DB_CONNECTION`, `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`, optionally `HASH_DRIVER`. Path from `magna.install.env_path` (default `base_path('.env')`). `EnvWriter` replaces existing keys in place, appends new ones, and quotes values that contain special characters.
- Lock file: `config('magna.install.lock_path')`, default `storage/app/magna-installed.json` (JSON with `version` and `installed_at`). `Installer::isInstalled()` is true when the file exists. Env `MAGNA_INSTALLED` (`magna.installed_override`) short-circuits the check in either direction; it exists for tests and must not be set to false/unset-by-accident in production.
- Install token: `storage/app/magna-install-token` (48 hex chars, mode 0600), created when `/install` is loaded and deleted by `markInstalled()`. The wizard session flag `magna_install_verified` is required for every POST.
- An install record (`InstalledFootprint`) of delivered core paths is written best-effort; it feeds the updater.
- After install every `/install*` route except `/install/complete` returns 404, and `complete` 404s after 15 minutes. Installer re-entry requires deleting the lock file (filesystem access) or setting `MAGNA_INSTALLED=false`.
- There is **no artisan install command** (`magna:install` is not registered) and no non-interactive env-file install. Automation must pre-write `.env`, run `php artisan migrate --force` and seed `Database\Seeders\RoleSeeder`, create the super-admin user, and write the lock file itself, or drive the wizard over HTTP.

### 5.4 What a plugin author must know

- Nothing of yours runs before install: `Installer::isInstalled()` gates plugin booting, so a fresh unzip never queries the `plugins` table. Boot code must not assume a database; anything that touches the DB in a service-provider `register()`/`boot()` must be wrapped for the DB-less case (`ForceHttpsMiddleware` and `AuthServiceProvider` both catch `Throwable` and fail open).
- Never add routes under `/install` or depend on the installer being reachable.
- Do not read `.env` or write it from plugin code; use settings or config.

---

## 6. Backups and restore

Source: `src/Magna/Backup`, `src/Magna/Settings/BackupSettings.php`, `src/Magna/Admin/Pages/BackupSettingsPage.php` (page "Backup Manager", group System), `src/Magna/Admin/Resources/BackupResource.php` (history). Engine: `spatie/laravel-backup` (`^10.3`), driven entirely by `BackupSettings` at run time, not `config/backup.php`. Summary of the plugin-facing rules is in [platform-services.md](platform-services.md) "Backup"; this section is the integrator reference.

### 6.1 `BackupSettings` (`Magna\Settings\BackupSettings`)

| Field | Type / default | Notes |
|---|---|---|
| `enabled` | bool `false` | schedule only; manual runs work regardless |
| `disk` | string `'local'` | primary destination: `server` (private folder `storage/app/backups`, disk `magna_backups`), `local` (media disk), `public` (web-accessible local), `s3`, `s3-like` |
| `s3_key`, `s3_bucket`, `s3_region`, `s3_url` | `?string` | primary S3 fields |
| `s3_secret` | `?string` **secret** | `#[Secret]` |
| `secondary_disk` | `?string` | offsite copy; `null` = none |
| `secondary_s3_key`, `secondary_s3_bucket`, `secondary_s3_region`, `secondary_s3_url` | `?string` | |
| `secondary_s3_secret` | `?string` **secret** | |
| `encryption_password` | `?string` **secret** | ZipArchive AES-256 for the archive; required when either disk is `s3`/`s3-like` |
| `size_warning_mb` | `?int` | alert-only size threshold |
| `frequency` | string `'daily'` | `daily`, `weekly`, `custom_cron` |
| `cron_expression` | `?string` | used when `frequency = custom_cron` |
| `run_at` | string `'02:00'` | `H:i` in app timezone, for daily/weekly |
| `retention_count` | int `7` | |
| `retention_days` | int `30` | |
| `include_database`, `include_files`, `include_config` | bool `true` | at least one must be on |
| `notify_emails` | `array<int,string>` | success/failure/size-warning mail recipients |
| `excluded_tables` | `array<int,string>` | tables left out of the dump when `include_database` |

Guards (`BackupService::run()` throws `BackupConfigurationException`): nothing selected to back up; primary or secondary destination equals the media disk (checked at save and re-checked at run time); secondary equals primary; encryption required but `encryption_password` blank. Secrets are `#[Secret]` fields: never log or print them.

### 6.2 Run, schedule, retention

| Item | Behaviour |
|---|---|
| `php artisan magna:backup:run` | no args/options; dispatches `RunBackupJob(BackupRun::TYPE_SCHEDULED, null)` with current settings |
| `php artisan magna:backup:prune` | no args/options; keeps at least the newest successful run; prunes a successful run only if it is both beyond `retention_count` (min 1) **and** older than `retention_days` (min 1); deletes the primary archive then the row (a failed delete does not block row removal; the secondary copy path is not deleted by this command, not verified further) |
| Scheduler | registered by `BackupServiceProvider`: `magna:backup:run` every minute guarded by `BackupSchedule::isDueNow()`; `magna:backup:prune` daily. A real cron entry for `schedule:run` is required |
| `BackupSchedule::isDueNow()` | false unless `enabled`; `custom_cron` evaluates `cron_expression` (invalid/blank = never); daily/weekly fire when the clock matches `run_at` and the last scheduled run is not the same day (daily) or at least 7 days old (weekly) |
| `RunBackupJob` | queued, `$timeout = 1800`; takes cache lock `magna.backup.run.lock` (second concurrent run is skipped with progress `rejected`); creates the `BackupRun`, calls `BackupService::run()`, records the outcome through `BackupRunOutcomeRecorder`, sends mail to `notify_emails` and an admin-bell notification |
| Notifications | `BackupSucceededNotification`, `BackupFailedNotification`, `BackupSizeWarningNotification` (to `notify_emails`; size warning only when `size_warning_mb` is set and exceeded) |
| `BackupRun` model | table of runs: `type` (`TYPE_SCHEDULED='scheduled'`, `TYPE_MANUAL='manual'`), `status` (`STATUS_PENDING`, `STATUS_RUNNING`, `STATUS_SUCCESS`, `STATUS_FAILED`), `disk`, `secondary_disk`, `path`, `secondary_path`, `size_bytes`, `started_at`, `finished_at`, `triggered_by`, `error_message`, `meta` |

Queue workers must run for backups and restores (they are queued jobs).

### 6.3 Archive contents and database dump

- File name `Y_m_d_His.zip` inside the Spatie backup-name directory on each destination (the secondary gets the same relative path).
- Files (`include_files`): the application base path, excluding `node_modules`, `storage/framework`, and every `vendor/` subdirectory except those belonging to installed plugins (`VendorSelection`). Local backup destination directories are excluded automatically. Spatie writes relative names. No `.env`-specific exclusion was found in `BackupService`: treat every archive made with `include_files` as containing secrets and protect it accordingly.
- Config (`include_config`): `magna-config-export/magna-settings-export.json` under `storage/app`, containing every settings group with secrets masked.
- Database (`include_database`): one dump of the **default connection** (`database.default`) produced by Spatie's db-dumper (`mysql`/`mariadb` -> `mysqldump`, `pgsql` -> `pg_dump`, `sqlite` -> sqlite dump; the matching client binaries must be installed and on `PATH`). The dump lands in the archive under `db-dumps/*.sql`. `excluded_tables` is applied via the connection's `dump.exclude_tables`. Per-driver dumper behaviour is Spatie's; Magna adds no driver-specific dump code.
- Encryption: when `encryption_password` is set the zip uses AES-256 (`backup.backup.encryption = aes256`); otherwise none. Both config keys are reset on every run.

### 6.4 Download route and permissions

| Permission | Grants |
|---|---|
| `backup.view` | see backup run history (resource list) |
| `backup.manage` | change settings, run manual backups, download archives |
| `backup.restore` | restore or import (overwrites live database and `storage/app`) |

Route `GET /_backups/{backupRun}/download` (name `magna.backup.download`), middleware `web`, `auth`, `can:backup.manage`. The controller returns 404 unless the run's `status` is `success` and the chosen copy exists; `?copy=secondary` selects the secondary copy; it streams from the stored disk with `basename($path)` as the file name. It is not wrapped in `EnsureTwoFactorEnrolled` and has no throttle.

### 6.5 Restore and import

- Entry points (admin only): the Restore action on a successful run in the history table, and "Import backup" (upload, up to 5 GB, plus optional archive password) on the Backup Manager page. Both are visible only when the user `isSuperAdmin()` **and** holds `backup.restore`, and require typing `RESTORE`. They dispatch `RestoreBackupJob`. There is no CLI restore command and no plugin-facing contract; never dispatch a restore from plugin code.
- `RestoreBackupJob`: timeout 1800, lock `magna.backup.restore.lock`. Sequence: extract and validate the archive (`RestoreService`: uncompressed size cap 50 GiB, `ZipEntryGuard` rejects unsafe entry names and symlinks) -> `php artisan down --retry=60` -> restore database -> restore files -> `php artisan up`. Imported archive passwords are held in cache for 30 minutes encrypted, pulled once; the uploaded archive is deleted afterwards. Audit actions: `backup.restored`, `backup.restore_failed`.
- Database restore uses the **default connection's driver**: `sqlite` -> `sqlite3 <db file>`; `mysql`/`mariadb` -> `mysql -h -P -u <db>` with `MYSQL_PWD` in the process environment; `pgsql` -> `psql -h -U -d -f <dump>` with `PGPASSWORD`. The `mysql`, `psql` or `sqlite3` binary must be installed. The `psql` command passes no port argument. Other drivers throw `unsupportedDriver`. Only the first `db-dumps/*.sql` file is applied.
- Files restore copies only `storage/app` from the archive over the live `storage/app`. It never restores code, `vendor/`, migrations or `.env`.
- Failure semantics: if it fails before the database was touched the site is brought back up; **if it fails after the database was touched the instance is deliberately left in maintenance mode** until an operator resolves it manually. There is no automated database rollback.

### 6.6 Rules for backup integrators

Keep plugin state in the database or on configured disks so it is included; do not store state in unmanaged paths. After a restore, run `php artisan magna:core:status` and clear caches as needed.

---

## 7. Core updater (pointer plus gaps)

Flow, preflight, run states and commands are documented in [plugin-runtime-and-distribution.md](plugin-runtime-and-distribution.md) section 10 (10.3 flow, 10.4 commands). Additional integrator facts:

| Command | Arguments / options |
|---|---|
| `magna:core:status` | `--config` |
| `magna:core:resume` | none |
| `magna:core:rollback` | `[run]` (optional run id) |
| `magna:core:repair` | `--archive=`, `--sha256=` |

Events (listen with a normal Laravel listener):

| Event | Constructor | When |
|---|---|---|
| `Magna\Updater\Events\CoreUpdated` | `string $from`, `string $to` | dispatched by `PluginUpgradeHooks` after each enabled plugin's migrations and `upgrade($from,$to)` hook have run; a throwing plugin is reported, not fatal |
| `Magna\Updater\Events\CoreUpdateFailed` | `string $from`, `string $to`, `string $reason`, `bool $rolledBack` | dispatched by the rollback and the finalizer; core's `NotifyCoreUpdateFailed` listener alerts admins |

Maintenance window: `MaintenanceWindow::enter($secret)` runs `php artisan down --retry=15` (with `--secret` so the admin who started the update keeps access); `leave()` runs `php artisan up` and never throws (on failure it logs `run php artisan up`). Plugin code that runs during an update must tolerate maintenance mode and must not call `up`/`down` itself.

Config `magna.updater.allow_unsigned_checksum` (env `MAGNA_UPDATER_ALLOW_UNSIGNED_CHECKSUM`) is true only for a literal boolean `true`; by default a core update is refused unless its checksum carries a valid signature. Never enable it on a production site that talks to the normal update hub.

---

## Rules for agents

- Treat the security headers in section 1.1 as the baseline for every web/api response; set a response-level header (not a global override) when your route needs a different `X-Frame-Options` or `Content-Security-Policy`.
- Never assume the admin CSP allows inline or third-party resources: serve your JS/CSS from your own origin, never hotlink fonts/scripts/images, never call foreign origins from the browser; proxy server-side.
- Put every authenticated plugin route behind the panel or `['web','auth','magna.two-factor-enrolled']`; never hand-roll login, TOTP or recovery codes; use `LoginThrottle` and `PasswordRules::defaults()` for custom sign-in or password forms.
- Never read, log or serialise `two_factor_secret`, `two_factor_recovery_codes`, `BackupSettings` secrets or any `#[Secret]` setting value.
- Add a `throttle:` middleware to every route you add that mutates auth state or accepts a credential or code; use the same shape as section 3.1.
- Protect API routes with `magna.api:<scope>` (or `magna.api.key:<scope>`); management mutations require scope `management`; delivery routes use CORS config, management routes use `DenyManagementCrossOriginMiddleware`.
- Behind a proxy, set `TRUSTED_PROXIES` to an explicit list (avoid `*`) and list extra hostnames in `MAGNA_TRUSTED_HOSTS`; otherwise throttling and audit see the wrong IP.
- Do not write code that depends on the installer: nothing runs pre-install, DB-less boot must not fail, and there is no `magna:install` command. Never create `/install*` routes or set `MAGNA_INSTALLED` in production.
- Do not trigger or script backup restores from plugin code; grant `backup.restore` only to super-admins who need it; protect archives with `encryption_password` and a private destination, never the `public` disk.
- Keep plugin state in the database or configured disks so backups cover it; do not rely on file restore for anything outside `storage/app`.
- During a core update expect maintenance mode; listen to `CoreUpdated` for post-update work and never call `down`/`up` yourself.
- Never put `blocks.raw_html` in a default role for untrusted editors.
