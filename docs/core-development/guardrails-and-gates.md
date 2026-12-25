# Guardrails and Gates

> Verified against Magna core 1.7.6 and Plugin SDK 1.9.0 (2026-12-26).

Quality in Magna core is enforced by machinery that fires on its own at every chokepoint, not by memory. Two layers:

1. **Guardrail tests** — Pest tests under `tests/Feature/Architecture/` that fail when structure rots.
2. **Gates** — hooks, CI and release checks that run the linters, analyser and tests.

**A red gate means fix the code.** Never `--no-verify`, never a PHPStan baseline, never an `@phpstan-ignore`, never raise a ratchet or add an allowlist entry to get past a failure. Allowlists, pins and ratchets only shrink.

## The architecture guardrails

All live in `tests/Feature/Architecture/ArchitectureTest.php` unless noted. They read the source tree directly and do not boot the application. Run them alone with:

```bash
php artisan config:clear
vendor/bin/pest tests/Feature/Architecture
```

| Rule | Exact limit / behaviour |
|---|---|
| Strict types | Every class in the `Magna` namespace declares `strict_types=1` |
| No debug calls | `dd`, `ray`, `var_dump`, `var_export`, `print_r` are never used |
| Management base | Every class in `Magna\Management\Controllers` extends `ManagementController` |
| No `DB` facade | Management controllers do not use `Illuminate\Support\Facades\DB` |
| `findOrFail` shape | `ManagementController::findOrFail` returns the single type `Model` (reflection check) |
| JSON resources | Every class under a `Http/Resources/` directory extends `JsonResource` |
| **God-class ceiling** | **No PHP class under `src/Magna` exceeds 600 lines.** The allowlist holds Filament admin *pages* only (declarative UI surfaces). Never add a service, manager or controller; split it |
| Admin access gate | Every Filament page and resource declares who may open it (`canAccess()`); the only exemptions are the dashboard and the profile page, named individually |
| NOT NULL timestamps | No `->timestamp('col');` without `nullable`/`default`/`useCurrent` in core or first-party plugin migrations (MySQL rejects it; SQLite hides it) |
| Raw Blade output | `{!! !!}` only in a named allowlist of views, each with a written reason |
| Theme raw output | Same rule for `themes/` views; **skips loudly** where the directory is absent (CI) |
| Management authorization | Every public action in a management controller (and the preview-token controller) contains its own `Gate::authorize` call in its body |
| Livewire authorization | A public Livewire method whose own body touches persistence/storage contains `Gate::authorize`, or is exempt with a stated reason |
| Archive extraction | `ZipArchive::extractTo()` only in `Backup/RestoreService.php` and `Licensing/PackageExtractor.php`, behind `ZipEntryGuard` |
| No Response unions | No protected/private controller method declares a return type mixing a `Response` subtype with anything else |
| No hand-rolled 404 | No `not found` JSON built by hand in a management controller |
| Raw environment | `getenv(` only in `Runtime.php` and `ProcessComposerRunner.php` |
| **Line width** | **No PHP source line over 400 characters** (one shrink-only allowlist entry remains) |
| Core view paths | Core views live under a path a core update replaces; none sit in the app's `resources/views`, and none are referenced by the old unnamespaced name |<!-- doc-lint-ignore: resources/views -->
| **Blade ceiling** | **No Blade view over 300 lines** (shrink-only allowlist keyed by relative path); also applied to `resources/views` |<!-- doc-lint-ignore: resources/views -->
| Views don't fetch | No `app(` or `::query(` in a Blade view; the two allowlisted block views have no backing class |

Other architecture-folder tests:

- `PluginInstallIdentityTest` — an install has exactly one identity, `Magna\Support\InstallFingerprint`; plugin code must not derive its own.
- `ProductionDependencyTest` — shipped code never imports a class that exists only in `require-dev` (production runs `composer install --no-dev`, so it would compile on every dev machine and die for the first customer who touched the feature). If core needs a package at runtime, it belongs in `require`.
- `DuplicationTest` — the clone ledger (below).
- `PluginArchitectureTest` — rules that follow first-party plugins (below).

