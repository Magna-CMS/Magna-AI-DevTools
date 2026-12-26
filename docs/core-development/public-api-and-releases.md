# Public API Stability and Releases

> Verified against Magna core 1.7.6 and Plugin SDK 1.9.0 (2026-12-26).

Two things in this repository are a long-term contract with people you will never meet: the **plugin-facing API**, and the **release archive** that live sites apply to themselves. This file covers both.

## Public API stability

Third-party plugins depend on:

- the extension contracts (`Magna\Contracts\*` — `RegistersBlocks`, `RegistersAdminNavigation`, `RegistersAdminResources`, `RegistersSettingsPages`, `RegistersDashboardWidgets`, `RegistersCommands`, `ExtendsEntryForm`, `ExtendsEntryTable`, `SiteKitSection`, …),
- the plugin base class and lifecycle hooks (`Magna\Plugins\Plugin`, including `upgrade()`),
- fired events and their **payload shapes**, and hook points,
- reusable traits documented for plugin authors (for example `Media\Concerns\IngestsMedia`),
- the manifest format (`magna.json`).

Treat all of these as a published contract, not implementation detail.

### Rules

1. **Do not change a public method signature, a contract interface, or a fired event's payload shape** without first checking for callers. Search every plugin you can reach, including first-party plugins in `plugins-dev/` and the SDK's own tests.
2. **Deprecate first.** If a break is unavoidable, mark the old method `@deprecated`, keep it working for at least one release, document the replacement, and remove it only in the next major.
3. **Document breaking changes and migration steps** in the upgrade notes and in the developer-manual page for that API. (`CHANGELOG.md` and `UPGRADING.md` are maintained by the core maintainers outside the public repository; both paths are gitignored there.) A changelog line alone is not enough.
4. **Prefer extending an existing contract** to adding a new one for a single plugin's benefit. Don't branch core on "is plugin X installed" — put it behind a contract or hook.
5. Design for third-party developers, not only first-party plugins.
6. None of this applies to internal classes under `src/Magna/*` that no contract exposes; normal refactor rules apply there.

Semantic versioning:

| Bump | Means |
|---|---|
| Patch `x.y.Z` | bug fixes; drop-in |
| Minor `x.Y.z` | backwards-compatible additions; deprecations may be announced but keep working for the rest of the major |
| Major `X.y.z` | may contain breaking changes, each listed with a migration step; previously deprecated API is removed here |

### The SDK relationship

The contracts live in a **separate package**, `magna-cms/plugin-sdk` (namespace `Magna\Contracts`, plus `Magna\Plugins`, `Magna\Admin\Nav`, `Magna\Captcha`). Core requires it from Packagist (`^1.7` at the time of writing) and plugins require it too.

- A contract is **semver-guaranteed from the SDK release that introduced it**. Adding a method to an existing interface breaks every implementer, so extend with a **new optional companion interface** instead (the SDK did this for `RemovesSiteKitRows`, a companion to `SiteKitSection`, "so every existing section stays loadable").
- A contract must exist in a **tagged SDK release**, not only in a local copy. A contract that existed only in an unversioned source copy was lost on a fresh checkout and every plugin class implementing it became unloadable.
- A plugin cannot outrun the core SDK. The `vendor/` SDK in a running site is core-owned: plugin installs must not bump it, and a plugin's declared compatibility (`compat.magna` in its manifest) is the real gate on what core versions it supports.
- **Publish an SDK release to Packagist before building a core release that depends on it.** The archive bundles whatever the SDK constraint resolves to at build time.
- The developer manual (plugin SDK docs) is the canonical user-facing documentation. When you add or change a public API, update the relevant page and keep its code examples in sync with the implementation — no stale signatures after a rename. For a breaking change the page must say what changed and how to migrate. Skip docs for internal-only changes.

### Changes to the permission, route and config surface

- Register every dotted permission in `PermissionRegistry` before checking it; unregistered keys are denied and logged.
- A new core config key goes in `src/Magna/Config/defaults/magna.php` — **never only** in `config/magna.php` (a site-owned file that a core update never replaces) and not in `config/defaults/`. A key defined only in `config/magna.php` reaches fresh installs and never reaches updated ones: the code arrives, the key does not, and `config()` answers null with no error anywhere. A test (`tests/Feature/Updater/CoreConfigDefaultsTest.php`) fails if you forget.

## How a core release is made

