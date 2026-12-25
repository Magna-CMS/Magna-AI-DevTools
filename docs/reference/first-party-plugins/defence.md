# Magna Defence plugin (`magna/defence`)

> Written against Magna core 1.7.x (SDK 1.9.x).

Integration surface of the first-party **Magna Defence** security plugin: captcha (Cloudflare Turnstile) for the admin login and any plugin form that opts in, login checks (IP and country access lists, captcha), an event log, alerting, and optional reporting to a configured hub URL. This document covers only how to configure it, what it exposes, and what other plugins can hook. It deliberately gives no thresholds, rule internals or evasion guidance. Generic mechanics of the captcha/login-check seam are in [`../platform-services.md`](../platform-services.md) ("Auth: login checks and captcha"); form usage is in [`../frontend-forms-and-i18n.md`](../frontend-forms-and-i18n.md).

Source of truth: `plugins-dev/magna/defence/` (`magna.json`, `src/DefencePlugin.php`, `routes/api.php`, `src/DefenceSettings.php`, `src/Events/*`, `src/Captcha/*`, `src/Console/*`), SDK `src/Contracts/{CaptchaProvider,CaptchaSurface,LoginCheck,RegistersWebhookEvents}.php`.

## 1. Manifest facts

| Key | Value |
|---|---|
| name / version | `magna/defence` / `1.0.4` (display "Magna Defence"); license `proprietary` |
| entry | `Magna\Defence\DefencePlugin` |
| compat | `magna: ^1.0`, `php: ^8.3` |
| provides | `settingsPages`, `adminResources`, `loginChecks`, `captchaSurfaces`, `commands`, `webhookEvents` |
| uninstall | tables `defence_events`, `defence_login_devices`, `defence_file_baseline`; settings group `defence` |

Permissions:

| Key | Gates |
|---|---|
| `defence.manage` | `DefenceSettingsPage` (settings); also referenced by `DefenceDashboardPage` |
| `defence.reports` | `DefenceDashboardPage`, `SecurityAuditPage`, `DefenceEventResource`, and the console JSON/export endpoints |

Defence is optional by design: baseline protections (brute-force lockout, two-factor, password rules, CSP) live in core, so disabling the plugin degrades to "no captcha", not to "no brute-force protection". An operator-only config kill switch (`defence.disabled` in `config/defence.php`) exists as a lock-out escape hatch; it is not a settings-screen option.

## 2. SDK contracts implemented

`DefencePlugin extends Plugin implements HandlesPersonalData, RegistersAdminResources, RegistersCaptchaSurfaces, RegistersCommands, RegistersLoginChecks, RegistersSettingsPages, RegistersWebhookEvents`.

| Contract | Contribution |
|---|---|
| `RegistersLoginChecks::loginChecks()` | `IpAccessLoginCheck`, `GeoAccessLoginCheck`, `Captcha\Checks\AdminLoginCheck` (surface `magna.admin.login`, `FailMode::Open`) |
| `RegistersCaptchaSurfaces::captchaSurfaces()` | `magna.admin.login` ("Admin panel sign-in", keypair `Admin`) and `defence.challenge` ("Auto-block challenge page", keypair `Admin`), group "Magna CMS" |
| `RegistersWebhookEvents::webhookEvents()` | the 15 `defence.*` keys (section 3.3) |
| `RegistersCommands::commands()` | 14 `magna:defence:*` commands (section 5) |
| `RegistersSettingsPages::settingsPages()` | `DefenceDashboardPage`, `DefenceSettingsPage`, `SecurityAuditPage` |
| `RegistersAdminResources::adminResources()` | `DefenceEventResource` |
| `HandlesPersonalData` | `exportPersonalData` / `erasePersonalData` for the event log (keyed by actor) |

`CaptchaProvider` binding: `register()` binds `Magna\Contracts\CaptchaProvider` to `TurnstileProvider` (singleton). If **another** plugin has already bound a real provider, Defence throws `BindingConflictException` and is auto-disabled by core, rather than silently replacing an active security provider. Only one real captcha provider can be active; do not ship a second one alongside Defence.

