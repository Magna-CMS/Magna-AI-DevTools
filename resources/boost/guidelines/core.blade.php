## Magna CMS

This project builds on Magna CMS (Laravel 13, Filament 5) — a CMS with a plugin SDK (`magna-cms/plugin-sdk`) and a theme system. Follow Magna's conventions, not generic Laravel or WordPress patterns.

The full Magna knowledge pack is in `vendor/magna-cms/devtools/docs/` (package `magna-cms/devtools`; this guideline also ships with `magna-cms/plugin-sdk`, so if that directory is missing, ask the user to run `composer require --dev magna-cms/devtools`). Read the relevant file BEFORE writing code:

- Architecture: `docs/architecture/overview.md`, `docs/architecture/extension-points.md`
- Plugins: `docs/plugin-development/` (structure, manifest, lifecycle, routes-and-api, admin-panels, quality, packaging)
- Themes: `docs/theme-development/` (structure, addons-and-kits)
- Subsystem reference: `docs/reference/` (content and delivery, blocks/builder/themes, platform services, API credentials and app connections, plugin runtime and distribution)
- Lookup catalogues (commands, HTTP API, events, settings, permissions, queues and cache, security and operations, forms and i18n, mail, media): `docs/reference/cli-commands.md`, `http-api.md`, `http-api-management.md`, `events-and-hooks.md`, `settings-and-permissions.md`, `queues-scheduler-and-caching.md`, `security-and-operations.md`, `frontend-forms-and-i18n.md`, `mail-and-notifications.md`, `media-conversions-and-serving.md`, and `docs/reference/first-party-plugins.md` for the first-party plugins. `docs/COVERAGE.md` maps every feature to its doc.
- Core contributions: `docs/core-development/`
- Known failure modes: `docs/pitfalls/common-errors.md`

### Non-negotiable Magna rules

- The user model is `Magna\Users\User`. Authorization is Magna's own `HasRoles` with dynamic permission strings — NOT Spatie. Authorize with `Gate::authorize('plugin.resource.action')`; no Policy classes.
- Extend Magna only through SDK capability contracts (`Magna\Contracts\*`) implemented on the plugin's entry class (extends `Magna\Plugins\Plugin`). Never patch core for one plugin's needs.
- Declare permissions, dependencies (`requires`), conflicts and compatibility (`compat.magna`) in `magna.json`. Never hand-roll boot ordering.
- Admin-editable configuration goes in a typed Settings class (database-backed, `#[Secret]` for encrypted fields), not `.env`.
- Production runs on both MySQL and PostgreSQL; tests run on SQLite. Every migration and query must work on both production drivers — name indexes explicitly and short, avoid raw driver-specific SQL.
- Controllers stay thin; errors are thrown, never union-returned; classes stay under 600 lines; every class declares `strict_types=1`.
- Use Magna's CLI instead of hand-building: `magna:plugin:make`, `magna:plugin:validate --json`, `magna:plugin:doctor`, `magna:theme:check` (Pages plugin), `magna:block:check` (Pages plugin), `magna:type:make`, `magna:schema:sync`.
- A task is done only when pint, phpstan and the full test suite pass — run them, report honestly, and fix code rather than gates.
