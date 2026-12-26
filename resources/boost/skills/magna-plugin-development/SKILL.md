---
name: magna-plugin-development
description: Build or extend a Magna CMS plugin end to end — scaffold, manifest, entry class and capability contracts, migrations, permissions, Filament admin, routes/API, tests and validation. Use whenever the task creates or changes a Magna plugin (anything under plugins-dev/ or a package with a magna.json).
---

# Magna plugin development

Knowledge pack: `vendor/magna-cms/devtools/docs/` (paths below are relative to it).

## 1. Orient (always first)

1. Detect versions: `php artisan magna:core:status`, `composer show magna-cms/plugin-sdk`, Filament major in `composer show filament/filament`.
2. Read `architecture/overview.md` and `architecture/extension-points.md`.
3. If the plugin exists: `php artisan magna:plugin:info <vendor/package>` and read its `magna.json` + entry class.
4. List contracts the installed SDK really has: `vendor/magna-cms/plugin-sdk/src/Contracts/`. Never assume a contract or signature exists — open the interface.

## 2. Scaffold (new plugins)

```bash
php artisan magna:plugin:make acme/enquiries
```

Never hand-build the layout. The scaffold does not create `pint.json`, `phpstan.neon.dist` or `.githooks/` — add them per `plugin-development/quality.md`, or `composer plugin-check` silently skips those gates. Then edit `magna.json` per `plugin-development/manifest.md`: honest `compat.magna`, every permission key the code will check (`enquiries.enquiries.view`, `enquiries.enquiries.manage`), `uninstall.tables` for every table you create, `requires` only for hard dependencies.

## 3. Implement

Follow, in order of need:
- Data: migrations in `database/migrations/`, prefixed tables, explicit short index names (must run on both MySQL and PostgreSQL — 64/63-char identifier limits). Content-like data → consider a content type (`magna:type:make`) instead of a bespoke table.
- Domain: services hold logic; models stay thin; one responsibility per method; no class over 600 lines.
- Admin: `plugin-development/admin-panels.md` — Filament 5 resources returned from `adminResources()`, navigation via `NavGroup`/`NavItem` gated by `->can('perm')`.
- Settings: typed Settings class + `RegistersSettingsPages`; secrets with `#[Secret]`.
- HTTP: `plugin-development/routes-and-api.md` — thin controllers, `Gate::authorize('perm')` in every public action, thrown 404s, API Resources.
- Integrations: implement capability contracts on the entry class; soft integrations check at runtime if the other plugin is enabled.
- Files: `MediaIngestor` or own disk + `RegistersMediaSources`.
- Personal data: implement `HandlesPersonalData` if you store any.

Subsystem details: `reference/*.md`.

## 4. Enable and verify

```bash
php artisan magna:plugin:enable acme/enquiries
php artisan magna:plugin:validate acme/enquiries --json
php artisan magna:plugin:doctor
composer plugin-check -- acme/enquiries
```

`validate` works without a database; `magna:plugin:doctor`, `info` and `list` query the application database and fail on a site that is not installed yet.

Read the JSON report, fix every finding, rerun. Write Pest tests for every behavior (use the `magna-plugin-testing` skill).

## 5. Done means

pint clean, phpstan zero errors at the plugin's level, full plugin suite green, validate clean, regression tests for new behavior. State results honestly with the commands you ran. If something fails, check `pitfalls/common-errors.md` before improvising.

## Never

- Patch core to make a plugin work — use or propose a contract.
- Use Spatie permissions, Policy classes, `App\Models\User`, or `.env` for admin-editable values.
- Add `@phpstan-ignore`, baselines, `--no-verify`, or lower a phpstan level.

## Lookup catalogues

Before guessing a command, route, permission, setting, event or job name, look it up: `docs/reference/cli-commands.md`, `http-api.md`, `http-api-management.md`, `events-and-hooks.md`, `settings-and-permissions.md`, `queues-scheduler-and-caching.md`, and `docs/reference/first-party-plugins.md` (map of every feature to its doc: `docs/COVERAGE.md`).