Runtime wiring (informational): global middleware for request inspection and forensics; route-group middleware on `web` and `api` for per-source controls; `Login` / `Failed` listeners for new-device and failed-sign-in alerts; a listener on `CaptchaFailed` that records an event.

## 3. What Defence provides to other plugins and themes

### 3.1 Captcha for your own form (the main integration)

1. Declare a surface from your plugin (`RegistersCaptchaSurfaces`):

```php
public function captchaSurfaces(): array
{
    return [new \Magna\Contracts\CaptchaSurface(
        key: 'acme.portal.login',          // lowercase dotted; becomes a toggle in Defence settings
        label: 'Portal sign-in',
        group: 'Acme',
        keypair: \Magna\Contracts\CaptchaKeypair::Portal, // Admin or Portal keypair
        defaultEnabled: true,
    )];
}
```

2. Validate server-side with core's rule (it passes silently when no provider is active):

```php
use Magna\Auth\Captcha\Rules\Captcha;
$request->validate(['captcha_token' => ['nullable', 'string', new Captcha('acme.portal.login')]]);
```

3. For SPA/JSON clients, read the public per-surface config (section 6) and render the Turnstile widget with the returned `site_key` and `action`; send the solved token as `captcha_token`.

Per-surface on/off is the `captcha_surfaces` setting (map of surface key to boolean); enforcement is always server-side in the provider, never client state. The Turnstile `action` for a surface is the lowercased key with characters outside `[a-z0-9_-]` replaced by `_`, truncated to 32 characters (`TurnstileAction::for`).

### 3.2 Events other plugins can listen to

| Event | Payload |
|---|---|
| `Magna\Defence\Events\CaptchaFailed` | `string $surface, string $provider, ?string $ip, array $errorCodes, ?string $hostname, ?string $action, string $type, string $severity, ?string $identity` |
| `Magna\Defence\Events\CaptchaPassed` | `string $surface, string $provider, ?string $ip, ?string $hostname, ?string $action` |

Listening is read-only observation. Do not react to these events by relaxing any control.

### 3.3 Webhook events (via the core webhook subsystem)

Registered through `RegistersWebhookEvents` (`DefenceWebhookEvents::keys()`): `defence.attack_detected`, `defence.ip_blocked`, `defence.firewall_blocked`, `defence.new_device`, `defence.exfil_mass_read`, `defence.exfil_export`, `defence.enumeration`, `defence.admin_action`, `defence.scrape_enumeration`, `defence.honeypot`, `defence.credential_stuffing`, `defence.session_anomaly`, `defence.autoblock`, `defence.reputation_hit`, `defence.exfil_canary`. Only high-signal event types are fanned out; captcha failures and learning-mode entries are not. Payloads carry `type`, `severity`, `surface` and hashes only (no raw IP or email). See [`../events-and-hooks.md`](../events-and-hooks.md).

### 3.4 Event recorder

`Magna\Defence\Events\DefenceEventRecorder` (container-resolvable) exposes:

```php
public function record(
    string $type, string $severity, ?string $surface = null, ?string $ip = null,
    ?string $identity = null, string $provider = 'defence', array $errorCodes = [],
): void
```

It stores a row in `defence_events` with the IP and identity as keyed hashes (`EventHasher`), truncates free-text fields, never throws, and is volume-limited, so excess events are dropped. A plugin may record its own security-relevant events through it (guard on `class_exists`); it must not rely on every call being stored.

### 3.5 Login checks

Implement `Magna\Contracts\LoginCheck` and return it from `RegistersLoginChecks::loginChecks()` to add a check to a login surface; a check denies by throwing `Illuminate\Validation\ValidationException`. `FailMode::Open` lets login continue when the check itself errors (appropriate for captcha); `FailMode::Closed` denies (appropriate for exclusion lists). Defence's own checks run exclusion lists before captcha so a refused source never costs a verification.

### 3.6 Blade / blocks / content types

No blocks, dynamic tags or content types. The admin login uses the view `defence::captcha.widget`; plugins do not include it directly.

## 4. Settings