## Shrink-only ratchets

A ratchet pins today's number or list. It may go **down or disappear; never up**. After real work shrinks something, lower its pin or delete the entry in the same change. A stale or raised pin is a review failure.

| Ratchet | What is pinned |
|---|---|
| **Big-class pins** | A handful of classes near the 600-line ceiling (e.g. `PluginManager`, `EntryManager`, `LicenseClient`, `BlockEditor`, a few admin pages and `MediaIngestor`) are pinned at their current line count. Exceeding a pin fails like exceeding the ceiling. **Never add a class to the pin list** — a class approaching 600 lines is decomposed instead. The global ceiling is meant to step down to 500 once every pin is below it |
| **`app()` call sites** | Every file's count of `app(` occurrences is pinned (Filament pages, Livewire components, and the sanctioned static gateways `Settings`, `Entry`, `User`). A higher count, or any count in an unpinned file, fails. The scan is a text grep that **does not skip comments** — a docblock explaining why the container was not used counts. Write the explanation around the name ("service location"), never spelling the helper |
| **PHPStan `excludePaths`** | `phpstan.neon.dist` excludes only two entries (a reusable trait offered to plugin authors, and a Livewire component with runtime-mutated nested arrays). The test holds the list to that set. Retiring one means deleting it from **both** `phpstan.neon.dist` and the test. Adding one is a regression: new code arrives type-clean |
| **Line-width allowlist** | One file still over 400 characters; remove its entry when fixed |
| **Blade-ceiling allowlist** | Views still over 300 lines; remove entries when split |
| **Raw-output / archive / getenv allowlists** | Named, commented exceptions; new entries are argued in review, never added to silence a failure |

Escape hatch for the `app()` pin when you really need a dependency in a Filament page: ask for it by type in the action closure or the Livewire action method; the framework resolves it.

## Duplication ledger

`tests/Feature/Architecture/DuplicationTest.php` makes every code clone a **decision**, not an accident.

- The scanner is `tests/Support/CloneScanner.php`: a token-level detector. A clone is the same program text twice — identical token streams after whitespace, comments and **variable names** are set aside. Identifiers, strings and numbers stay literal.
- Minimum clone size: **75 normalised tokens** (`CloneScanner::WINDOW`), with at least 12 distinct tokens in the window (long literal arrays are data, not clones).
- Scope: `src/Magna`, `app`, and first-party plugin `src/` directories. Deliberately skipped: `tests/` (set-up repetition is a feature) and `database/` (migration boilerplate).
- Every detected clone is either **extracted** into a shared collaborator, or **accepted** in the `$accepted` array of the test **with a written reason**.

Entry format — content-addressed, one line per accepted clone:

```php
'<fingerprint> <fileA> <-> <fileB>' => 'reason in plain words',
```

```php
'41fec5e0abaf src/Magna/Content/FieldTypes/MarkdownField.php <-> src/Magna/Content/FieldTypes/TextareaField.php'
    => 'field-type family; parallel small classes are the FieldType contract working as designed',
```

The fingerprint hashes the clone's normalised token text. Editing **either** copy changes it, so:

- a new clone fails with `New duplication detected` and prints the key to paste (accept it only with a real reason);
- an accepted clone that no longer exists or whose content changed fails as **stale** — the entry must be **removed**. The list only shrinks or is consciously re-justified; it never absorbs new entries as a way past a red test;
- entries whose files are absent from the checkout (plugins on CI) are ignored rather than reported stale.

Prefer extraction. Typical homes: a trait under the module's `Concerns/`, or a named collaborator.

## Plugin architecture guardrails