A release is a **one-click, extract-and-run ZIP**. A site owner uploads it to a domain root, extracts, and the web installer runs; an existing site applies it through its own updater. Never hand out a raw checkout or `git archive`: those omit `vendor/` and compiled assets and serve from the wrong directory (a bare extract returns 403).

### Version and cadence

- The version is the constant `MagnaServiceProvider::VERSION` (currently `1.7.x`). The builder refuses a version argument that does not match it.
- Core releases **step the patch digit** (`1.7.5` → `1.7.6`). A minor or major bump is a deliberate maintainer decision, never automatic.
- Tags are `v<version>` (`v1.7.6`); a tag containing `-` (`v1.8.0-beta`) is a pre-release.
- **Tags are immutable. Never retag or force-move a published tag.** Downstream consumers (the archive's recorded version, the published hash, Packagist's view of a tag) do not follow a moved tag; fix forward with the next patch version.

### The maintainer sequence

```bash
# 0. SDK first, if the release depends on a new SDK version: tag it and let Packagist pick it up.

# 1. bump MagnaServiceProvider::VERSION, update CHANGELOG.md (and UPGRADING.md if migration steps exist)

# 2. compile panel assets (the builder aborts if public/build is missing)
npm run build

# 3. build: runs the release gates, then stages, zips, self-verifies
php bin/build-release.php            # version from MagnaServiceProvider::VERSION
php bin/build-release.php 1.7.6      # or pinned explicitly

# 4. verify the archive in an empty directory (use a real unzip tool, not Windows Expand-Archive)
php artisan package:discover         # must exit 0 — no fatal from any provider
php -S 127.0.0.1:8912 index.php      # GET / must 302 to /install; /install must 200

# 5. publish
php bin/publish-release.php 1.7.6 --dry-run
php bin/publish-release.php 1.7.6
```

Build from the **main checkout**, not a linked worktree: the release gates include plugin gates whose analysis is only reliable there.

Pushing a `v<version>` tag also triggers `.github/workflows/release.yml`, which runs the test suite on PHP 8.3 and 8.4 (plus PHPStan and Pint), then runs the same `bin/build-release.php` and attaches both artefacts to the GitHub Release (pre-release when the tag contains `-`). Because CI uses the builder, the published archive is the self-verified, root-forwarder ZIP — never a source tarball.

### Release gates

`bin/build-release.php` runs `bin/support/release-gates.php` before staging a single file, cheapest first, fail-fast:

1. `composer validate --no-check-publish` (not `--strict`: some exact pins are deliberate)
2. `composer audit`
3. `pint --test`
4. `phpstan analyse` (level 9)
5. `psalm --taint-analysis`
6. fast core suite — `Unit,Feature`
7. full suite — `Unit,Feature,FirstPartyPlugins`, after `config:clear`

Both suite gates run serially under `bin/suite-lock.php` (bounded wait). The release scope is the **named** `FirstPartyPlugins` suite, not the whole-`plugins-dev` glob, so another product's tests can never veto a core release.

`--skip-gates` is for one case only: a hotfix while an unrelated gate is red. It prints a red "ships unverified" banner and the tag pipeline still runs tests, PHPStan and Pint. Inside GitHub Actions `bin/build-release.php` skips its in-process gates; `release.yml` runs only tests, PHPStan and Pint — validate, audit and Psalm run only in local builds and `ci.yml`.

### What the builder guarantees

- `vendor/` bundled, production dependencies only (`composer install --no-dev --optimize-autoloader`, resolved from Packagist, including the SDK).
- Compiled `public/build/` bundled.
- A root forwarder (`index.php`, `.htaccess`, `web.config`) so the archive works extracted to a domain root where the document root cannot be repointed.
- Clean state: no `.env`, dev database, logs, keys, tests, docs, benchmarks or `plugins-dev/`; a fresh writable `storage/` and `bootstrap/cache` skeleton.
- `magna-release.json` at the archive root: the release's own account of which paths it owns, what it requires (PHP floor, oldest upgradable version), which core classes it retired since `--removed-since`, and what to check afterwards. It also ships `bootstrap/update/engine.php`.
- `verify_release()` refuses an archive whose manifest fails the updater's own rules, claims a path the archive lacks, or whose engine is missing or does not match its stated hash.
- `downloads/magna-cms-v<version>.zip` plus `…zip.sha256` (`sha256sum` format).
- `--vendor-strategy=replace` (default) swaps the site's `vendor/`, `composer.json` and `composer.lock` for the archive's; `keep` leaves vendor alone beyond the SDK, for a hotfix that must not touch it — say so in the notes.