Class `Magna\Defence\DefenceSettings`, group `defence`, edited at `defence` (needs `defence.manage`). About 100 typed fields; full list: `php bin/render-table.php <inventory.json> settings --origin=plugin:defence`. By area (field names only; defaults and numeric thresholds are intentionally not reproduced here):

| Area | Fields (prefix) | Notes |
|---|---|---|
| Captcha | `captcha_enabled` (master switch), `captcha_provider` (only `turnstile`), `captcha_admin_site_key`, `captcha_portal_site_key`, `captcha_allowed_hostnames`, `captcha_surfaces`, `captcha_widget_mode`, `captcha_send_remoteip` | `captcha_admin_secret` and `captcha_portal_secret` are **secret** |
| Access lists | `ip_rules_enabled`, `ip_allowlist`, `ip_denylist`, `geo_rules_enabled`, `geo_country_header`, `geo_allowlist`, `geo_denylist`, `geo_site_wide` | admin-login scope unless `geo_site_wide` |
| Alerts | `login_alerts_enabled`, `attack_alerts_enabled`, `security_alert_email`, `digest_enabled`, `digest_frequency` | |
| Integrity / CVE | `integrity_enabled`, `integrity_paths`, `cve_enabled`, `composer_lock_hash` | |
| Outbound monitor | `dlp_enabled`, `dlp_mode` (`learn`/`enforce`), `dlp_allowlist` | |
| Hub reporting | `hub_enabled`, `hub_url`, `hub_site_id`, `hub_secret` | `hub_secret` is **secret** |
| Detection features | `firewall_*`, `traffic_*`, `rate_limit_*`, `exfil_*`, `export_watch_*`, `query_watch_*`, `admin_audit_*`, `scrape_*`, `honeypot_*`, `credential_stuffing_*`, `session_anomaly_*`, `baseline_*`, `reputation_*`, `canary_enabled` | each has an enable flag; several have a learn/observe vs enforce mode; `reputation_feed_url` is an outbound URL |
| Edge / identity | `trusted_edge`, `edge_ip_header`, `neverblock_ips` | set `trusted_edge` only when the origin is genuinely reachable only through that edge |
| Hardening | `headers_enabled`, `header_*`, `hsts_*`, `security_txt_enabled`, `security_txt_contact`, `login_guard_token` | |
| Retention | `event_retention_days`, `session_history_retention_days`, `exfil_event_retention_days`, `ban_ttl`, `traffic_aggregate_ttl` | |
| Emergency | `panic_mode`, `panic_expires_at` | banner shown on every admin page while active |
| Keys | `event_hash_key` | **secret**: HMAC key for hashing IP/identity in the log |

Secret fields (encrypted settings store): `captcha_admin_secret`, `captcha_portal_secret`, `hub_secret`, `event_hash_key`. Never print, log, commit or paste them. Note: `login_guard_token` and the verification site keys are not marked secret in the settings class.

Recommended rollout: every blocking feature has a learn/observe mode; enable it first, review the event log, then enforce.

### Optional hub reporting

When `hub_enabled` is on and a hub URL and secret are configured, the plugin periodically POSTs a signed summary of this install's security events to that URL. It is optional, off by default, and configured only in settings; no hub address or credential belongs in code, config files or docs.

## 5. CLI commands and schedule

| Command | Arguments | Options | Description |
|---|---|---|---|
| `magna:defence:status` | | | Show the current captcha configuration |
| `magna:defence:enable` / `magna:defence:disable` | | | Turn captcha on/off (database setting) |
| `magna:defence:test-captcha` | `surface` | | Report whether captcha would challenge a surface |
| `magna:defence:scan` | | | Scan executable files against the integrity baseline |
| `magna:defence:baseline` | | | Capture a file-integrity baseline |
| `magna:defence:baseline-scan` | | | Compare the last hour with the learned event-rate baseline |
| `magna:defence:cve-scan` | | | Check installed packages for known vulnerabilities (composer audit) |
| `magna:defence:audit-snapshot` | | | Record a daily security-audit score |
| `magna:defence:digest` | | | Email a security digest |
| `magna:defence:hub-report` | | | Send the signed summary to the configured hub |
| `magna:defence:reputation-refresh` | | | Refresh the IP reputation feed |
| `magna:defence:purge-events` | | | Delete events past retention |
| `magna:defence:unban` | `[ip]` | `--all` | Lift auto-response IP bans |

