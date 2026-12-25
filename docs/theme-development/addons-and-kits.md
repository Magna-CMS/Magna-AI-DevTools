# Theme addons, site kits and safe theme updates

> Verified against Magna core 1.7.6 and Plugin SDK 1.9.0, Pages plugin 0.9.4-alpha (2026-12-26).
> Source of truth: `src/Magna/Themes/`, `vendor/magna-cms/pages/src/SiteKit/` and `vendor/magna-cms/pages/src/Console/` (page-builder plugin `magna-cms/pages`, public repo `Magna-CMS/Magna-Pages`; `magna:theme:check`, `magna:theme-addon:make` and `magna:site:*` are its commands, not core's). Full reference: `docs/reference/blocks-builder-themes.md`.

Core parses theme and addon manifests, applies addon precedence, and installs themes (backup, then directory swap). Auditing, view resolution and theme content need the page-builder plugin enabled: core only defines those contracts (`ThemeAudit`, `ThemeContentImporter`, `ThemeContentUpdater`, `ThemeContentRemover`); the plugin implements them.

## 1. Building a theme addon

An addon styles a **paired plugin's** blocks inside a host theme, without forking either.

### Scaffold

```bash
php artisan magna:theme-addon:make acme/shop-for-aurora --extends=acme/aurora --pairs-with=acme/shop
php artisan magna:theme:check acme/shop-for-aurora
```

- `--pairs-with` is mandatory (repeatable). `--extends` defaults to `*` (any theme). The command refuses an existing directory.
- It writes `theme.json`, an empty `views/blocks/`, and `tokens.json` containing `{"colors": {}}`.

### Manifest

```json
{
  "name": "acme/shop-for-aurora",
  "displayName": "Shop for Aurora",
  "version": "0.1.0",
  "compat": { "magna": "^1.0" },
  "type": "magna-theme-addon",
  "extends": "acme/aurora",
  "pairsWith": ["acme/shop"],
  "priority": 10
}
```

| Field | Rule (`ThemeManifest::fromArray`) |
|---|---|
| `type` | Exactly `"magna-theme-addon"`. Any other value (including `"addon"`) makes it a normal theme and the next three fields are ignored. |
| `extends` | Required. A valid `vendor/name` host theme, or `"*"`. Anything else throws `InvalidThemeException`. |
| `pairsWith` | Required, non-empty list of plugin names (the plugin manifest `name`, e.g. `magna-cms/pages`). |
| `priority` | Integer, default `0`; higher wins ties. |

### Precedence and what it can touch

`ThemeManager::activeAddons()`: installed + core-compatible + (`extends` equals the active theme or `*`). Sort: host-specific before `*`, then higher `priority`, then name. No activation step; an addon can never be activated as the theme.

View chain for a block: `addon → theme → plugin default → core default`. Constraints enforced in `ThemeViewResolver::blockView()`:

- An addon view is only consulted when the block's **registering plugin** is in that addon's `pairsWith`. Core blocks can never be overridden by an addon; `views/blocks/heading.blade.php` in an addon does nothing.
- Addons may ship **only** `views/blocks/*` (audit error otherwise). No layout shell, no system views.
- `tokens.json` is **additive**: a variable the host theme declares wins; the addon only contributes new ones (including `dark` values).

Same view rules as any theme (no `<script>`, no `app()`/queries, restricted `{!! !!}`): see the reference doc's audit section. Reference addon: `themes/magna-cms/studio-pages-kit`.

Removing an addon breaks nothing: the paired plugin's blocks fall back to their own default views.

## 2. Shipping a starter site as a site kit

A site kit is a JSON bundle (`"format": "magna-site-kit"`, `"version": 1`) of pages, template parts, menus, patterns, settings, and plugin sections. A theme ships one (or more) at `starter/*.json`.

### Author it in the builder, then export

1. Build the demo site on a scratch install with the theme active.
2. `php artisan magna:site:export themes/acme/aurora/starter/site.json`.
3. Hand-clean: remove environment facts, set stable slugs, make sure every `blocks_data` id is unique per document (ids need only be unique, not ULIDs), drop unneeded rows.
4. Declare it (optional) in `theme.json`:

```json
"demoContent": ["starter/site.json"]
```

Without `demoContent`, **every** `starter/*.json` is treated as demo content. Declare it when you keep optional bundles (e.g. an alternative header/footer) that must not be imported with the demo. Paths must be real `.json` files inside `starter/`; `../` escapes are refused. Bundles over 25 MB are refused.

### Kit authoring rules

- Cross-reference by slug or handle, never id. Page rows have no `parent` key (Pages 0.9.4-alpha).
- `settings.home_page_slug` / `not_found_page_slug` name pages by slug.
- Media is referenced by id and is **not bundled**. Prefer theme `assets/` URLs (`/theme-assets/<vendor>/<theme>/<path>`) in starter content, or accept that media must be re-attached.
- Plugin entities a page references (forms, products…) must travel as plugin sections: a top-level key containing `:` (e.g. `forms:forms`). A plugin contributes them by implementing `RegistersSiteKitSections` and `SiteKitSection`:

```php
public function key(): string;                                    // 'myplugin:things' (must contain ':')
public function export(): array;                                  // deterministic order
public function diff(array $rows): array;                         // {added, changed, localOnly}
public function apply(array $rows, ?string $actorId = null): int; // upsert; skip malformed rows
```

  Add `RemovesSiteKitRows` (`keep(array $row): ?string`, `remove(array $rows, ?string $actorId = null): int`) to let demo-content removal take those rows back out. A section the target site does not have is skipped and reported, not fatal.
- Block handles in the kit must exist on the target site, or the page fails validation. Declare plugin dependencies in `compat.plugins` if your demo needs them.
- Use theme `blockSeeds` for how freshly inserted blocks start, not kit content.

### Check, diff, apply

```bash
php artisan magna:site:diff themes/acme/aurora/starter/site.json   # read-only: pages, templates, menus, plugin sections (not patterns/settings)
php artisan magna:site:sync themes/acme/aurora/starter/site.json   # upsert, one transaction
```

`sync` **upserts**: it replaces a page's whole document when slug+locale already exist and writes `maintenance_mode`. It never deletes pages or other rows absent from the kit, but a menu named in the kit has all its items deleted and replaced. Use it for staging → production promotion or for your own scratch site, **not** for pushing a theme's demo onto a site people edit. Admin install flow uses the add-only importer instead (§3).

## 3. Theme content lifecycle (what the admin flows do)

| Event | Mechanism | Effect on site content |
|---|---|---|
| Install "with demo data" | `ThemeContent::import()` → `ThemeContentImporter::importMissing()` | Adds pages/templates (slug+locale free), menus (handle missing or empty), patterns (name free). Existing rows are `skipped`, never replaced. Home / 404 set only if unset; maintenance mode untouched. |
| Update of the **active** theme | `ThemeInstaller::place()` → `ThemeContentUpdates::apply()` → `ThemeContentUpdater::update()` | Three-way merge (below). |
| Update of an inactive theme | files only | No content change. |
| Update with no page builder | `ThemeSiteKit::updateNotice()` | Files only; the admin is told the bundle names and the sync command. |
| Remove theme "with demo data" | `ThemeManager::remove($name, removeDemo: true)` → `ThemeContentRemover` | Removes only rows still byte-identical to the bundle and not referenced by anything that stays; explains each kept row. |

## 4. Updating a theme without clobbering admin edits

`ThemeInstaller::place()` order matters: it snapshots the **outgoing** bundles *before* swapping files (`ThemeContentUpdates::snapshot()`), backs up the old directory (`storage/app/magna-themes/backups`, last 3 kept), swaps, then merges content.

Per entry, three versions are compared (`ThemeKitUpdater`): base = outgoing bundle, site = current, incoming = new bundle.

| State | Result |
|---|---|
| Site has no such entry | **added** |
| Site equals incoming | nothing |
| Site equals base (never edited) | **updated** to incoming |
| Anything else (edited) | **kept**, listed for review |

Nothing is deleted. Admins resolve kept entries with "Use theme version" (`ThemeContentUpdater::replace()`), which leaves the replaced version restorable from page/menu history (patterns and plugin rows keep no history, so those cannot be restored). Maintenance mode is never changed; home/404 follow the same rule.

What this means for you as the theme author:

1. **Keep entry identity stable across releases.** Rows match by slug+locale (pages/templates), handle (menus), name (patterns), and handle/slug/name/key (plugin rows). Renaming a slug reads as "new page added" plus an untouched old one.
2. **Bump `version`** in `theme.json` on every release: it is what the updater and the marketplace compare.
3. **Ship the full bundle each time**, not a delta. The merge needs the incoming state of every entry.
4. **Keep CSS and views in files** (`assets/`, `views/`): they replace wholesale on update. Anything you want an admin to be able to edit belongs in kit content, which is merged, not replaced.
5. **Do not rely on `magna:site:sync` for delivery**: it overwrites edits. Use the install/update flow, which runs the merge.
6. Assets keep working across updates: URLs carry `?v=<content hash>`, so the immutable one-year cache never serves stale files.
7. `compat.magna` is checked at install/update (`ThemeInstaller::place()` refuses an incompatible package). `compat.plugins` floors are checked only at **activation**, so an update of the already-active theme is not blocked by a raised plugin floor. Raise floors only for features the rendering needs.
8. Upload path: a zip containing `theme.json` at its root, built with forward slashes (PHP `ZipArchive`; never PowerShell `Compress-Archive`), passes `magna:theme:check` clean, and updates in place if the `name` matches an installed theme.

### Pre-release checklist

```bash
php artisan magna:theme:check acme/aurora          # errors fail; read warnings
php artisan magna:site:diff themes/acme/aurora/starter/site.json
```

Then confirm: `name` equals `vendor/name` of the directory and package; `version` bumped; every `blocks_data` id unique per document; `starter/` contains only intended `.json`; `tokens.json` values contain no `;` or `(`; every asset uses an extension in `css js woff2 woff svg png jpg jpeg webp ico`.

## Rules for agents

Do:
- Write `"type": "magna-theme-addon"` with `extends` and a non-empty `pairsWith`; scaffold with `magna:theme-addon:make`.
- Put only `views/blocks/<handle>.blade.php` and additive `tokens.json` in an addon, for blocks registered by a paired plugin.
- Export kits from a real built site, then clean them; reference by slug/handle; ship one complete bundle per release.
- Declare `demoContent` whenever `starter/` holds more than the demo bundle.
- Add a `SiteKitSection` for any plugin entity a page can reference.
- Keep slugs, handles and pattern names stable between releases so the three-way merge can match entries.
- Run `magna:theme:check` and `magna:site:diff` before releasing.

Don't:
- Don't expect an addon to restyle core blocks, ship a layout, or override host tokens.
- Don't use `magna:site:sync` to deliver a theme to a site with admin-edited content.
- Don't assume media travels with a kit.
- Don't put admin-editable content in theme views or CSS; it will be replaced on update.
- Don't delete or rename slugs in a release and expect the old page to go away: updates never delete.
- Don't build theme zips with PowerShell `Compress-Archive`.
