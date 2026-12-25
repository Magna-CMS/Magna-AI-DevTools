# Coverage matrix — Magna feature → documentation

> Verified against Magna core 1.7.6 and Plugin SDK 1.9.0 (2026-12-26).

Rows derive from `php bin/inventory.php <core>` (commands, routes, permissions, settings, events, jobs, schedule, admin, SDK, config) plus a manual feature checklist.

Status: **covered** = a doc states exact signatures/shapes and a "Rules for agents" section reaches it; **thin** = mentioned but incomplete or no catalogue; **missing** = no doc. `Before` is the status at the start of the coverage audit (seed content only); `Now` is the current status. Paths are relative to `docs/`.

Re-verify with: `php bin/inventory.php <core-checkout> --out=inventory.json`, then compare each inventory section with the doc that owns it (the Phase 2 doc-lint task automates this).

## Plugin SDK and extension surface
| Feature | Doc | Before | Now |
|---|---|---|---|
| SDK capability contracts (`Magna\Contracts\*`, 30 contracts/value types, Nav, Captcha) | architecture/extension-points.md, reference/events-and-hooks.md §hook index | thin | covered |
| Plugin entry class, manifest, validator | plugin-development/manifest.md, reference/plugin-runtime-and-distribution.md | covered | covered |
| Plugin lifecycle, boot order, dependencies | plugin-development/lifecycle.md, reference/plugin-runtime-and-distribution.md | covered | covered |
| Plugin routes, controllers, authorization | plugin-development/routes-and-api.md | covered | covered |
| Plugin admin (Filament 5) resources/pages/widgets | plugin-development/admin-panels.md | covered | covered |
| Plugin quality gates, packaging, versions | plugin-development/quality.md, packaging.md | covered | covered |
| Plugin test helpers (`PluginTestCase`) | reference/plugin-runtime-and-distribution.md §13 | covered | covered |
| Management of plugins (marketplace client, licensing, updater) | reference/plugin-runtime-and-distribution.md §8-10 | covered | covered |

## Events, hooks, webhooks
| Feature | Doc | Before | Now |
|---|---|---|---|
| Core event classes + payloads + dispatch sites + listeners | reference/events-and-hooks.md | thin | covered |
| Framework events Magna relies on | reference/events-and-hooks.md | missing | covered |
| Webhook event catalogue | reference/events-and-hooks.md | thin | covered |
| Webhook payload envelope, signature, retries, SSRF guard | reference/events-and-hooks.md | thin | covered |
| Webhook management endpoints | reference/http-api-management.md | missing | covered |