Scheduled by the plugin (via the scheduler): purge-events 02:30, scan 03:00, cve-scan Mondays 04:00, reputation-refresh 05:00, audit-snapshot 06:00, hub-report 06:30, digest 07:00, baseline-scan hourly. Queued jobs: `RunBaselineJob`, `RunIntegrityScanJob` (600 s timeout). Notifications: attack, CVE, integrity, new sign-in, digest, test.

## 6. HTTP routes

| Method | URI | Name | Auth / limits |
|---|---|---|---|
| GET | `/api/v1/defence/captcha/config?surface=` | `defence.captcha.config` | public, `throttle:60,1`. Returns `{"enabled":false}` for a disabled, unknown or missing surface (indistinguishable by design), else `{"enabled":true,"provider","site_key","action"}`; `Cache-Control: public, max-age=300`. Only the public site key is returned |
| GET / POST | `/defence/challenge` | `defence.challenge.show` / `.verify` | web group (session + CSRF); the interstitial an auto-blocked source is sent to; the return target is reduced to a local path and query |
| GET | `/.well-known/security.txt` | `defence.security-txt` | 404 unless `security_txt_enabled` |
| GET | `/defence/canary/{token}` | `defence.canary` | public attribution pixel; serves a 1x1 GIF always, records only when enabled |
| GET | configured honeypot paths | (none) | registered at boot from `honeypot_paths` only when enabled |
| GET | `/defence/console/assets/console.{css,js}` | `defence.console.asset.*` | plugin's own static assets |
| GET | `/defence/console/delta`, `/hour-events`, `/export` | `defence.console.*` | `web`, `auth`, `can:defence.reports`, `throttle:30,1` |

The plugin's `routes/api.php` is mounted by core at `/api/v1/defence`; the plugin must not mount it again.

## 7. Admin

Navigation group "Magna Defence": pages `defence-dashboard` (needs `defence.reports`), `defence` (settings), `defence-audit` (needs `defence.reports`); resource `defence-events` (`DefenceEventResource`, read-only list)(widget class `DefenceOverviewWidget` exists; its registration was not verified). A panel-wide banner appears while panic mode is on.

## 8. Database tables

Created by migrations: `defence_events` (hashed IP and identity, `type`, `severity`, `surface`, `country`, `metadata`), `defence_login_devices` (per-user device hashes), `defence_file_baseline`, `defence_audit_snapshots`, `defence_ip_rules`. The manifest `uninstall.tables` lists only the first three; `defence_audit_snapshots` and `defence_ip_rules` are not in that list.

## 9. Extending correctly

- Protect your form with a surface plus core's `Captcha` rule; never roll your own Turnstile verification.
- Treat Defence as optional: `class_exists` guards, and a form must work (unprotected) when it is absent.
- Consume `defence.*` webhooks in your SIEM rather than reading `defence_events` directly.
- Attach the `Captcha` rule only to routes that already have route-level throttling.

## Rules for agents

- Never print, log, commit or document real values of `captcha_*_secret`, `hub_secret`, `event_hash_key`, or any hub address.
- Never write code or instructions that disable, weaken or route around captcha, bans, access lists, integrity scans or hub reporting; changing those is an operator action in settings or the CLI.
- Never register a second `CaptchaProvider` next to Defence.
- Do not branch on captcha provider internals or error codes; treat verification as pass/fail.
- Use a learn/observe mode first for any blocking feature, and say so when suggesting settings.
- Set `trusted_edge` only when the origin is reachable solely through the trusted edge.
- Do not store raw IPs or emails in events you record; pass identity values only to `DefenceEventRecorder::record`, which hashes them.
- Treat only the events, webhook keys, surfaces and contracts above as the integration surface; Defence tables and internal classes are not stable API.
