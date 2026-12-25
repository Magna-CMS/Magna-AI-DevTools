# Magna Forms (`magna-cms/forms`)

> Written against Magna core 1.7.x (SDK 1.9.x).

Form builder, public submission endpoint, submissions inbox and a `form` page-builder block. The plugin renders nothing of its own except the block view; the form appears wherever [Magna Pages](pages.md) places the block, styled by the active theme.

Source of truth: `plugins-dev/magna/forms/` (`src/FormsPlugin.php`, `src/FormSubmissionHandler.php`, `src/FormFields.php`, `src/Http/Controllers/FormSubmissionController.php`, `src/Blocks/*`, `src/SiteKit/*`, `routes/web.php`, `database/migrations/*`); core `Magna\Frontend\Forms\{SignedFormTimestamp, FormTokenController}`, `Magna\Blocks\Resolution\{BlockDataResolver, ResolvesBlockData}`, `Magna\Blocks\Contracts\ProvidesOptions`. Related: [blocks-builder-themes.md](../blocks-builder-themes.md), [platform-services.md](../platform-services.md).

## 1. Manifest facts

| Key | Value |
|---|---|
| name / version | `magna-cms/forms` / `0.3.0`, license `proprietary` |
| compat | `magna >=1.6.2 <2.0`, `php ^8.3` |
| entry | `Magna\Forms\FormsPlugin` |
| provides | `settingsPages: true`, `adminNavigation: true` |
| uninstall tables | `forms_forms`, `forms_submissions` (submissions are dropped with the plugin) |

| Permission | Meaning |
|---|---|
| `forms.manage` | Forms builder page (create/edit/delete forms, fields, notification list) |
| `forms.submissions` | Submissions inbox page (read, delete) |

## 2. SDK contracts implemented

| Contract | Contribution |
|---|---|
| `RegistersAdminNavigation` | `adminNavigation(): NavGroup` — group "Forms" (`heroicon-o-envelope`) with items Forms (`->can('forms.manage')`) and Submissions (`->can('forms.submissions')`) |
| `RegistersSettingsPages` | `settingsPages()` returns `[FormsPage::class, SubmissionsPage::class]` |
| `RegistersBlocks` | `blocks()` returns one `BlockDefinition`: `form` |
| `RegistersSiteKitSections` | `siteKitSections()` returns `RemovableFormsSection` when `interface_exists(RemovesSiteKitRows::class)`, else `FormsSection` |

`boot()` loads views under both `magna-forms` and the shared `magna` namespace (so the theme → magna block view chain finds `blocks/form.blade.php`) and calls `app(BlockDataResolver::class)->register(app(FormBlockResolver::class))`.

## 3. Extension points provided

**Block `form`** (category `site`, icon `core:envelope`):

| Field | Type | Notes |
|---|---|---|
| `heading` | `text` | optional |
| `form` | `select`, required | options from `Magna\Forms\Blocks\FormOptions` (`ProvidesOptions`: `handle => name`, ordered by name) — the block stores the form **handle** |

`FormBlockResolver` (`handle(): 'form'`) resolves `_resolved` for the view: `handle, name, fields (normalized), submitLabel, timestamp, honeypot`. An unknown handle resolves to `[]` and the view renders nothing (no error).

**Block view contract** (`magna::blocks.form`, themes may override via the normal theme → magna chain): posts to `url('/forms/'.$handle)`; includes `<x-magna::form-token/>` (never `@csrf` — pages are cached for guests; core's script fetches the visitor's token from `GET /_magna/form-token`, route name `magna.form-token`); hidden input `_ts` = signed timestamp; honeypot input named `website_url`; fields posted as `fields[<handle>]`.

**Field types** (`FormFields::types()`): `text` (string, max 255), `email` (`email:rfc`, max 255), `tel` (string, max 40), `url` (url, max 2048), `number` (numeric), `textarea` (string, max 5000), `select` (string, max 255, plus `in:` over the declared options), `checkbox` (required → `accepted`, else `nullable|boolean`; stored `yes`/`no`). Field `handle` must match `/^[a-z][a-z0-9_]{0,39}$/`; malformed definitions are dropped by `FormFields::normalize()`; undeclared submitted keys are dropped by `FormFields::values()`.

**Site kit section** `forms:forms` (`FormsSection implements SiteKitSection`: `key()`, `export()`, `diff(array $rows)`, `apply(array $rows, ?string $actorId = null): int`). Row keys: `handle, name, fields, submit_label, success_message, notify_emails, store_submissions`. Upserts by `handle`; rows without handle/name are skipped; fields are re-normalized in and out; **submissions never travel**.

