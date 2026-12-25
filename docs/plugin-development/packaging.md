# Packaging and distribution

> Written against Magna core 1.7.x marketplace/installer behavior.

## Building a release zip

**Always build plugin zips with PHP's `ZipArchive`** (or a build script that
uses it). Zip entry paths must use forward slashes.

Never use PowerShell `Compress-Archive`: it writes backslash entry paths,
which extract wrongly on Linux servers — the installer then cannot find the
entry class and the install fails in ways that look like a manifest bug.

```php
$zip = new ZipArchive();
$zip->open($target, ZipArchive::CREATE | ZipArchive::OVERWRITE);
foreach ($files as $absolute => $relative) {
    $zip->addFile($absolute, str_replace('\\', '/', $relative));
}
$zip->close();
```

Exclude from the artifact: `vendor/`, `node_modules/`, `tests/`, `.git*`,
local tool configs. Ship a `.sha256` sidecar and verify the published hash.

## Version discipline

- `magna.json` `version` == the git tag, exactly. The installer verifies and
  rolls back on mismatch.
- Never force-move a published tag (Packagist and caches will not re-read
  it). A mistake means a new patch release.
- Releases step the patch digit unless a minor/major is a deliberate,
  explicit decision.

## SDK and core compatibility

- `composer.json`: `"magna-cms/plugin-sdk": "^1.0"` — a plugin runs against
  the SDK the HOST core owns and cannot force an upgrade. Code against the
  oldest SDK minor that has what you need.
- `magna.json` `compat.magna` is the gate users see. If you adopt an API
  added in core 1.7, set `"magna": "^1.7"` — do not leave a stale `^1.0`.
- Remember the manifest-source split: composer.json is read from the TAG,
  magna.json from the DEFAULT BRANCH (see manifest.md). Keep the default
  branch's magna.json release-accurate.

## Checklist before publishing

1. `composer plugin-check -- vendor/package` green.
2. `php artisan magna:plugin:validate vendor/package --json` clean.
3. Manifest version == tag; compat.magna honest; `uninstall.tables` complete.
4. Zip built with forward-slash entries; hash sidecar generated.
5. Install the zip on a clean Magna installation and enable it — the real
   acceptance test. Then uninstall with `--purge` and confirm nothing orphan
   remains.
