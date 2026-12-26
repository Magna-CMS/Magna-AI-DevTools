# Magna CMS — architecture overview

> Verified against Magna core 1.7.6 and Plugin SDK 1.9.0 (2026-12-26).
> Verify versions with
> `php artisan magna:core:status` and `composer show magna-cms/plugin-sdk`.

Magna is a Laravel application (Laravel 13, PHP 8.3+) with a Filament 5 admin
panel and a first-class plugin/theme extension system. AI agents working on
Magna must follow Magna's conventions, not generic Laravel/WordPress patterns.

## Core layout

| What | Where |
|---|---|
| Core source | `src/Magna/` (namespace `Magna\`) |
| Admin panel | `src/Magna/Admin/` (Filament 5) |
| User model | `Magna\Users\User` — NOT `App\Models\User` |
| Plugin contracts | SDK package `magna-cms/plugin-sdk`, namespace `Magna\Contracts\` |
| Plugin base class | `Magna\Plugins\Plugin` (from the SDK) |
| Dev plugins | `plugins-dev/{vendor}/{package}/` |
| Installed plugins | `vendor/` (Composer packages) |
| Themes | `themes/{vendor}/{package}/` |

## Things that differ from stock Laravel — never assume

1. **Authorization**: Magna uses its own `Magna\Auth\Concerns\HasRoles`, NOT
   Spatie laravel-permission. Abilities are dynamic permission strings checked
   with `Gate::authorize('plugin.resource.action')`. There are no Policy
   classes. Permissions are declared in the plugin manifest and registered on
   enable.
2. **Admin panel path**: the Filament panel is served at `/` by default; the
   path comes from a runtime setting, not a config literal. Never hardcode
   `/admin` in links — use named routes.
3. **Settings**: runtime-editable configuration lives in typed
   `Magna\Settings\*Settings` classes backed by the `settings` database table
   (cached, per-field encryption via `#[Secret]`). Admin-editable values (SMTP
   credentials, API keys, feature toggles) belong there, NOT in `.env`/config.
   Do not "fix" a Settings class into config — the pattern is deliberate:
   config is build-time-fixed, has no per-value encryption and no audit trail.
4. **Content types**: content is schema-driven. Content types are defined as
   JSON schemas (scaffold with `magna:type:make`), synced to real database
   tables with `magna:schema:sync`, and queried through the Entry API
   (`Entry::type('article')->where(...)`), not hand-written Eloquent models
   per type.

## Plugin system

- **Discovery**: plugins are found in `plugins-dev/` (development) and
  `vendor/` (Composer-installed). Enabled/disabled state lives in the
  `plugins` database table. A plugin being on disk does not make it active.
- **Identity**: the manifest `name` (e.g. `acme/blog`) is the plugin's
  identity everywhere — database rows, dependency constraints, permission
  prefixes. Renaming a plugin is an identity migration, not a folder rename.
- **Boot order**: `Magna\Plugins\PluginManager` boots enabled plugins in
  dependency order computed by the SDK's `DependencyResolver` from each
  manifest's `requires` map. Missing or circular dependencies throw
  `DependencyException`; disabling a plugin another enabled plugin requires is
  refused. Never add ad hoc boot-ordering logic — declare `requires`.
- **Entry class**: each plugin has one entry class extending
  `Magna\Plugins\Plugin`, named in the manifest's `entry` field. Capabilities
  are opt-in interfaces implemented on that class (see
  `architecture/extension-points.md`).

## Theme system

Themes live in `themes/{vendor}/{package}` with a `theme.json` manifest. A
theme's `name` must equal its package directory identity. Themes are Blade
view packs with design tokens; addons (`type: "addon"`) extend a base theme
via `extends` and `pairsWith`. Validation: `php artisan magna:theme:check`
(Pages plugin, like `magna:block:check`, `magna:theme-addon:make`, `magna:site:*`).
See `theme-development/structure.md`.

## Where business logic goes

- Controllers stay thin: authorize, validate, call one service method, shape
  the response. Multi-step persistence belongs in a service class.
- A class that owns a lifecycle orchestrates; it does not implement every step
  inline. Extract collaborators before a class reaches ~600 lines (core CI
  enforces a 600-line ceiling on PHP classes).
- Errors are thrown, never union-returned. "Find or 404" is a one-line call to
  a shared `findOrFail` helper that throws `NotFoundHttpException` — never a
  hand-rolled `Model|JsonResponse` union.

## Laravel first

When Laravel provides an official mechanism (routing, DI, events, queues,
notifications, gates), use it. Magna extends Laravel; it does not compete with
it. The exceptions above (HasRoles, Settings classes, Entry API) exist for
documented reasons — follow them as stated, and do not invent further
deviations.
