# Quality gates for plugins

> Verified against Magna core 1.7.6 and Plugin SDK 1.9.0 (2026-12-26).

Magna ships a per-plugin quality toolchain. AI agents must run it and report
honestly — never claim green without running.

## The plugin quality kit

Four files every serious plugin carries (copy them from an existing
first-party plugin or the starter template):

| File | Purpose |
|---|---|
| `pint.json` | Laravel Pint style config |
| `phpstan.neon.dist` | PHPStan config; pick the highest level that passes and treat it as an upward-only ratchet — never lower it to make new code pass |
| `.githooks/pre-commit` | Runs pint + phpstan on staged files |
| `.githooks/commit-msg` | Enforces commit subject format |

Arm the hooks once per clone: `git config core.hooksPath .githooks`.

## Running the gate

From the Magna core checkout that hosts the plugin in `plugins-dev/`:

```bash
composer plugin-check -- acme/blog     # pint + phpstan + pest for one plugin
composer plugin-check -- --all         # every plugin
```

Definition of done for ANY plugin change:

1. `pint --test` clean.
2. `phpstan analyse` zero errors at the plugin's pinned level.
3. Full plugin test suite green (filtered runs can hide class-loading issues;
   the full run is the source of truth).
4. New behavior lands with a regression test.

## Structural rules (mirror core's enforced architecture)

- Every class declares `strict_types=1`.
- No `dd`/`ray`/`var_dump`/`print_r` ships.
- No PHP class over ~600 lines — split into collaborators instead.
- Errors thrown, never union-returned.
- Every public management action authorizes itself (`Gate::authorize`).
- Raw Blade output (`{!! !!}`) only where strictly needed and reviewed; views
  never call `app()` or `Model::query()`; views under ~300 lines.
- Commit subjects: `type(scope): lowercase summary`, ≤ 100 chars, types
  feat|fix|refactor|test|chore|docs|build|perf|style|ci|revert.

## When a gate fails

Fix the code, not the gate. Never bypass with `--no-verify`, never add a
baseline or `@phpstan-ignore` to silence a new error, never lower a phpstan
level. Ratchets only move toward stricter.
