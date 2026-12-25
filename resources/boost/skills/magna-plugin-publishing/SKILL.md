---
name: magna-plugin-publishing
description: Prepare a Magna CMS plugin or theme release for the marketplace — version and tag discipline, compatibility declarations, zip packaging, release checks and post-install verification. Use when tagging, packaging, publishing or debugging a failed install/update of a Magna plugin or theme.
---

# Magna plugin and theme publishing

Read `vendor/magna-cms/devtools/docs/plugin-development/packaging.md` and `pitfalls/common-errors.md` first.

## Release checklist

1. **Gates green**: `composer plugin-check -- vendor/package`; `php artisan magna:plugin:validate vendor/package --json` clean (themes: `magna:theme:check`, Pages plugin).
2. **Versions agree**: `magna.json` (or `theme.json`) `version` == the tag you will push == CHANGELOG entry. Releases step the patch digit unless a minor/major bump is an explicit decision.
3. **Compatibility honest**: `compat.magna` reflects the newest core API you use; composer.json requires `magna-cms/plugin-sdk` with a low caret (`^1.0`) — the host core owns the SDK.
4. **Default branch manifest accurate**: do not leave a next-version manifest on the default branch when publishing; do dev work on a separate branch.
5. **Uninstall complete**: `uninstall.tables` / `contentTypes` list everything you create.
6. **Package**: zip with PHP `ZipArchive`, forward-slash entries, no `vendor/`, `node_modules/`, `tests/`, VCS or local tool files. Generate a `.sha256` sidecar.
7. **Tag and push**: annotated tag `vX.Y.Z` (or the repo's established tag style). Never force-move a published tag; fix mistakes with a new patch release.
8. **Prove it**: install the artifact on a clean Magna install, enable, smoke-test the main screens, then `uninstall --purge` and confirm no orphans.

## After publishing

- Marketplace/Packagist sync is not instant; the site's catalogue is cached up to about an hour.
- If an install rolls back: compare manifest version vs tag first.
- If a site shows a phantom update after a manual deploy: disable + enable the plugin to re-sync its record.

## Never

- Publish without running the gates.
- Raise the SDK requirement above what supported cores ship.
- Retag, or edit a released tag's contents.
