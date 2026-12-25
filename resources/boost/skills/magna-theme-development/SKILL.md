---
name: magna-theme-development
description: Build, customise or fix a Magna CMS theme or theme addon — theme.json, Blade views, design tokens, assets, page-builder integration, site kits, and visual verification. Use whenever the task touches anything under themes/ or a package with a theme.json.
---

# Magna theme development

Knowledge pack: `vendor/magna-cms/devtools/docs/` (paths below are relative to it).

## 1. Orient

1. Read `theme-development/structure.md`, then `reference/blocks-builder-themes.md`.
2. If the project has a first-party theme installed under `themes/magna-cms/`, inspect it as the working reference for layout and token conventions.
3. Check which plugins the theme depends on (e.g. the page builder) and their enabled versions: `php artisan magna:plugin:list`.

## 2. Create

- New base theme: copy the structure of a first-party theme; set `theme.json` `name` EXACTLY to the package identity (`vendor/package`), honest `compat.magna`.
- Addon on an existing theme: `php artisan magna:theme-addon:make` (Pages plugin) — then `extends`, `pairsWith`, `priority` per `theme-development/addons-and-kits.md`.

## 3. Build rules

- Views are presentation only: no `app()`, no model queries, no business logic (enforced by the Pages plugin's `magna:theme:check`). Data comes from page/component classes, blocks and data sources.
- Page content belongs to the page builder; the theme supplies layouts, header/footer, tokens and block styling.
- Assets through the theme asset route/helpers, never hardcoded `/themes/...` URLs. CSS in asset files, not inline blocks.
- Starter content ships as a site kit or `blockSeeds`, never hardcoded in views.
- Images: prefer WebP; social share images 1200×630 JPEG.
- Responsive and accessible by default: semantic landmarks, alt text, visible focus, contrast.

## 4. Verify

```bash
# magna:theme:check comes from the Pages plugin (magna-cms/pages)
php artisan magna:theme:check
```

Then visually: open the site in a browser (local dev host), check desktop and mobile widths, fix layout issues, re-check. Use page text/accessibility-tree reads for content checks and screenshots only for visual verification. If HTML changes don't show, bust caches (`?cb=<n>`) and `php artisan view:clear`.

## 5. Ship

Version in `theme.json` == git tag. Build the zip with PHP `ZipArchive`, forward-slash paths. Updates must not clobber admin-edited theme content — see `theme-development/addons-and-kits.md`.
