# Coding Standards

> Verified against Magna core 1.7.6 and Plugin SDK 1.9.0 (2026-12-26).

These rules came out of an external community code review that flagged missing MVC/SRP discipline, duplicated logic and god-methods. Most are enforced by tests (see [guardrails-and-gates.md](guardrails-and-gates.md)); the rest are enforced by review. When a guard fails, **fix the code, not the test**.

Baseline for every PHP file: `declare(strict_types=1);`, explicit parameter and return types, curly braces on every control structure, constructor property promotion, PHPDoc for array shapes and non-obvious signatures, Pint with the `laravel` preset (`pint.json` excludes `plugins-dev`). Match the conventions of sibling files before inventing your own.

## Thin controllers, fat services

Controllers (`src/Magna/Management/Controllers/`, `src/Magna/*/Controllers/`) may only:

1. authorize,
2. validate or resolve input,
3. call **one** service/repository method,
4. shape the response.

No inline business rules and no multi-step persistence in a controller method. If a method needs a `try/catch` around more than one side-effecting call, that logic belongs in a service class.

Management controllers must not use the `DB` facade (an architecture rule). Layer naming is a contract:

| Suffix / type | Responsibility | May NOT |
|---|---|---|
| `*Controller` | receive, authorize, validate, call one service, shape response | contain business rules or multi-step persistence |
| `*Service` | orchestrate a use case | render views, read request globals |
| `*Manager` | a service that owns a lifecycle (`EntryManager`, `PluginManager`) | — |
| `*Registry` | in-memory lookup/registration (`BlockRegistry`, `PermissionRegistry`, `FieldTypeRegistry`) | perform persistence |
| `*Builder` | assemble a complex object/query | — |
| `*Applier` / `*Syncer` / `*Codec` | one focused transformation extracted from a god-method | — |
| `*Repository` | data access, when it earns its keep | hold business rules |
| Model | relationships, scopes, casts, tiny accessors | business logic, queries beyond scopes |
| Form `Request` | validation + `authorize()` only | business logic |
| Job | background work | HTTP concerns |

## "Find or 404" is one call, and it throws

Every `Management` controller extends `ManagementController`, which provides throwing helpers:

```php
protected function findOrFail(Builder $query, string $id, string $label): Model
protected function findByOrFail(Builder $query, string $column, mixed $value, string $label): Model
protected function resolveTypeOrFail(SchemaRegistry $schema, string $type): ContentType
```

They throw `NotFoundHttpException`, which the API exception handler renders as a 404: `{"message":"{$label} not found."}` for `findOrFail`/`findByOrFail`, `{"message":"Content type '{$type}' not found."}` for `resolveTypeOrFail`. Call sites are one line:

```php
$key = $this->findOrFail(ApiKey::query(), $id, 'API key');   // id is lower-cased, ULID lookup
```

Rules:

- **Errors are thrown, never union-returned.** No `Model|JsonResponse` return type and no `instanceof JsonResponse` guard after a helper call. A protected or private controller method must not declare a return type that mixes a `Response` subtype with anything else. Use the framework's carriers: `HttpResponseException` for "this response, now", `NotFoundHttpException` for 404. Public route actions may return `View|RedirectResponse` — the framework consumes them.
- **Never hand-roll a not-found response** (`'… not found'` JSON) in a management controller; use the base helpers. This duplication — 20+ call sites across 10 controllers — was the single biggest complaint from the review. Do not reintroduce it.
- The base `findOrFail` return type must stay the single `Model` type; an architecture test reflects on it.

Intentional divergences from vanilla Laravel (do not "correct" them):

1. `Entry` resolves a per-content-type table via `Entry::type($handle)`, so there is no single Eloquent class to route-bind. Management entry endpoints validate inline and resolve with `findOrFail()` rather than Form Requests plus implicit binding.
2. `ContentType` is a value object from `SchemaRegistry`, not an Eloquent model, so unknown handles resolve through `resolveTypeOrFail()`.
3. The Delivery (public read) API uses `EntryTransformer` plus response cache/ETag, not `JsonResource` — the transformer is the cache/decoration seam. The Management (write) API uses `JsonResource`. Every class under `Http/Resources/` must extend `JsonResource`.
4. Settings are typed DB-backed classes, not config (next sections).

