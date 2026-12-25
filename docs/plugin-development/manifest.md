# magna.json — the plugin manifest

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
- `permissions`: dot-separated keys (`plugin.resource.action`), prefixed with
  your plugin's short name. Registered on enable; checked with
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
  table you create, or purge leaves orphans.

## Distribution gotchas (learned the hard way)

- Marketplace reads **composer.json from the git tag** but **magna.json from
  the repository's default branch**. If your default branch is open for the
  next dev version, its magna.json `compat` poisons the catalogue entry for
  the released tag. Keep the default branch's manifest release-accurate, or
  release from a branch whose manifest matches.
- Packagist does not re-read a force-moved tag. Never retag; publish a new
  patch version instead.