Events fired / hooks / webhook events / dynamic tags / data sources: none.

## 4. Settings

None (no settings class). Per-form options live in `forms_forms`.

## 5. CLI commands / scheduled tasks

None.

## 6. HTTP routes

| Method | URI | Name | Middleware | Handler |
|---|---|---|---|---|
| POST | `/forms/{handle}` | `forms.submit` | `throttle:10,1` (10 per minute per IP); web group (session + CSRF, per controller docblock) | `FormSubmissionController@store` |

Behaviour of `store`: unknown handle → 404 (`NotFoundHttpException('Form not found.')`). `$request->expectsJson()` → JSON `{ok: bool, errors: {...}, message: string}` with status 200 on success, **422** on validation failure. Otherwise redirect back: failure `->withInput()->withErrors(...)`; success flashes `magna_form_sent.<handle>` with the message.

`FormSubmissionHandler::handle(Form, Request)` order: (1) honeypot `website_url` non-empty or `_ts` missing/forged/younger than 2 s (`SignedFormTimestamp::passes($stamp, 'magna-forms', 2)`) → returns the normal success payload, stores nothing, sends nothing (silent); (2) validate `fields.*` using `FormFields::rules()`; (3) if `store_submissions`, create `Submission` with `data` and `ip_hash`; (4) mail each valid address in `notify_emails` via `SubmissionMail`, exceptions are `report()`ed and swallowed. Success message default: `Thanks — we got your message.`

`ip_hash` = `hash_hmac('sha256', $ip, config('app.key'))` (null when no IP).

Admin pages are routed by Filament (§7).

## 7. Admin pages

| Kind | Class | Slug | Group | Gate |
|---|---|---|---|---|
| page | `Magna\Forms\Filament\Pages\FormsPage` | `forms-index` | Forms | `canAccess()`: `forms.manage` |
| page | `Magna\Forms\Filament\Pages\SubmissionsPage` | `forms-submissions` | Forms | `canAccess()`: `forms.submissions` |

FormsPage creates a form from a name (`handle = Str::slug($name, '_')`, duplicate → refusal) pre-seeded with `name`, `email`, `message` fields, edits fields/labels/types/options (select options entered comma-separated), submit label, success message, notification addresses (comma-separated), store toggle. SubmissionsPage lists up to 200 newest submissions of one form and offers `deleteSubmission($id)`. Submissions are read-and-delete; there is no edit and no export.

## 8. Database

| Table | Columns |
|---|---|
| `forms_forms` | `id char(26) pk (ULID)`, `handle unique`, `name`, `fields json`, `submit_label default 'Send'`, `success_message text null`, `notify_emails json null`, `store_submissions bool default true`, timestamps |
| `forms_submissions` | `id char(26) pk`, `form_id char(26) index → forms_forms.id cascadeOnDelete`, `data json`, `ip_hash string(64) null`, `created_at` |

Migration: `2026_08_11_140000_create_forms_tables.php`.

## 9. Extending

- To add a field type: extend `FormFields::TYPES` (validation) **and** the block view's rendering switch **and** the builder's type list; the type must have a validation entry or `normalize()` drops it.
- To feed submissions elsewhere (external system, webhook), the plugin fires no event; a plugin cannot subscribe. Not verified: any alternative hook. Wrap or replace `FormSubmissionHandler` through the container only if you own the plugin.
- Spam: the plugin implements **no** `RegistersCaptchaSurfaces` surface; the only anti-abuse layers are honeypot, signed-timestamp, `throttle:10,1`, field allowlist.
- Theme overrides: ship `blocks/form.blade.php` in the theme; keep `<x-magna::form-token/>`, `_ts`, the honeypot and `fields[handle]` names or submissions are silently discarded.

## Rules for agents

- Never put `@csrf` in the form block view; use `<x-magna::form-token/>` (pages are guest-cached).
- Never remove or rename the `_ts` input or the `website_url` honeypot: a missing/forged stamp makes the endpoint return success while storing nothing.
- Never make validation depend on the posted payload; rules come from the stored form definition via `FormFields::rules()`.
- Never reflect unescaped submission data in views or mail; use `{{ }}`.
- Never store the raw IP; use `Submission::hashIp()`.
- Never let site kits carry submissions; keep `FormsSection` to form definitions.
- Gate any new admin screen with `canAccess()` on `forms.manage` or `forms.submissions`; add a permission to `magna.json` when adding a new capability.
- Refer to blocks by form **handle** (stable across environments), never by ULID.
- Never document or rely on honeypot/timing details beyond their integration contract above.