## One responsibility per method — the god-method ceiling

A method must not mix more than **~2** of: validation, persistence, cache invalidation, encryption/encoding, audit logging, notification dispatch, UI state. A method doing four or more of these is split into collaborators.

Collaborators already extracted from god-methods — copy the shape:

| Collaborator | Extracted from | Does |
|---|---|---|
| `Magna\Settings\SettingValueCodec` | `SettingsRepository` | encode/decode and per-field encryption of setting values |
| `Magna\Settings\SettingsChangeLogger` | `SettingsRepository` | audit trail of setting changes |
| `Magna\Content\ContentTypeApplier` | `ContentTypeBuilder` | applying a built content type to storage |
| `Magna\Backup\BackupRunOutcomeRecorder` | `RunBackupJob` | recording the result of a backup run |

Jobs and Livewire pages may **orchestrate** calls to collaborators; they must not contain the collaborators' internal logic.

## Decompose god-classes into named collaborators

A class that owns a lifecycle (`PluginManager`, `EntryManager`) orchestrates; it does not implement every step inline. When one grows past ~600 lines or mixes distinct concerns, extract focused collaborators and inject them. `PluginManager` is the worked example:

- `PluginSecurityGuard` — tamper detection and revert,
- `PluginContentTypeSyncer` — content-type persistence,
- `PluginRouteRegistrar` — routes and permissions,

with the lifecycle methods left as a readable list of delegations. Keep **transaction boundaries in the orchestrator** (the caller), not in the collaborator.

The 600-line hard ceiling and the "pins only shrink" ratchet are enforced — see the guardrails file.

## Settings classes are not an anti-pattern

`Magna\Settings\*Settings` (typed classes backed by the `settings` DB table, admin-editable, cached, optionally encrypted per field with `#[Secret]`, audited) is a deliberate pattern. `.env`/config is fixed at build time, not admin-editable at runtime, has no per-value encryption and no audit trail — none of which fit values like SMTP credentials or backup destinations that admins change from the panel.

If a reviewer (human or automated) flags this pattern, the pattern is not the problem. Check whether the **methods** using it stay small, per the god-method rule, instead of collapsing it back into config.

Corollary: `env()` is called only inside config files (`config/` and `src/Magna/Config/defaults/`), so config caching works. Anything else that wants a value goes through `config()` or a settings class. `getenv()` is allowed only where the process environment itself is the subject (`Runtime`, `ProcessComposerRunner`) — add a method to `Runtime` for a new process-level fact rather than a new `getenv()` call.

A new core config key goes in `src/Magna/Config/defaults/magna.php` — never only in `config/magna.php`, which a core update does not replace (see [public-api-and-releases.md](public-api-and-releases.md)).

## Static gateways: allowed, narrowly

`Settings::get()` and `Entry::type()` resolve a repository/registry through the container inside a static method. This mirrors Laravel's static-facade convention so call sites read as `SomeSettings::get()->value` or `Entry::type('article')->where(...)`.

Acceptable **only** for this narrow "typed static gateway" shape. Everywhere else, constructor-inject the dependency. Using `app()` / `resolve()` as a general substitute for injection is a defect, and the number of `app()` call sites per file is pinned and can only go down.

Where the framework leaves a seam, take it: Livewire injects action-method parameters, and Filament resolves action-closure parameters by type from the container.

## Authorization