The removed-classes diff needs tags reachable (`fetch-depth: 0` in CI); without git the manifest says `null` and updated sites scan for stale classmap entries on their next boot.

### `publish-release.php`

Publishing is a script, not five steps to remember: annotate and push the tag, create the release, attach **both** the archive and its `.sha256`, then re-download the published asset and compare its SHA-256 with the local sidecar. Do **not** use a bare `gh release create` — a release once went out without its sidecar and nothing noticed for days.

It **refuses** (it never warns and continues) when:

- the archive or sidecar is missing,
- the sidecar does not match the archive,
- the archive's own manifest names a different version from the tag,
- there are no release notes anywhere,
- the tag already has a release (to avoid a duplicate or clobbering a hand-published one).

Notes come from `downloads/v<version>-release-notes.md` if present, else from the annotated tag's message — the same order the workflow uses. `--repo=<owner/name>` overrides the target repository; the `gh` CLI must be authenticated.

The `.sha256` value is what the update feed publishes as the archive checksum; the updater refuses to apply a download that does not hash to it.

## Core update delivery — constraints worth knowing

An update is applied by the release a site is **already running**, which is the source of most delivery bugs.

- **A release cannot deliver a path it introduces to an old updater's list.** Before 1.4.4 the overlay used a list frozen in the *old* code (`Magna\Updater\CoreOwnedPaths`). A path added to that list in release N never lands on a site updating from N−1. Hence: anything a release cannot boot without goes inside `src/Magna`, `app`, `bootstrap`, `routes` or `database/migrations` — the paths every updater ever shipped has overlaid. Core's config defaults live in `src/Magna/Config/defaults/` for exactly this reason.
- **A new core-owned prefix goes into `Magna\Updater\Engine\PathGuard` one release before a manifest names it.** The guard that checks a manifest is the one already installed; a prefix and its first use in the same release is refused everywhere.
- **`bootstrap/update/engine.php` stays a closure that declares nothing and names no `Magna\` symbol.** `EngineLoader::refuse()` checks it at build and on every site; `tests/Feature/Updater/ShippedEngineTest.php` fails first.
- **Every `composer` argument the update kernel passes must be one Composer 2 accepts** (`ComposerRequireArgumentsTest` asks the installed Composer).
- **Core views live under a core-owned path** (`src/Magna/...`), never `resources/`, or an update delivers code that names a view the site never received. An architecture test guards it.
- **A compiled `vendor/` classmap is not refreshed by a path overlay.** The manifest's removed-classes list and the stale-classmap scan exist for this; keep them in mind when you delete or rename a class.
- **After a release that adds a path, read that path back on a site that *updated* (not a fresh install)** before calling it delivered. A missing path reads as null everywhere and the panel still says "up to date". On the site, `php artisan magna:core:status` reports what arrived. CI's `upgrade-matrix` job proves the hop from several earlier releases on every push.
- Views, assets and fonts that the panel references must be shipped alongside the code that names them; a missing icon font renders every icon as its ligature text with no error anywhere.

## Pre-release checklist for core

- [ ] `MagnaServiceProvider::VERSION` bumped; `CHANGELOG.md` updated; `UPGRADING.md` has migration steps for any breaking or manual change.
- [ ] `vendor/bin/pint --test`, `vendor/bin/phpstan analyse`, full `vendor/bin/pest` green (the release gates repeat this).
- [ ] New config keys are in `src/Magna/Config/defaults/magna.php`.
- [ ] New updater-owned paths follow the two-release rule above.
- [ ] SDK dependency published to Packagist first, if the release needs a newer SDK.
- [ ] `public/build` freshly built.
- [ ] Archive verified in an empty directory (`package:discover` exits 0; `/` redirects to `/install`).
- [ ] Release notes present (`downloads/v<version>-release-notes.md` or an annotated tag message).
- [ ] Published with `php bin/publish-release.php`; the post-publish hash check passed.
- [ ] On an *updated* site, `php artisan magna:core:status` shows the new version and every owned path.

## Plugin releases (for first-party plugin repos)

Each plugin is its own repository with its own tag. Two invariants break marketplace installs when missed (`Magna\Marketplace\PluginInstaller::verifyInstalledManifest()` rolls the install back):

- The manifest `name` in `magna.json` must equal the Composer package name in `composer.json`.
- The manifest `version` must match the published version (a leading `v` on the tag is fine). Packagist will not re-read a force-moved tag, so fix mistakes with a new patch release.
- Keep `composer.json` and `magna.json` coherent at release time, and keep the default branch's `magna.json` release-accurate.
