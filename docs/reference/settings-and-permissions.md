# Settings, Permissions and Config Catalogue

> Written against Magna core 1.7.x (SDK 1.9.x). Generated from `php bin/inventory.php <core>`; Source of truth: `src/Magna/Settings/*Settings.php`, plugin `Settings/` directories, `src/Magna/Auth/PermissionRegistry.php`, `database/seeders/RoleSeeder.php`, `src/Magna/Config/defaults/`.

This page is the *catalogue*: what exists. How to define and use a Settings class or permission is in `platform-services.md` (Settings, Auth sections) — read that first when writing code.

## 1. Settings classes

A Settings class extends `Magna\Settings\Settings`; each public typed property is one stored field (model `Magna\Settings\Setting`, one row of `group`/`key`/`value` per field, group = `Settings::group()`); `#[Magna\Settings\Attributes\Secret]` fields are encrypted at rest (`SettingValueCodec`, Laravel `Crypt`) and masked as `[secret]` by `toArray(maskSecrets: true)`. Defaults below are the property defaults in source (secrets never shown). Descriptions are the property doc comments where one exists.

Rules that apply to every class:
- Read with `SomeSettings::get()`, write by mutating properties then `->save()`. `save()` emits `Magna\Settings\Events\SettingsSaved(string $group)` (see `events-and-hooks.md`).
- Never read admin-editable configuration from `.env` or `config()` when a Settings class exists for it.
- Never log or return a `#[Secret]` field; use `toArray(maskSecrets: true)` for any API/log output.
- Only the groups `general`, `mail` and `storage` are reachable through the Management API (`GET/PUT /api/v1/manage/settings`, permissions `settings.view` / `settings.manage`); every other group is admin-UI or code only.

### 1.1 Core settings classes

#### `Magna\AccountCentre\AccountCentreSettings` — group `account_centre` (core)

| Field | Type | Default | Secret | Note |
|---|---|---|---|---|
| `connected` | bool | false |  |  |
| `accountName` | ?string | NULL |  | Cached for display only — the source of truth is the Magna Account Centre. |
| `accountEmail` | ?string | NULL |  |  |
| `token` | ?string | '[secret]' | yes | Bearer token presented on every authenticated call to Update Manager's account endpoints. |
| `connectedAt` | ?string | NULL |  |  |

#### `Magna\Admin\PanelSettings` — group `panel` (core)

| Field | Type | Default | Secret | Note |
|---|---|---|---|---|
| `admin_prefix` | bool | false |  | True when the panel answers at /admin and "/" belongs to the site. |

#### `Magna\Licensing\LicenseSettings` — group `license` (core)

| Field | Type | Default | Secret | Note |
|---|---|---|---|---|
| `entries` | ?string | '[secret]' | yes | JSON map of product slug => cached licence entry. See LicenseStore. |

#### `Magna\Settings\ApiSettings` — group `api` (core)

| Field | Type | Default | Secret | Note |
|---|---|---|---|---|
| `api_enabled` | bool | true |  | When false the delivery API returns 503 for all content requests. |
| `default_per_page` | int | 25 |  | Default number of entries returned per page when ?per_page is not specified. |
| `max_per_page` | int | 100 |  | Hard ceiling on ?per_page; requests above this are clamped silently. |

#### `Magna\Settings\BackupSettings` — group `backup` (core)

| Field | Type | Default | Secret | Note |
|---|---|---|---|---|
| `enabled` | bool | false |  |  |
| `disk` | string | 'local' |  |  |
| `s3_key` | ?string | NULL |  |  |
| `s3_secret` | ?string | '[secret]' | yes |  |
| `s3_bucket` | ?string | NULL |  |  |
| `s3_region` | ?string | NULL |  |  |
| `s3_url` | ?string | NULL |  |  |
| `secondary_disk` | ?string | NULL |  |  |
| `secondary_s3_key` | ?string | NULL |  |  |
| `secondary_s3_secret` | ?string | '[secret]' | yes |  |
| `secondary_s3_bucket` | ?string | NULL |  |  |
| `secondary_s3_region` | ?string | NULL |  |  |
| `secondary_s3_url` | ?string | NULL |  |  |
| `encryption_password` | ?string | '[secret]' | yes |  |
| `size_warning_mb` | ?int | NULL |  |  |
| `frequency` | string | 'daily' |  | daily \| weekly \| custom_cron |
| `cron_expression` | ?string | NULL |  |  |
| `run_at` | string | '02:00' |  | Time of day (H:i, app timezone) scheduled runs fire at, for daily/weekly frequency. |
| `retention_count` | int | 7 |  |  |
| `retention_days` | int | 30 |  |  |
| `include_database` | bool | true |  |  |
| `include_files` | bool | true |  |  |
| `include_config` | bool | true |  |  |
| `notify_emails` | array | '[array(0)]' |  |  |
| `excluded_tables` | array | '[array(0)]' |  |  |

#### `Magna\Settings\ContentSettings` — group `content` (core)