`PluginArchitectureTest.php` holds first-party plugin source (`plugins-dev/*/*/src`) to the same discipline: strict types, no debug calls, the god-class ceiling (with per-file shrink-only pins), the 400-character line ceiling, and no raw `{!! !!}` in `src/`. It **skips loudly** on CI where `plugins-dev/` is absent.

It also pins each plugin's **quality kit**. A plugin that adopted the kit (marked by its `.githooks/pre-commit`) must keep all four pieces:

```
pint.json
phpstan.neon.dist
.githooks/pre-commit
.githooks/commit-msg
```

and its PHPStan level may only **ratchet up**: the test holds a per-plugin floor, and a plugin's `excludePaths` count may only shrink. A plugin that has not adopted the kit warns rather than fails — it adopts on first touch. To raise a plugin's floor, probe the highest passing level, set the floor in the test, and keep it.

Plugin tooling from the core checkout (core's toolchain, the plugin's own `pint.json`/`phpstan.neon.dist`/tests):

```bash
php bin/plugin-gates.php vendor/package     # one plugin
php bin/plugin-gates.php --all
php bin/plugin-gates.php --arm              # point every plugin repo at its tracked hooks
```

Note for analysis: plugin analysis is only trustworthy in the **main checkout**. A linked worktree whose `.env` points at another checkout's database makes Larastan boot against the wrong `plugins` table and report phantom errors.

## The gate layers

| Layer | Fires | Runs | Budget |
|---|---|---|---|
| **Commit** (`.githooks/pre-commit`, `.githooks/commit-msg`) | `git commit` | `pint --test` on staged PHP files; PHPStan on staged `src|app|database` files; subject-format check | seconds |
| **Push** (`.githooks/pre-push`) | `git push` | `pint --test` on `src app config tests database routes bootstrap/app.php bootstrap/providers.php`; full `phpstan analyse`; `pest tests/Feature/Architecture` under the suite lock | 2–3 min |
| **CI** (`.github/workflows/ci.yml`) | push to `main`/`Development`, every PR | see below | full |
| **Release** (`bin/support/release-gates.php`, `release.yml`) | `php bin/build-release.php`, tag push | local build (`release-gates.php`): validate, audit, pint, phpstan, psalm taint, full serial suite. Tag push (`release.yml`): test suite, phpstan, pint, then build | full cycle |

Hooks are activated with `git config core.hooksPath .githooks` (also done by `composer install`). They find PHP via `git config hooks.php`, then `PATH`.

Why the commit hook analyses only staged files: it passes the staged **list** to Pint, not `--dirty`, so a partially staged file is judged by its staged content and unrelated dirty files cannot fail your commit. Test files are not passed to PHPStan: they are outside the config's paths and standalone analysis reports Pest/Mockery magic as undefined.

### CI jobs

- **check** (matrix PHP 8.3, 8.4): `.env` from example, `composer install`, `npm ci && npm run build` (the panel needs the manifest), `pint --test`, `phpstan analyse` (level 9), then `php artisan test --testsuite=Unit,Feature` on SQLite. Scoped to `Unit,Feature` because `Plugins`/`FirstPartyPlugins` point at the gitignored `plugins-dev/` — a bare `artisan test` aborts on the missing directory.
- **build-archive**: builds the release ZIP exactly as `release.yml` does.
- **upgrade-matrix**: installs a *previous* release, lets **its own** updater apply the current build, then asserts everything the release owns arrived and the site serves (`bin/ci/*`).
- **fresh-install**: same assertions against a fresh extract.
- **octane-smoke**: boots under Octane/FrankenPHP and smoke-tests.
- **audit**: `composer audit`.
- **psalm**: taint analysis over the auth, delivery, management and install-HTTP paths.

### Release gates

Run cheapest-first and fail-fast before anything is staged. Standalone: `php bin/support/release-gates.php`. Order:

