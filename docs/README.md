# Magna AI DevTools — documentation index

Pick the file for your task. Each states the core/SDK version it was verified against.

## Start here
- `architecture/overview.md` — what Magna is, what differs from stock Laravel, where things live
- `architecture/extension-points.md` — every SDK capability contract
- `pitfalls/common-errors.md` — field-tested symptom → cause → fix

## Building plugins
- `plugin-development/structure.md` — scaffold and layout
- `plugin-development/manifest.md` — `magna.json`
- `plugin-development/lifecycle.md` — enable/disable/uninstall, boot, migrations, permissions
- `plugin-development/routes-and-api.md` — controllers, authorization, APIs
- `plugin-development/admin-panels.md` — Filament 5 admin screens
- `plugin-development/quality.md` — gates and structural rules
- `plugin-development/packaging.md` — zips, versions, compatibility

## Building themes
- `theme-development/structure.md` — `theme.json`, layout, audit rules, assets
- `theme-development/addons-and-kits.md` — addons, site kits, starter content, safe updates

## Subsystem reference
- `reference/content-and-delivery.md` — schemas, Entry API, revisions, scheduling, translations, delivery API
- `reference/blocks-builder-themes.md` — block format, builder, dynamic tags/data sources, themes internals, site kits
- `reference/platform-services.md` — auth/permissions, users, settings, media, audit, privacy, notifications, webhooks, backup
- `reference/api-credentials-and-app-connections.md` — API key pairs (client id + secret), bearer tokens, scopes, rate limits, storing third-party client secrets
- `reference/plugin-runtime-and-distribution.md` — plugin manager, validation, management API, test helpers, marketplace, licensing, updater, installer

## Reference catalogues (generated from source — look things up here)
- `reference/cli-commands.md` — every `magna:*` and first-party plugin command, signatures and options
- `reference/http-api.md` — delivery API, tokens, OpenAPI, core web routes, plugin route tables, errors, pagination, CORS
- `reference/http-api-management.md` — every `/api/v1/manage` endpoint: fields, permissions, responses
- `reference/events-and-hooks.md` — core events and payloads, SDK hook-contract index, webhook catalogue, signature and retries
- `reference/settings-and-permissions.md` — every Settings class and field (secrets marked), permission keys, seeded roles, config keys
- `reference/queues-scheduler-and-caching.md` — queued jobs, scheduled tasks, response cache, ETag, surrogate keys, edge purge
- `reference/security-and-operations.md` — security headers, CSP, 2FA, throttles, installer, backups and restore, core updater
- `reference/frontend-forms-and-i18n.md` — form token and signed timestamp, public form POSTs, locales and translations
- `reference/mail-and-notifications.md` — mail transports and settings, notification channels, admin bell
- `reference/media-conversions-and-serving.md` — upload ingest, conversions, `/_media` serving, CDN
- `reference/first-party-plugins.md` — index of per-plugin pages (`pages`, `forms`, `blog`, `docs`, `seo`, `message-lite`, `defence`, `plugin-manager`)
- `reference/first-party-plugins/pages.md` — public pages, page builder, menus, site kits, experiments
- `reference/first-party-plugins/forms.md` — form builder, public submission endpoint, submissions inbox
- `reference/first-party-plugins/blog.md` — posts, taxonomies, comments, delivery API
- `reference/first-party-plugins/docs.md` — documentation collections, `/docs` reader, API, export/import/sync
- `reference/first-party-plugins/seo.md` — meta, sitemaps, `llms.txt`, redirects, site scan
- `reference/first-party-plugins/message-lite.md` — conversations API, events, host integration
- `reference/first-party-plugins/defence.md` — (not public: stub)
- `reference/first-party-plugins/plugin-manager.md` — (not public: stub)
- `COVERAGE.md` — feature-by-feature map of which doc covers what, with status

## Contributing to core
- `core-development/overview.md` — repo layout and dev setup
- `core-development/coding-standards.md` — enforced design rules
- `core-development/guardrails-and-gates.md` — architecture tests, ratchets, gate layers
- `core-development/public-api-and-releases.md` — API stability and release process
