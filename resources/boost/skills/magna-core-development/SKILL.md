---
name: magna-core-development
description: Contribute to Magna CMS core itself (the Magna-CMS/Magna repository, src/Magna/) — architecture rules, enforced guardrails, quality gates, public API stability and the release process. Use when changing anything under src/Magna, tests/, bin/, the SDK contracts, or core CI/tooling — not for plugin or theme work.
---

# Magna core development

Knowledge pack: `vendor/magna-cms/devtools/docs/core-development/` — read `overview.md`, `coding-standards.md`, `guardrails-and-gates.md`, and for anything public-facing `public-api-and-releases.md`.

## Before changing code

1. Is this core's job? If only one plugin needs it, it belongs behind a contract/hook — not a plugin-specific branch in core.
2. Does it touch a public surface (SDK contracts, hook/event payloads, management API, anything a third-party plugin calls)? Then: check first-party plugins for callers, deprecate before removing, document the migration in Magna Docs.
3. Is there an existing pattern? Settings classes, `ManagementController::findOrFail` family, collaborator extraction, static gateways (`Settings::get()`, `Entry::type()`) are reviewed decisions. Do not redesign them as a side effect — propose separately.

## While coding

- Thin controllers, fat services; errors thrown, never union-returned.
- God-method ceiling: a method mixes at most ~2 of validation, persistence, cache invalidation, encoding, audit logging, notifications, UI state. Extract named collaborators.
- God-class ceiling: 600 lines; orchestrators delegate, keep transaction boundaries in the orchestrator.
- Constructor injection everywhere except the narrow static-gateway shape.
- `Gate::authorize('perm.string')` in every public management action.
- Laravel first: use framework mechanisms before inventing Magna ones.

## Gates (they fail CI — fix code, never the gate)

```bash
vendor/bin/pint --test
vendor/bin/phpstan analyse          # level 9, zero errors, whole project
vendor/bin/pest                     # full suite; filtered runs are not proof
vendor/bin/pest tests/Feature/Architecture
```

Shrink-only ratchets (phpstan excludePaths, per-file `app()` counts, pinned class sizes, duplication ledger) may only go down. A new clone the duplication scanner reports is extracted or accepted with a written reason; a stale ledger entry must be removed. No `--no-verify`, no baselines, no `@phpstan-ignore`.

## Commits

`type(scope): lowercase summary`, ≤ 100 chars; types feat|fix|refactor|test|chore|docs|build|perf|style|ci|revert. Stage explicit paths only; `plugins-dev/` is never committed to core.

## Done means

All four: pint clean, phpstan clean, full pest green, regression test for new behavior — each actually run and reported honestly.

## Lookup catalogues

Before guessing a command, route, permission, setting, event or job name, look it up: `docs/reference/cli-commands.md`, `http-api.md`, `http-api-management.md`, `events-and-hooks.md`, `settings-and-permissions.md`, `queues-scheduler-and-caching.md`, and `docs/reference/first-party-plugins.md` (map of every feature to its doc: `docs/COVERAGE.md`).