1. `composer validate --no-check-publish`
2. `composer audit`
3. `pint --test`
4. `phpstan analyse`
5. `psalm --taint-analysis`
6. fast core suite (`Unit,Feature`)
7. full suite (`Unit,Feature,FirstPartyPlugins`) after `config:clear`

The suite is always serial. `--skip-gates` exists for a genuine hotfix while an unrelated gate is red; it labels the build **unverified** in red and is never routine. Details: [public-api-and-releases.md](public-api-and-releases.md).

### Analyser configuration worth knowing

- PHPStan: level 9, paths `app`, `src`, `database`; `configDirectories` are `config` and `src/Magna/Config/defaults` (the only places `env()` may appear). The result cache is `tmpDir: build/phpstan`, relative so each checkout has its own.
- Psalm: error level 4, `build/psalm` cache, taint analysis only on `Auth`, `Delivery/Controllers`, `Management/Controllers`, `Install/Http`. Run with `vendor/bin/psalm --taint-analysis`.
- Do not point either cache at an absolute or shared path. Two checkouts analysing at once through a shared temp directory abort each other's run with a `RecursiveDirectoryIterator ... cannot find the file` error that reads like a broken install.

## Parallel checkouts

If you work in more than one checkout (for example a git worktree for a branch while another builds):

- The pre-push hook, the duplication ledger and the pin tests read the **working tree**, not the commits being pushed. Another checkout's half-finished edit fails that checkout's gates, never yours — so do commit/push work from a clean, dedicated checkout.
- `php bin/session-worktree.php <path> [--ref=…] [--with-plugin-wiring]` provisions a worktree that can actually run the gates (gitignored build output, a private database copy, plugin copies). A bare `git worktree add` fails dozens of Feature tests until provisioned.
- Heavy runs (full suite, release build) go through the lock so two of them don't starve each other:

```bash
php bin/suite-lock.php --name=suite --timeout=0 -- php artisan test
```

The lock lives in the system temp directory, is advisory, is released by the OS when the holder dies, and **never fails a build**: if it cannot be taken within the timeout it says so and runs the command anyway. It does not create cores.

- Build a release from the **main checkout**; a worktree is for commits and pushes.
- Never edit `phpstan.neon.dist`, `bin/build-release.php`, the architecture-test ratchets or `ci.yml` while another change already has them modified — reconcile inside that change.

## Commit subjects

Enforced by `.githooks/commit-msg`:

```
type(scope): lowercase summary          # <= 100 characters
```

Types: `feat fix refactor test chore docs build perf style ci revert`. Scope is optional, lowercase `[a-z0-9,./-]`; `!` marks a breaking change. The summary must start with a lowercase letter or digit. `Merge…`, `Revert …`, `fixup!`, `squash!`, `amend!` subjects skip the format check.

```
fix(updater): deliver core's config defaults to sites that updated
feat(media): add webp conversion for uploaded covers
refactor(settings): extract the value codec from the repository
```

## Definition of done

Before any change is complete, **all four** must be green, and you must say so only after running them:

1. `vendor/bin/pint --test` — the whole project, not just the files you touched.
2. `vendor/bin/phpstan analyse` — level 9, zero errors, project-wide.
3. `vendor/bin/pest` (or `php artisan test`) — the **full** suite. A filtered run can hide class-loading or cross-suite problems; the full run is the source of truth.
4. New behaviour lands with a regression test; a refactor keeps the suite green.

`composer check` runs the superset: pint, phpstan, `config:clear`, tests, psalm taint, `composer audit`.

When a public-facing API is touched (contracts, hooks, events), also read [public-api-and-releases.md](public-api-and-releases.md) before calling it done.

## Why this is strict

Early bugs — repeated broken deploys, a duplicate auth system, a god-class plugin manager, scattered 404 handling — traced back to work declared "done" from partial checks and to structure that drifted with no automatic backstop. The guardrails and the definition of done are that backstop: correctness is proven by running the full gates, not asserted from memory.