| Field | Type | Default | Secret | Note |
|---|---|---|---|---|
| `default_status` | string | 'draft' |  | Default status for newly created entries. |
| `revision_limit` | int | 50 |  | Maximum revisions retained per entry (older ones are pruned). |
| `autosave_interval` | int | 60 |  | Autosave interval in seconds for the block editor. |

#### `Magna\Settings\GeneralSettings` — group `general` (core)

| Field | Type | Default | Secret | Note |
|---|---|---|---|---|
| `site_name` | string | 'Magna CMS' |  |  |
| `site_tagline` | string | '' |  |  |
| `timezone` | string | 'UTC' |  |  |
| `default_locale` | string | 'en' |  |  |
| `registration_enabled` | bool | false |  |  |
| `favicon_path` | string | '' |  |  |
| `logo_path` | string | '' |  |  |
| `date_format` | string | 'Y-m-d' |  |  |
| `time_format` | string | 'H:i' |  |  |
| `first_day_of_week` | int | 1 |  |  |
| `currency` | string | '' |  |  |

#### `Magna\Settings\LocalizationSettings` — group `localization` (core)

| Field | Type | Default | Secret | Note |
|---|---|---|---|---|
| `available_locales` | array | '[array(1)]' |  | All locale codes the site supports, e.g. ['en', 'fr', 'de']. |
| `fallback_locale` | string | 'en' |  | Locale to fall back to when requested content is missing in the |
| `rtl_locales` | array | '[array(0)]' |  | Locale codes that use right-to-left text direction, e.g. ['ar', 'he']. |

#### `Magna\Settings\MailSettings` — group `mail` (core)

| Field | Type | Default | Secret | Note |
|---|---|---|---|---|
| `driver` | string | 'smtp' |  |  |
| `host` | string | 'localhost' |  |  |
| `port` | int | 25 |  |  |
| `username` | ?string | NULL |  |  |
| `password` | ?string | '[secret]' | yes |  |
| `encryption` | ?string | NULL |  |  |
| `from_address` | string | 'noreply@example.com' |  |  |
| `from_name` | string | 'Magna CMS' |  |  |
| `ses_key` | ?string | NULL |  |  |
| `ses_secret` | ?string | '[secret]' | yes |  |
| `ses_region` | string | 'us-east-1' |  |  |
| `mailgun_domain` | ?string | NULL |  |  |
| `mailgun_secret` | ?string | '[secret]' | yes |  |
| `mailgun_endpoint` | string | 'api.mailgun.net' |  | `api.eu.mailgun.net` for a domain created in the EU region. |
| `resend_key` | ?string | '[secret]' | yes |  |
| `postmark_token` | ?string | '[secret]' | yes |  |

#### `Magna\Settings\MediaSettings` — group `media` (core)

| Field | Type | Default | Secret | Note |
|---|---|---|---|---|
| `max_image_upload_bytes` | int | 20971520 |  | Maximum upload size in bytes for raster images (JPEG, PNG, GIF, WebP, AVIF). |
| `max_svg_upload_bytes` | int | 2097152 |  | Maximum upload size in bytes for SVG files. |
| `max_document_upload_bytes` | int | 52428800 |  | Maximum upload size in bytes for documents (PDF etc.). |
| `default_image_quality` | int | 90 |  | JPEG/WebP encoding quality used during ingest re-encoding (1–100). |
| `webp_enabled` | bool | true |  | Generate WebP conversion presets for uploaded raster images. |
| `avif_enabled` | bool | false |  | Generate AVIF conversion presets for uploaded raster images (best-effort; skipped if GD lacks libavif). |

#### `Magna\Settings\PerformanceSettings` — group `performance` (core)

| Field | Type | Default | Secret | Note |
|---|---|---|---|---|
| `cache_driver` | string | 'database' |  |  |
| `queue_connection` | string | 'database' |  |  |
| `redis_host` | string | '127.0.0.1' |  |  |
| `redis_port` | int | 6379 |  |  |
| `redis_password` | ?string | '[secret]' | yes |  |
| `redis_database` | int | 0 |  |  |
| `octane_server` | string | 'frankenphp' |  |  |

#### `Magna\Settings\SecuritySettings` — group `security` (core)

| Field | Type | Default | Secret | Note |
|---|---|---|---|---|
| `force_https` | bool | false |  | Redirect HTTP requests to HTTPS. Applied by ForceHttpsMiddleware on |
| `require_email_verification` | bool | false |  | Block access to all routes until the registered user confirms their |
| `session_lifetime` | int | 120 |  | Web session lifetime in minutes. Overrides config('session.lifetime') |

#### `Magna\Settings\StorageSettings` — group `storage` (core)

| Field | Type | Default | Secret | Note |
|---|---|---|---|---|
| `disk` | string | 'local' |  |  |
| `s3_key` | ?string | NULL |  |  |
| `s3_secret` | ?string | '[secret]' | yes |  |
| `s3_bucket` | ?string | NULL |  |  |
| `s3_region` | ?string | NULL |  |  |
| `s3_url` | ?string | NULL |  |  |

#### `Magna\Settings\UrlSettings` — group `url` (core)

