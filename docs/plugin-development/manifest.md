# magna.json — the plugin manifest

> Verified against Magna core 1.7.6 and Plugin SDK 1.9.0 (2026-12-26).
> Schema: `vendor/magna-cms/plugin-sdk/schema/magna.schema.json` (JSON Schema
> draft-07). Validate locally with `php artisan magna:plugin:validate <name>`.

## Required fields

```json
{
    "name": "acme/blog",
    "displayName": "Acme Blog",
    "description": "Blogging for Magna.",
    "version": "1.0.0",
    "author": "Acme",
    "license": "MIT",
    "compat": { "magna": "^1.7", "php": "^8.3" },
    "entry": "Acme\\Blog\\BlogPlugin",
    "permissions": [
        "blog.posts.view",
        "blog.posts.manage"
    ]
}
```

- `name`: lowercase `vendor/package`, must match the Composer package name.
- `version`: semver. **The manifest version must exactly equal the published
  git tag** — the marketplace installer verifies this and rolls back an
  install whose manifest disagrees with the tag.
- `compat.magna`: semver constraint against the Magna core version. This is
  the real compatibility gate; keep it honest (`^1.7` if you use 1.7 APIs).
- `entry`: fully-qualified class extending `Magna\Plugins\Plugin`.
- `name` pattern (schema): `^[a-z0-9]([a-z0-9_-]*[a-z0-9])?/[a-z0-9]([a-z0-9_-]*[a-z0-9])?$`.
  The package segment may not be a reserved core slug: `admin`, `audit`,
  `auth`, `blocks`, `content`, `delivery`, `install`, `management`, `media`,
  `plugins`, `privacy`, `settings`, `users`, `webhooks`.
- `permissions`: dot-separated keys (`plugin.resource.action`), prefixed with
  your plugin's short name. Schema pattern `^[a-z0-9-]+(\.[a-z0-9-]+)+$`: at
  least two segments, each lowercase letters, digits and dashes only — an
  underscore or capital letter makes the manifest invalid and the plugin is
  rejected at discovery. Registered on enable; checked with
  `Gate::authorize('blog.posts.manage')`.

## Optional fields

- `requires`: hard dependencies on other plugins —
  `{ "magna-cms/pages": "^1.0" }`. Each must be enabled and
  version-compatible before this plugin boots; dependencies boot first; a
  dependency another enabled plugin requires cannot be disabled.
- `conflict`: plugin names this plugin cannot coexist with —
  `{ "other/cache": "*" }`. Enabling both is refused.
- `provides`: capability hints shown in the admin UI —
  `{ "blocks": true, "api": true }`.
- `uninstall`: what `magna:plugin:uninstall --purge` drops —
  `{ "tables": ["blog_posts"], "contentTypes": ["article"] }`. Declare every
  table you create, or purge leaves orphans. `uninstall.settingsGroups`
  lists the plugin's settings groups removed on purge (core groups are
  refused).
- `icon`: optional relative path inside the plugin to an `svg`, `png`, `jpg`,
  `jpeg` or `webp` file (no `..`, no leading `/`, no URL).

## Distribution gotchas (learned the hard way)

- The manifest `version` must equal the git tag you publish (a leading `v` on
  the tag is fine).
- Keep the default branch's `magna.json` release-accurate: do next-version
  work (a bumped `version` or `compat.magna`) on a separate branch, not on the
  branch your release is cut from.
- Packagist does not re-read a force-moved tag. Never retag; publish a new
  patch version instead.