- RBAC, not per-model policies. Dotted ability strings (`users.manage`, `settings.manage`) are registered in `PermissionRegistry` and resolved in the `Gate::before` of `AuthServiceProvider`. **Unregistered dotted keys are denied and logged** — register a permission before you check it. Super-admins bypass.
- **`Gate::authorize('permission.string')` is the canonical idiom.** No `abort_unless(...can...)` in new code and no Policy classes — abilities are dynamic strings.
- Every public action method of a management controller contains its own `Gate::authorize` call in its body (an architecture test reads each method). Livewire public methods that touch data or storage must authorize too, or be listed with a stated reason.
- Every Filament admin page and resource states its audience in the class itself (`canAccess()`); Filament defaults to open, and hiding a nav item proves nothing.

## Blade rules

- Views **render; they do not fetch.** A Blade file must not call `app()` or `Model::query()`; fetch in the page/component class and reach it as `$this->method()`.
- No view exceeds **300 lines**; split into named partials.
- `{!! !!}` raw output is an allowlist of named files, each with a comment saying why it is safe (sanitised richtext, registry SVG, renderer-composed child HTML). A new raw echo anywhere else fails — escape it, or argue the case in review and add the file with the reason.
- Core's own views live under a module's `resources/views` (for the panel, `src/Magna/Admin/Resources/views`), never in the app's `resources/` — a core update replaces core-owned paths only. Reference them by namespaced view name.<!-- doc-lint-ignore: resources/views -->

## Migrations

- ULID keys, foreign keys with explicit `onDelete`, indexes on lookup columns.
- A required moment in time is `dateTime()`; a `timestamp()` must be nullable or carry a default (MySQL rejects the rest; SQLite hides it).

## Other hygiene rules

- No `dd`, `ray`, `var_dump`, `var_export`, `print_r` anywhere in `Magna`.
- No source line wider than 400 characters. Wide data is written multi-line or built by a named builder.
- Archives are extracted only in the vetted extractors (`Backup/RestoreService`, `Licensing/PackageExtractor`), which apply `Support\ZipEntryGuard` pre-flight checks (path traversal, symlink entries, size ceiling). A new extractor needs the same checks and an allowlist entry.
- Errors are domain exceptions (`src/Magna/*/Exceptions/`). Pre-install and database-unavailable paths must never 500 the installer or dashboard on a bare host.

## Laravel first

When Laravel already provides an official mechanism, use it instead of building a Magna-specific replacement — routing, dependency injection, events, queues, notifications, gates. Diverge only for a documented architectural reason, stated in the code or PR, never silently. Magna extends Laravel; it does not compete with it.

Use `php artisan make:*` generators for new files and follow the existing module layout; do not create new top-level directories without agreement.

## Plugin-related rules for core

- Plugin dependency handling already exists — do not hand-roll a second version. `PluginManager` boots plugins via `resolveBootOrder()`, which delegates to `DependencyResolver` for a deterministic, dependency-ordered sequence and throws `DependencyException` on a missing/circular dependency or an unsafe disable. A plugin that needs a dependency declares it through the manifest `requires` field.
- Prefer extending an existing SDK contract over introducing a new one for a single plugin's benefit.
- Avoid plugin-specific special cases in core. If core needs to branch on which plugin is installed, that behaviour belongs behind a contract or hook.
- Design plugin-facing APIs for third-party developers, not only first-party plugins.

## Architectural-decision discipline

Once a decision has been reviewed and is in use — the Settings-class pattern, the `ManagementController::findOrFail` shape, the collaborator-extraction pattern — **do not redesign it as a side effect of unrelated work**, even if it looks improvable. If you find a genuinely better approach:

1. Write the proposal and the reason down (issue, PR description, discussion) — not a silent inline rewrite.
2. State the trade-off and migration cost.
3. Implement only when maintainers ask for it as its own task.

This keeps unrelated PRs reviewable and stops the same patterns being re-litigated in every contribution.

## Tests

- Every behaviour change or fix lands with a regression test; refactors keep the suite green.
- Test the changed behaviour and its important failure modes; don't pad.
- Use factories and their states for models; follow the file layout (`tests/Feature/<Module>/`).
- Do not delete or weaken a test to get green. Do not add a test-only escape hatch to an allowlist.
- Don't create throwaway verification scripts when a test proves the behaviour.
