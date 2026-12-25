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

## Contributing to core
- `core-development/overview.md` — repo layout and dev setup
- `core-development/coding-standards.md` — enforced design rules
- `core-development/guardrails-and-gates.md` — architecture tests, ratchets, gate layers
- `core-development/public-api-and-releases.md` — API stability and release process
