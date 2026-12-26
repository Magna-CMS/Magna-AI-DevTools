# Theme structure

> Verified against Magna core 1.7.6 and Plugin SDK 1.9.0, Pages plugin 0.9.4-alpha (2026-12-26).
> Manifest class: `Magna\Themes\ThemeManifest`. Validate
> with `php artisan magna:theme:check` (Pages plugin).

Themes live in `themes/{vendor}/{package}/` with a `theme.json` manifest.

## theme.json

```json
{
    "name": "acme/corporate",
    "displayName": "Acme Corporate",
    "description": "A corporate site theme.",
    "version": "1.0.0",
    "author": "Acme",
    "license": "MIT",
    "compat": { "magna": "^1.7.6" },
    "screenshot": "screenshot.png",
    "tags": ["business", "corporate"]
}
```

Enforced: `name` and `version`. Always set `compat.magna` anyway — when
missing it silently defaults to `^1.0`, which over-claims compatibility.
**`name` must equal the package identity** (vendor/package of the directory
and of the distributed package) — a mismatch breaks installs and updates.

Optional fields:
- `displayName`, `description`, `author`, `license`, `screenshot`,
  `homepage`, `tags`.
- `type`: `"magna-theme"` (default) or `"magna-theme-addon"`. **Any other
  value — including a bare `"addon"` — silently becomes a normal theme and
  its `extends`/`pairsWith` are ignored.**
- `extends`, `pairsWith`, `priority`: addons only — see addons-and-kits.md.
- `compat.plugins`: `{ "vendor/package": "^1.0" }` — plugin requirements,
  checked against enabled plugin versions at activation (not install).
- `blockSeeds`, `demoContent`: starter content (see addons-and-kits.md).

Source: `src/Magna/Themes/ThemeManifest.php`.

## Layout

```
themes/acme/corporate/
├── theme.json
├── screenshot.png
├── tokens.json       # optional design tokens (supports a "dark" key)
├── views/            # Blade templates
└── assets/           # css/js/images, served through the theme asset route
```

## Rules `magna:theme:check` audits

The audit is implemented by the page-builder plugin (`magna-cms/pages`)
against core's `ThemeAudit` interface. Full rule list:
`reference/blocks-builder-themes.md`.

- Manifest validity (fields above).
- `tokens.json` (optional) must be valid JSON; token values may not contain
  `;` or `(` (CSS-injection guard).
- **Restricted view rules**: theme Blade views are presentation only — no
  `app()` calls, no direct model queries, no raw PHP business logic. Data
  arrives from core/page-builder context. Views that violate the restricted
  rules fail the check.

## Assets

Reference assets with `magna_theme_asset()`, not hardcoded `/themes/...`
paths — the asset route handles versioning and cache busting. The helper needs
core >= 1.7.6 (hence `compat.magna` `^1.7.6`). The route
serves a closed whitelist of file extensions; an asset type outside it 404s
(see `reference/blocks-builder-themes.md`).
Keep CSS in asset files, not inline style blocks, so pages stay cacheable.

## Working with the page builder

Magna Pages (the page builder) renders block documents into theme templates.
A theme provides the frame (layouts, headers/footers, tokens); page content
belongs to the builder. Theme `blockSeeds` can ship starter block content.
For a full starter site (pages, menus, templates, settings), ship a site kit
(see addons-and-kits.md) rather than hardcoding content in views.