## CLI
| Feature | Doc | Before | Now |
|---|---|---|---|
| Full `magna:*` command reference (signatures, options) | reference/cli-commands.md | thin | covered |
| Plugin commands (`magna:plugin:*`) | reference/plugin-runtime-and-distribution.md §6, reference/cli-commands.md | covered | covered |
| Plugin-shipped commands (blog, docs, seo, pages) | reference/cli-commands.md, reference/first-party-plugins/*.md | missing | covered |

## HTTP API
| Feature | Doc | Before | Now |
|---|---|---|---|
| Conventions: errors, pagination, ETag, CORS, rate limits | reference/http-api.md | thin | covered |
| Delivery API (list/single/preview/health) | reference/http-api.md, reference/content-and-delivery.md §6 | thin | covered |
| Management API (all `/api/v1/manage` routes) | reference/http-api-management.md | thin | covered |
| Token endpoints (`/api/v1/tokens`) | reference/http-api.md, reference/api-credentials-and-app-connections.md | covered | covered |
| API key pair (client id + secret) | reference/api-credentials-and-app-connections.md | covered | covered |
| OpenAPI `/api/v1/openapi.json` | reference/http-api.md | thin | covered |
| Core web routes (auth, .well-known, media, backups, preview) | reference/http-api.md | missing | covered |
| First-party plugin routes | reference/http-api.md, reference/first-party-plugins/*.md | missing | covered |

## Settings, permissions, config
| Feature | Doc | Before | Now |
|---|---|---|---|
| Settings framework (`Settings`, `#[Secret]`) | reference/platform-services.md | covered | covered |
| Settings catalogue (every `*Settings` class + fields) | reference/settings-and-permissions.md | thin | covered |
| Permission registry and wildcard semantics | reference/platform-services.md | covered | covered |
| Permission catalogue and seeded roles | reference/settings-and-permissions.md | thin | covered |
| Config keys (`src/Magna/Config/defaults`) | reference/settings-and-permissions.md | thin | covered |

## Content, blocks, themes
| Feature | Doc | Before | Now |
|---|---|---|---|
| Content-type schemas, Entry API, revisions, scheduling | reference/content-and-delivery.md | covered | covered |
| Content translations / locales | reference/content-and-delivery.md §5, reference/frontend-forms-and-i18n.md | thin | covered |
| Blocks, builder, dynamic tags, data sources | reference/blocks-builder-themes.md | covered | covered |
| Themes, addons, site kits | theme-development/*.md, reference/blocks-builder-themes.md | covered | covered |
| Admin-side localisation / i18n / translation files | reference/frontend-forms-and-i18n.md | missing | covered |

## Frontend, mail, media
| Feature | Doc | Before | Now |
|---|---|---|---|
| Frontend forms + form token + signed timestamp | reference/frontend-forms-and-i18n.md | missing | covered |
| Mail settings, transports, mailables | reference/mail-and-notifications.md | thin | covered |
| Notification channels, admin bell, DeferredNotifier | reference/mail-and-notifications.md, reference/platform-services.md | thin | covered |
| Media ingest, conversions, `magna:media:reconvert` | reference/media-conversions-and-serving.md | thin | covered |
| Media serving routes, CDN, signed URLs | reference/media-conversions-and-serving.md | missing | covered |

## Runtime and operations
| Feature | Doc | Before | Now |
|---|---|---|---|
| Queued jobs (every job class) | reference/queues-scheduler-and-caching.md | missing | covered |
| Scheduler (every scheduled task) | reference/queues-scheduler-and-caching.md | missing | covered |
| Response cache, ETag, tags | reference/queues-scheduler-and-caching.md, reference/content-and-delivery.md §6 | thin | covered |
| Surrogate keys, edge purge drivers | reference/queues-scheduler-and-caching.md | thin | covered |
| Security headers, trusted proxies, HTTPS | reference/security-and-operations.md | thin | covered |
| CSP (admin panel, theme guidance) | reference/security-and-operations.md | thin | covered |
| 2FA, login throttling, route throttles | reference/security-and-operations.md | thin | covered |
| Captcha / LoginCheck integration | reference/platform-services.md | covered | covered |
| Installer / first-run | reference/security-and-operations.md, reference/plugin-runtime-and-distribution.md §11 | thin | covered |
| Backups + restore | reference/security-and-operations.md, reference/platform-services.md | thin | covered |
| Core updater (`magna:core:*`, events) | reference/security-and-operations.md, reference/plugin-runtime-and-distribution.md §10 | covered | covered |
| Audit log, privacy (GDPR), notices | reference/platform-services.md | covered | covered |

## Admin panel
| Feature | Doc | Before | Now |
|---|---|---|---|
| Core admin pages/resources/widgets (Filament) | reference/first-party-plugins/*.md (plugin pages), reference/settings-and-permissions.md (permissions), plugin-development/admin-panels.md | thin | thin |

The core admin screens (users, roles, media, audit log, backups, system info, themes, plugins) are generated from the inventory `admin` section; their behaviour is documented through the services they wrap (platform-services.md, security-and-operations.md). A per-screen catalogue is deliberately not duplicated: reason — screens are thin wrappers over documented services, and Filament classes are not a public API (`core-development/public-api-and-releases.md`).

## First-party plugins
| Plugin | Doc | Before | Now |
|---|---|---|---|
| pages (page builder, site kits) | reference/first-party-plugins/pages.md | missing | covered |
| forms | reference/first-party-plugins/forms.md | missing | covered |
| plugin-manager | not public (proprietary); reference/first-party-plugins/plugin-manager.md is a stub | missing | out of scope |
| blog | reference/first-party-plugins/blog.md | missing | covered |
| docs | reference/first-party-plugins/docs.md | missing | covered |
| seo | reference/first-party-plugins/seo.md | missing | covered |
| message-lite | reference/first-party-plugins/message-lite.md | missing | covered |
| defence | not public (proprietary); reference/first-party-plugins/defence.md is a stub | thin | out of scope |
| Marketplace hub server | not part of the public toolkit (the client side is in reference/plugin-runtime-and-distribution.md §8) | missing | out of scope |

## Process, core and pitfalls
| Feature | Doc | Before | Now |
|---|---|---|---|
| Core contribution rules, gates, releases | core-development/*.md | covered | covered |
| Known failure modes | pitfalls/common-errors.md | covered | covered |

## Counts
Computed by `grep -c` over the Before/Now columns of the tables above (rows with status `out of scope` are excluded).

| Status | Before | Now |
|---|---|---|
| covered | 20 | 59 |
| thin | 24 | 1 |
| missing | 16 | 0 |

The single remaining `thin` row (core admin screen catalogue) carries a written reason above. `missing` is zero; the marketplace hub server and the proprietary `defence` and `plugin-manager` plugins are out of scope.