| Field | Type | Default | Secret | Note |
|---|---|---|---|---|
| `frontend_url` | string | '' |  | Base URL of the frontend application (e.g. https://example.com). |
| `cdn_url` | string | '' |  | CDN base URL for public media files (e.g. https://cdn.example.com). |
| `preview_base_url` | string | '' |  | Base URL used to build entry preview links shown in the admin panel. |

#### `Magna\Themes\ThemeSettings` — group `theme` (core)

| Field | Type | Default | Secret | Note |
|---|---|---|---|---|
| `active` | ?string | NULL |  | vendor/name of the active theme, or null when none is active. |

### 1.2 First-party plugin settings classes

#### `MagnaCms\Blog\Settings\BlogSettings` — group `blog` (plugin:blog)

| Field | Type | Default | Secret | Note |
|---|---|---|---|---|
| `default_status` | string | 'draft' |  |  |
| `default_author_id` | ?string | NULL |  |  |
| `posts_per_page` | int | 15 |  |  |
| `default_locale` | string | 'en' |  | Default language for new posts; pre-selected in the builder's language picker. |
| `enable_scheduling` | bool | true |  |  |
| `enable_revisions` | bool | true |  |  |
| `max_revisions` | int | 20 |  |  |
| `auto_generate_slug` | bool | true |  |  |
| `allow_manual_slug` | bool | true |  |  |
| `permalink_pattern` | string | '/blog/{slug}' |  |  |
| `front_title` | string | 'Blog' |  |  |
| `front_description` | ?string | NULL |  |  |
| `front_layout` | string | 'list' |  | 'list' (one column of posts) or 'magazine' (lead stories, category sections, latest grid). |
| `autosave_interval` | int | 5 |  |  |
| `custom_fonts` | array | '[array(0)]' |  | User-uploaded fonts available in the editor's font pickers. Each entry: |
| `public_meta` | array | '[array(0)]' |  | Meta keys exposed through the delivery API. Custom fields are private by |
| `default_category_id` | ?int | NULL |  |  |
| `allow_empty_excerpt` | bool | true |  |  |
| `generate_reading_time` | bool | true |  |  |
| `enable_comments` | bool | true |  |  |
| `require_login_to_comment` | bool | false |  |  |
| `comment_moderation` | string | 'pending' |  | How new comments are handled: 'pending' (hold for moderation) or 'auto' (auto-approve). |
| `comments_close_after_days` | int | 0 |  | Auto-close comments this many days after publish. 0 = never close. |

#### `Magna\Docs\Settings\DocsSettings` — group `docs` (plugin:docs)

| Field | Type | Default | Secret | Note |
|---|---|---|---|---|
| `custom_domain` | string | '' |  | Custom domain for the docs frontend (e.g. docs.example.com). Empty = serve at /docs. |
| `site_name` | string | '' |  | Branding name shown in the docs header. Falls back to the CMS site_name when empty. |
| `logo_path` | string | '' |  | Path to the logo file (relative to the public disk). Falls back to the CMS logo. |
| `favicon_path` | string | '' |  | Path to the favicon file. Falls back to the CMS favicon. |
| `og_image_path` | string | '' |  | Path to the share image (public disk) used for og:image / twitter:image |
| `copyright_text` | string | '' |  | Copyright / footer text shown on the left of the docs footer. Empty = hidden. |
| `show_credit` | bool | true |  | Whether the footer shows the "Made with Magna Docs" credit link. On by |
| `editor_roles` | array | '[array(0)]' |  | Role handles that are allowed to create / edit docs pages. |

#### `Magna\Defence\DefenceSettings` — group `defence` (plugin:defence)

| Field | Type | Default | Secret | Note |
|---|---|---|---|---|
| `captcha_enabled` | bool | false |  | Master switch. Off = captcha never blocks (the null-provider behaviour). |
| `captcha_provider` | string | 'turnstile' |  | Active driver. Only 'turnstile' ships in v1. |
| `captcha_admin_site_key` | string | '' |  | Admin-panel keypair — public site key, embedded in the widget. |
| `captcha_admin_secret` | string | '[secret]' | yes | Admin-panel keypair — secret, server-side verification only. |
| `captcha_portal_site_key` | string | '' |  | Portal/public keypair — public site key. |
| `captcha_portal_secret` | string | '[secret]' | yes | Portal/public keypair — secret. |
| `captcha_allowed_hostnames` | array | '[array(0)]' |  | Exact hostnames Cloudflare may report a solved widget on. The load-bearing |
| `captcha_surfaces` | array | '[array(0)]' |  | Per-surface on/off, keyed by surface identifier (e.g. 'magna.admin.login'). |
| `captcha_widget_mode` | string | 'managed' |  | Turnstile widget appearance: 'managed', 'invisible' or 'interaction-only'. |
| `captcha_send_remoteip` | bool | false |  | Send the client IP to siteverify as `remoteip`. Off by default: behind a |
| `event_retention_days` | int | 90 |  | Days a defence_events row is kept before the purge command deletes it. |
| `ip_rules_enabled` | bool | false |  | Enforce the admin-login IP allow/deny lists below. |
| `ip_allowlist` | array | '[array(0)]' |  | IPs and CIDR ranges (IPv4/IPv6) permitted to reach the admin login. When |
| `ip_denylist` | array | '[array(0)]' |  | IPs and CIDR ranges always refused, checked before the allowlist. |
| `geo_rules_enabled` | bool | false |  | Enforce the admin-login country allow/deny lists using a trusted edge |
| `geo_country_header` | string | 'CF-IPCountry' |  | Request header carrying the ISO country code. Cloudflare sets CF-IPCountry. |
| `geo_allowlist` | array | '[array(0)]' |  | ISO 3166-1 alpha-2 country codes permitted to reach the admin login. When |
| `geo_denylist` | array | '[array(0)]' |  | ISO country codes always refused, checked before the allowlist. |
| `geo_site_wide` | bool | false |  | Apply the DENYLIST to every request, not only the admin login. The |
| `login_alerts_enabled` | bool | false |  | Email an account owner the first time a sign-in arrives from an address |
| `attack_alerts_enabled` | bool | false |  | Alert the security address when failed sign-ins from one source cross the |
| `attack_alert_threshold` | int | 10 |  | Failed attempts from one source, in five minutes, before one alert fires. |
| `security_alert_email` | string | '' |  | Where attack alerts are sent. Blank = record the event but send no email. |
| `digest_enabled` | bool | false |  | Email a daily roll-up of the event log to the security address. |
| `integrity_enabled` | bool | false |  | Scan executable files against the baseline (scheduled daily). |
| `integrity_paths` | array | '[array(2)]' |  | App-relative roots the scanner walks — kept to where an attacker actually |
| `cve_enabled` | bool | false |  | Check installed packages against known-vulnerability advisories via |
| `dlp_enabled` | bool | false |  | Watch where the app calls out; record requests to unapproved hosts. |
| `dlp_mode` | string | 'learn' |  | 'learn' records an unapproved host but allows the call; 'enforce' blocks it. |
| `dlp_allowlist` | array | '[array(0)]' |  | Hostnames the app is allowed to call. Matched on the host and its |
| `hub_enabled` | bool | false |  | Send a daily security summary of this install to a central hub. |
| `hub_url` | string | '' |  | Hub endpoint the signed summary is POSTed to. |
| `hub_secret` | string | '[secret]' | yes | Shared secret the report is HMAC-signed with. |
| `hub_site_id` | string | '' |  | Identifier for this install in the hub (e.g. the site domain). |
| `login_guard_token` | string | '' |  | When set, the admin login page 404s unless the request carries |
| `firewall_enabled` | bool | false |  | Inspect requests against the probe-path list and the rules below. |
| `firewall_mode` | string | 'learn' |  | 'learn' records a match but allows the request; 'enforce' returns 403. |
| `firewall_blocked_paths` | array | '[array(0)]' |  | Extra path substrings to flag, on top of the built-in probe list |
| `firewall_blocked_agents` | array | '[array(0)]' |  | User-agent substrings to flag (case-insensitive) — bad bots and scanners. |
| `exfil_enabled` | bool | false |  | Watch for a single identity (user or API token) reading an unusually large |
| `exfil_models` | array | '[array(0)]' |  | Fully-qualified model classes to account reads for. Empty = the detector is |
| `exfil_read_threshold` | int | 500 |  | Rows of a sensitive model one identity may read per window before an alert. |
| `exfil_request_threshold` | int | 200 |  | Rows of a sensitive model in a single request before that request alerts. |
| `exfil_window` | int | 300 |  | Accounting window, seconds. |
| `exfil_enum_run` | int | 20 |  | Length of an ascending-ID run (per identity) that flags enumeration. |
| `export_watch_enabled` | bool | false |  | Record every export/bulk-download as a high-signal event with a row count. |
| `export_watch_paths` | array | '[array(0)]' |  | Path substrings that identify an export/download endpoint (case-insensitive), |
| `query_watch_enabled` | bool | false |  | Watch database query timing. A query far slower than normal is the visible |
| `query_slow_ms` | int | 2000 |  | A single query slower than this many milliseconds is flagged. |
| `admin_audit_enabled` | bool | false |  | Mirror high-risk core audit-log actions as Defence events and webhooks. |
| `admin_action_watch` | array | '[array(6)]' |  | Substrings of the core audit action name to treat as high-risk |
| `scrape_enabled` | bool | false |  | Detect systematic content scraping by distinct-resource coverage — both |
| `scrape_identity_threshold` | int | 300 |  | Distinct resources one identity may fetch per window before an alert. |
| `scrape_global_threshold` | int | 2000 |  | Distinct resources served globally per window before an alert (distributed crawl). |
| `scrape_window` | int | 3600 |  | Coverage window, seconds. |
| `honeypot_enabled` | bool | false |  | Serve seeded trap paths; any hit is a near-zero-false-positive bot signal. |
| `honeypot_paths` | array | '[array(0)]' |  | Trap paths (absolute, e.g. `/data-export-all`). Link them only from |
| `credential_stuffing_enabled` | bool | false |  | Alert on the global failed-sign-in rate across all sources — catches "each |
| `credential_stuffing_threshold` | int | 50 |  | Global failed sign-ins per window before one alert. |
| `credential_stuffing_window` | int | 300 |  | Credential-stuffing window, seconds. |
| `session_anomaly_enabled` | bool | false |  | Flag a session presenting from many distinct client IPs in a window, or a |
| `session_ip_threshold` | int | 4 |  | Distinct client IPs on one session within the window before an alert. |
| `session_window` | int | 1800 |  | Session-anomaly window, seconds. |
| `traffic_enabled` | bool | false |  | Watch per-source request volume and flag bursts — the secondary layer for |
| `traffic_mode` | string | 'learn' |  | 'learn' records a burst but never blocks (a mandatory shadow period so you |
| `traffic_requests_per_window` | int | 300 |  | Requests from one source per window before the source is flagged. |
| `traffic_distinct_urls_per_window` | int | 120 |  | Distinct URLs from one source per window before it is flagged. |
| `traffic_window` | int | 60 |  | Traffic window, seconds. |
| `traffic_escalation` | int | 3 |  | Consecutive flagged windows before an offender is challenged/banned (enforce). |
| `rate_limit_enabled` | bool | false |  | Apply the per-path request limits below. |
| `rate_limit_mode` | string | 'observe' |  | 'observe' records what would be limited without limiting; 'enforce' returns |
| `rate_limit_rules` | array | '[array(0)]' |  | Rules as `pathSubstring\|limit\|windowSeconds` (e.g. `api/\|60\|60`). Matched |
| `headers_enabled` | bool | false |  | Add the security response headers below to admin-panel responses. |
| `header_frame_options` | string | '' |  | X-Frame-Options: '' (off), 'SAMEORIGIN' or 'DENY'. Off by default — DENY breaks legit embedding. |
| `header_referrer_policy` | string | 'strict-origin-when-cross-origin' |  | Referrer-Policy value. Blank omits the header. |
| `header_content_type_options` | bool | true |  | Send X-Content-Type-Options: nosniff (safe everywhere). |
| `hsts_enabled` | bool | false |  | Send HSTS. Off by default and IRREVERSIBLE for its max-age once a browser |
| `hsts_max_age` | int | 300 |  | HSTS max-age, seconds. Ramp up from a small value. |
| `hsts_include_subdomains` | bool | false |  | Add includeSubDomains to HSTS. Do not enable until all subdomains are HTTPS. |
| `security_txt_enabled` | bool | false |  | Serve /.well-known/security.txt so researchers can reach you. |
| `security_txt_contact` | string | '' |  | Security contact (email or URL) published in security.txt. |
| `composer_lock_hash` | string | '' |  | Pinned composer.lock hash; set by the baseline command, checked by the audit. |
| `digest_frequency` | string | 'daily' |  | Security digest cadence: 'daily' or 'weekly' (weekly sends Mondays). |
| `baseline_enabled` | bool | false |  | Learn the normal per-hour event rate and alert on deviation. Alert-only. |
| `baseline_k` | float | 6 |  | Deviation multiplier (k) on the MAD band. Higher = less sensitive. |
| `baseline_min_samples` | int | 4 |  | Minimum samples for a bucket before the baseline will fire. |
| `baseline_hard_ceiling` | int | 0 |  | Absolute event-count ceiling that always alerts regardless of the learned band (0 = off). |
| `reputation_enabled` | bool | false |  | Match the resolved client IP against a bring-your-own reputation feed and |
| `reputation_feed_url` | string | '' |  | URL of a plain-text reputation feed (one IP or CIDR per line). |
| `canary_enabled` | bool | false |  | Record a hit on a planted canary URL (exfiltration/scrape attribution). |
| `panic_mode` | bool | false |  | Emergency posture: every unauthenticated request is challenged (Turnstile |
| `panic_expires_at` | string | '' |  | ISO-8601 instant panic auto-expires at. Empty = off. |
| `trusted_edge` | bool | false |  | The origin sits behind a trusted proxy/CDN (e.g. Cloudflare) that sets a |
| `edge_ip_header` | string | 'CF-Connecting-IP' |  | Header the trusted edge puts the real client IP in. Cloudflare: CF-Connecting-IP. |
| `neverblock_ips` | array | '[array(0)]' |  | Addresses and CIDR ranges that must never be auto-blocked, throttled to a |
| `traffic_aggregate_ttl` | int | 3600 |  | Seconds a rolling traffic-aggregate counter/window is kept. |
| `ban_ttl` | int | 900 |  | Seconds an auto-response IP ban lasts before it self-expires. |
| `session_history_retention_days` | int | 30 |  | Days per-session history (for session-anomaly detection) is retained. |
| `exfil_event_retention_days` | int | 180 |  | Days high-signal exfiltration events are retained (may exceed the base log). |
| `event_hash_key` | string | '[secret]' | yes | HMAC key for hashing IP and identity in the event log. A per-install |

#### `Magna\MessageLite\Push\MessageLitePushSettings` — group `message_lite_push` (plugin:message-lite)

| Field | Type | Default | Secret | Note |
|---|---|---|---|---|
| `service_account_path` | ?string | '[secret]' | yes |  |

#### `Magna\Pages\PagesSettings` — group `pages` (plugin:pages)

| Field | Type | Default | Secret | Note |
|---|---|---|---|---|
| `home_page_id` | ?string | NULL |  | Entry id (page type) served at the site root; null = no home page yet. |
| `not_found_page_id` | ?string | NULL |  | Entry id (page type) rendered for unknown URLs; null = plain 404. |
| `maintenance_mode` | bool | false |  | When true, the public site serves the maintenance holding page. |
| `navigation_feedback` | bool | true |  | Instant navigation feel on the public site: the top progress bar and |
| `color_scheme` | string | 'system' |  | How the site reads: `system` follows the visitor's preference, |
| `default_header_id` | ?string | NULL |  | The site's default header and footer, as `pages_template` entry ids. |
| `default_footer_id` | ?string | NULL |  |  |
| `collection_mounts` | array | '[array(0)]' |  | Content types mounted on the public site, as a list of |
| `integrations` | array | '[array(0)]' |  | Third-party scripts on the public site, consent-gated (§F consent |

#### `Magna\Seo\Settings\SeoSettings` — group `seo` (plugin:seo)

| Field | Type | Default | Secret | Note |
|---|---|---|---|---|
| `site_name` | string | '' |  | Site name used by the %%sitename%% template token. Empty falls back to the CMS site name. |
| `title_separator` | string | '-' |  | Separator rendered for the %%sep%% token in titles. |
| `default_title_template` | string | '%%title%% %%sep%% %%sitename%%' |  | Default title template applied when a subject/type defines none. |
| `default_description_template` | string | '%%excerpt%%' |  | Default meta-description template. %%excerpt%% falls back to the subject's excerpt/body. |
| `type_defaults` | array | '[array(0)]' |  | Per-content-type overrides of the defaults above, keyed by content type |
| `knowledge_graph_type` | string | 'organization' |  | Site identity for structured data: 'organization' or 'person'. |
| `organization_name` | string | '' |  | Organisation display name (used when knowledge_graph_type = organization). |
| `organization_logo` | string | '' |  | The organisation logo for Organization schema: a media id (ULID), which |
| `person_name` | string | '' |  | Person display name (used when knowledge_graph_type = person). |
| `social_profiles` | array | '[array(0)]' |  | Absolute URLs to the site's social profiles, emitted as schema sameAs. |
| `twitter_site` | string | '' |  | The @handle for twitter:site (with or without the leading @). |
| `twitter_card_type` | string | '' |  | Default twitter:card type. Blank picks one automatically: a large image |
| `search_url_template` | string | '' |  | Site search URL with `{search_term_string}` as the placeholder, e.g. |
| `default_og_image` | string | '' |  | Media id (ULID) of the default social share image, used when a subject has none. |
| `site_icon` | string | '' |  | Media id (ULID) of the site icon: a square PNG, 512 px or larger. Emitted |
| `website_alternate_name` | string | '' |  | A second name the site is known by, emitted as the WebSite node's |
| `theme_color` | string | '' |  | Browser UI colour (theme-color meta), as a hex value such as #0B1220. Blank omits it. |
| `noindex_non_production` | bool | true |  | Emit noindex on non-production environments so staging never gets indexed. |
| `llms_txt_enabled` | bool | true |  | Publish /llms.txt — a curated markdown map of the site for language models. |
| `llms_txt_summary` | string | '' |  | One-paragraph description of the site, emitted as the llms.txt summary. |
| `llms_full_enabled` | bool | false |  | Also publish /llms-full.txt, with each page's text inlined. |
| `allow_ai_training` | bool | true |  | Let AI crawlers collect pages for model training (GPTBot, ClaudeBot, |
| `allow_ai_search` | bool | true |  | Let AI search crawlers index the site (OAI-SearchBot, Claude-SearchBot, |
| `allow_ai_user_fetch` | bool | true |  | Let assistants fetch a page live when a person asks about that URL |
| `indexnow_key` | string | '' |  | IndexNow key, hosted at /{key}.txt and echoed in submissions. Empty = not yet generated. |
| `indexnow_auto_submit` | bool | false |  | Submit a URL to IndexNow automatically whenever its entry is published, |
| `search_console_site` | string | '' |  | Google Search Console. The property URL is exactly as it appears in Search |
| `search_console_client_id` | string | '' |  |  |
| `search_console_client_secret` | string | '[secret]' | yes |  |
| `search_console_refresh_token` | string | '[secret]' | yes |  |
| `bing_webmaster_api_key` | string | '[secret]' | yes | Bing Webmaster Tools API key, encrypted at rest. |
| `crux_api_key` | string | '[secret]' | yes | Chrome UX Report API key, for Core Web Vitals field data. Optional: it is |
| `setup_completed` | bool | false |  | Set once the setup wizard has been completed, so it stops prompting. |
| `google_site_verification` | string | '' |  | Google Search Console site-verification token (google-site-verification meta). |
| `bing_site_verification` | string | '' |  | Bing Webmaster site-verification token (msvalidate.01 meta). |
| `pinterest_site_verification` | string | '' |  | Pinterest site-verification token (p:domain_verify meta). |
| `yandex_site_verification` | string | '' |  | Yandex site-verification token (yandex-verification meta). |

The `forms` and `plugin-manager` plugins define no Settings class. `LicenseSettings` and `AccountCentreSettings` hold connection/licence state managed by core flows — plugins must not read or write them.

## 2. Permissions

Permissions are string keys registered in code at boot through `Magna\Auth\PermissionRegistry::register(string $key, ?string $description = null)` / `registerMany(array)`; keys are two or more lowercase dot-separated segments `[a-z0-9_-]` with no wildcard. Roles store *grants* (wildcards allowed: `content.*`, `content.*.view`). A role with `is_super_admin` bypasses every check. Authorise with `Gate::authorize('key')` — never a Policy class.

Per-content-type keys are registered automatically for every content type by `ContentServiceProvider::registerContentPermissions`: `content.{handle}.view|create|update|publish|delete`.

Seeded roles (`database/seeders/RoleSeeder.php`): `super-admin` (bypass), `admin` (grants `panel.access`, `users.*`, `roles.*`, `settings.*`, `plugins.*`, `audit.*`, `blocks.preview`, `blocks.raw_html`), `editor` (`panel.access`, `content.*`, `media.*`, `blocks.preview`; deliberately **not** `blocks.raw_html`), `viewer` (`panel.access`, `content.*.view`). Plugin roles must not get `panel.access` unless their users belong in the admin.

The inventory lists keys whose literal appears in core or a first-party plugin; `origin` is the file where the literal was first found, so treat it as a hint.

| Key | Description | Origin |
|---|---|---|
| `audit.view` | View the audit log | core |
| `backup.manage` | Change backup settings, trigger manual runs, and download backups | core |
| `backup.restore` | Restore this Magna instance from a backup archive — overwrites the live database and files | core |
| `backup.view` | View backup run history | core |
| `blocks.preview` | Render the block-editor live preview | core |
| `blocks.raw_html` | Use the html/text block types, which render content unescaped | core |
| `blog.categories.manage` |  | plugin:blog |
| `blog.comments.manage` |  | plugin:blog |
| `blog.posts.create` |  | core |
| `blog.posts.delete` |  | plugin:blog |
| `blog.posts.edit` |  | plugin:blog |
| `blog.posts.edit-others` |  | plugin:blog |
| `blog.posts.publish` |  | plugin:blog |
| `blog.posts.restore` |  | plugin:blog |
| `blog.posts.view` |  | plugin:blog |
| `blog.series.manage` |  | plugin:blog |
| `blog.settings.manage` |  | plugin:blog |
| `blog.tags.manage` |  | plugin:blog |
| `content.page.update` | Update "Page" entries | plugin:pages |
| `defence.manage` |  | plugin:defence |
| `defence.reports` |  | plugin:defence |
| `docs.pages.manage` |  | plugin:docs |
| `docs.pages.view` |  | plugin:docs |
| `forms.manage` |  | plugin:forms |
| `forms.submissions` |  | plugin:forms |
| `licensing.manage` | Redeem, activate, update, and release product licences | core |
| `media.delete` | Delete media files and folders | core |
| `media.upload` | Upload new media files | core |
| `media.view` | View media library files and folders | core |
| `message-lite.threads.oversee` |  | plugin:message-lite |
| `pages.content` |  | plugin:pages |
| `pages.design` |  | plugin:pages |
| `pages.layout` |  | plugin:pages |
| `pages.publish` |  | plugin:pages |
| `pages.settings` |  | plugin:pages |
| `panel.access` | Sign in to the Magna admin panel | core |
| `plugins.manage` | Enable, disable, and uninstall plugins | core |
| `plugins.view` | View installed plugins | core |
| `roles.manage` | Create, update, and delete roles; grant and revoke permissions | core |
| `roles.view` | View roles and their granted permissions | core |
| `seo.integrations.manage` |  | plugin:seo |
| `seo.meta.edit` |  | plugin:seo |
| `seo.redirects.manage` |  | plugin:seo |
| `seo.scans.run` |  | plugin:seo |
| `seo.settings.manage` |  | plugin:seo |
| `settings.manage` | Change system settings | core |
| `settings.view` | View system settings | core |
| `tokens.manage` | Create, list, and revoke API tokens | core |
| `users.manage` | Create, update, suspend, and delete users | core |
| `users.view` | View users | core |
| `webhooks.manage` | Create, update, and delete webhook subscriptions; view delivery logs | core |
| `content.{handle}.{view\|create\|update\|delete\|publish}` | Registered per content type at boot from the schema registry | core |

Keys registered by `magna:permissions:list` on a live site also include those of every enabled plugin; run `php artisan magna:permissions:list` for the authoritative list plus which roles hold each key.

## 3. Config (`config('magna.*')`)

Core ships defaults in `src/Magna/Config/defaults/` and backfills them into `config()` at boot (`MagnaServiceProvider::backfillCoreDefaults` via `ConfigDefaults::backfill`): a key the site's own `config/magna.php` already defines wins; only missing keys are filled. Admin-editable behaviour belongs in Settings classes; `config('magna.*')` is for deploy-time defaults and safety switches. Only key names and types are listed (values are environment-specific).

#### `src/Magna/Config/defaults/magna.php`

| Key | Type |
|---|---|
| `magna.installed_override` | null |
| `magna.install.lock_path` | string |
| `magna.install.env_path` | string |
| `magna.debug_window.stamp_path` | string |
| `magna.settings.cache_store` | string |
| `magna.registration_enabled` | bool |
| `magna.themes_path` | null |
| `magna.media.disk` | string |
| `magna.plugins.dev_path` | null |
| `magna.token_expiry.delivery` | int |
| `magna.token_expiry.management` | int |
| `magna.token_rate_limit.delivery` | int |
| `magna.token_rate_limit.management` | int |
| `magna.two_factor.issuer` | string |
| `magna.two_factor.recovery_codes` | int |
| `magna.two_factor.window` | int |
| `magna.password.min_length` | int |
| `magna.password.require_symbols` | bool |
| `magna.password.check_compromised` | bool |
| `magna.login.max_attempts` | int |
| `magna.login.base_lockout_seconds` | int |
| `magna.login.max_lockout_seconds` | int |
| `magna.security.trusted_hosts` | string |
| `magna.licensing.public_key` | string |
| `magna.account_centre.require_signed_exchange` | bool |
| `magna.updater.allow_unsigned_checksum` | bool |
| `magna.updater.require_signed_checksum` | null |
| `magna.edge_cache.driver` | string |
| `magna.edge_cache.cloudflare.zone_id` | string |
| `magna.edge_cache.cloudflare.api_token` | string |
| `magna.edge_cache.fastly.service_id` | string |
| `magna.edge_cache.fastly.api_token` | string |
| `magna.edge_cache.varnish.host` | string |
| `magna.edge_cache.varnish.secret` | string |
| `magna.render_budget.max_resolvers` | int |
| `magna.render_budget.max_milliseconds` | int |
| `magna.render_budget.slow_milliseconds` | int |

Environment variables read: `MAGNA_INSTALLED`, `MAGNA_SETTINGS_CACHE_STORE`, `MAGNA_REGISTRATION_ENABLED`, `MAGNA_THEMES_PATH`, `MAGNA_MEDIA_DISK`, `MAGNA_PLUGINS_DEV_PATH`, `MAGNA_TOKEN_EXPIRY_DELIVERY`, `MAGNA_TOKEN_EXPIRY_MANAGEMENT`, `MAGNA_TOKEN_RATE_LIMIT_DELIVERY`, `MAGNA_TOKEN_RATE_LIMIT_MANAGEMENT`, `APP_NAME`, `MAGNA_2FA_RECOVERY_CODES`, `MAGNA_2FA_WINDOW`, `MAGNA_PASSWORD_MIN_LENGTH`, `MAGNA_PASSWORD_REQUIRE_SYMBOLS`, `MAGNA_PASSWORD_CHECK_COMPROMISED`, `MAGNA_LOGIN_MAX_ATTEMPTS`, `MAGNA_LOGIN_BASE_LOCKOUT_SECONDS`, `MAGNA_LOGIN_MAX_LOCKOUT_SECONDS`, `MAGNA_TRUSTED_HOSTS`, `APP_ENV`, `MAGNA_LICENSE_PUBLIC_KEY`, `MAGNA_ACCOUNT_REQUIRE_SIGNED_EXCHANGE`, `MAGNA_UPDATER_ALLOW_UNSIGNED_CHECKSUM`, `MAGNA_EDGE_CACHE_DRIVER`, `CLOUDFLARE_ZONE_ID`, `CLOUDFLARE_API_TOKEN`, `FASTLY_SERVICE_ID`, `FASTLY_API_TOKEN`, `VARNISH_HOST`, `VARNISH_SECRET`, `MAGNA_RENDER_MAX_RESOLVERS`, `MAGNA_RENDER_MAX_MS`, `MAGNA_RENDER_SLOW_MS`

#### `src/Magna/Config/defaults/trustedproxy.php`

| Key | Type |
|---|---|
| `trustedproxy.proxies` | null |

Environment variables read: `TRUSTED_PROXIES`

## Rules for agents
- Before adding a setting, check this page: extend the existing Settings class only if it is yours; plugins define their own class, never edit a core one.
- Every secret field gets `#[Secret]`. A field you add without it is stored and returned in clear text.
- Never read `env()` outside config files; never put admin-editable values in `.env`.
- Declare every permission your plugin checks in `magna.json` `permissions` (each must be a dot-separated key per `ManifestValidator`) and register dynamic ones through `PermissionRegistry`.
- Use the exact key names above; do not invent `content.pages.*`-style keys — the content type handle is part of the key.
- Do not grant `blocks.raw_html`, `backup.restore`, `plugins.manage` or `roles.manage` to non-admin roles without being asked.
- Changing a permission key is a breaking change for every site that granted it.
