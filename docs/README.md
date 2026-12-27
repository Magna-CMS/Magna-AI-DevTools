# Magna AI DevTools — documentation index

> Verified against Magna core 1.7.6 and Plugin SDK 1.9.0 (2026-12-26). Each
> file states the versions it was verified against in its header.

Pick the one file that matches the task; read it before writing code. Files
marked **(Pages)** describe behaviour that needs the page-builder plugin
`magna-cms/pages`.

## Start here
- `architecture/overview.md` — what Magna is, what differs from stock Laravel, where things live
- `architecture/extension-points.md` — every SDK capability contract with its exact method signatures
- `pitfalls/common-errors.md` — field-tested symptom → cause → fix

## Building plugins
- `plugin-development/structure.md` — what `magna:plugin:make` scaffolds and the plugin layout
- `plugin-development/manifest.md` — every `magna.json` field and its validation rule
- `plugin-development/lifecycle.md` — enable/disable/uninstall states, boot, migrations, permissions, the core-update `upgrade()` hook
- `plugin-development/routes-and-api.md` — how plugin routes are mounted, authorization, APIs
- `plugin-development/admin-panels.md` — Filament 5 resources, navigation, widgets and settings pages
- `plugin-development/quality.md` — `composer plugin-check` gates and structural rules
- `plugin-development/packaging.md` — release zips, versions, tags, compatibility

## Building themes
- `theme-development/structure.md` — `theme.json`, layout, assets, audit rules **(Pages)**
- `theme-development/addons-and-kits.md` — theme addons, site kits, starter content, safe updates **(Pages)**

## Subsystem reference
- `reference/content-and-delivery.md` — schemas, Entry API, revisions, scheduling, translations, delivery API
- `reference/blocks-builder-themes.md` — block format, builder, dynamic tags/data sources, theme internals, site kits **(Pages)**
- `reference/platform-services.md` — auth/permissions, users, settings, media, audit, privacy, notifications, webhooks, backup
- `reference/api-credentials-and-app-connections.md` — API key pairs (client id + secret), bearer tokens, scopes, rate limits, CORS, storing third-party client secrets
- `reference/plugin-runtime-and-distribution.md` — plugin manager, boot order, validation, management API, test helpers, marketplace installs, updater, installer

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
- `core-development/overview.md` — repository layout and dev setup
- `core-development/coding-standards.md` — enforced design rules
- `core-development/guardrails-and-gates.md` — architecture tests, ratchets, gate layers
- `core-development/public-api-and-releases.md` — API stability and the release process

## Maintaining this package
- `maintenance/harvest.md` — the harvest loop: how core changes and new lessons flow back into these docs

## Task skills
`../resources/boost/skills/` holds one skill per task: plugin development,
plugin testing, plugin publishing, theme development, core development.
