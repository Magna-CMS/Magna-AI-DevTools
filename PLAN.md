# Magna AI DevTools — plan and architecture

Owner: Magna team. Status: Phase 1 content seeded 2026-12-25. This file is the
complete brief: a developer or AI agent with only this repository and a Magna
checkout must be able to continue the work from it.

## Goal

Make plugin, theme AND core development for Magna CMS much faster with AI
coding agents (Claude Code, Cursor, Codex, GitHub Copilot, OpenCode). A
developer installs one package and their agent knows Magna A to Z: the
architecture, the SDK contracts, the CLI, the quality gates, the failure modes.

## Architecture decisions (settled — do not relitigate without the owner)

1. **No Laravel Boost fork.** Boost 2.x already lets any direct Composer
   dependency ship AI guidelines and skills from `resources/boost/guidelines`
   and `resources/boost/skills` (see `Laravel\Boost\Install\ThirdPartyPackage`
   — discovery requires the package to be a *direct* dependency and not a
   Laravel first-party package). Stock `php artisan boost:install` then writes
   our content into each agent's config. A fork would cost permanent upstream
   merges for branding only.
2. **One package, `magna-cms/devtools`**, owns all AI content and (Phase 2)
   the Magna MCP server and installer. Released independently of core and SDK.
3. **The SDK ships the skills only** (copied from this repo at SDK release
   time) so plugin projects that only require the SDK still become
   Magna-aware. The guideline ships only in this package: Boost has no
   "provided by another package" hook, so a guideline in both packages
   installs twice when both are selected (issue #3). This repo is the
   single source; the SDK copy is generated.
4. **MCP server on `laravel/mcp`**, Phase 2. Core depends on neither
   `laravel/mcp` nor `laravel/boost` today; the devtools package brings
   `laravel/mcp` itself in Phase 2, and `laravel/boost` enters a project
   as a dev dependency alongside `magna-cms/devtools` (issue #2).
   Tools are read-only by default; anything that installs, migrates, publishes
   or writes the database requires explicit user approval in the agent.
5. **Boost complements, never duplicated.** Boost keeps Laravel-generic tools
   (docs search, schema, logs, tinker). Magna tools cover only Magna-specific
   knowledge and actions.

## What already exists in Magna core (wrap it, never rebuild it)

| Capability | Existing command / mechanism |
|---|---|
| Plugin scaffold | `magna:plugin:make vendor/package` |
| Plugin validation | `magna:plugin:validate [name] --json` |
| Plugin health | `magna:plugin:doctor` |
| Plugin lifecycle | `magna:plugin:list/info/enable/disable/install/uninstall` |
| Theme audit | `magna:theme:check` |
| Theme addon scaffold | `magna:theme-addon:make` |
| Block validation | `magna:block:check` |
| Content types | `magna:type:make`, `magna:schema:sync/diff/export/encrypt` |
| Site kits | `magna:site:export/diff/sync` |
| Permissions | `magna:permissions:list` |
| Quality gate | `composer plugin-check -- vendor/package` (pint + phpstan + pest) |

## Repository layout

```
docs/
  architecture/        overview, extension points
  plugin-development/  structure, manifest, lifecycle, routes-and-api,
                       admin-panels, quality, packaging
  theme-development/   structure, addons-and-kits
  reference/           subsystem references (content and delivery; blocks,
                       builder and themes; platform services; plugin runtime
                       and distribution)
  core-development/    overview, coding standards, guardrails and gates,
                       public API and releases
  pitfalls/            common-errors (field-tested symptom/cause/fix)
resources/boost/
  guidelines/core.blade.php   always-loaded guideline (short; points to docs/)
  skills/                     magna-plugin-development, magna-theme-development,
                              magna-plugin-testing, magna-plugin-publishing,
                              magna-core-development
src/                    (Phase 2) MCP server, installer, doc tools
```

## Content rules (apply to every doc and skill)

1. **Grounded in source.** Every class, method signature, command and option
   must exist in the version stated in the file's header. Verify by reading
   core/SDK source, not memory. When unsure, omit.
2. **Version-stamped.** Each doc's header states the core and SDK versions it
   was written against. Update the stamp when you re-verify.
3. **Written for agents.** Rules as rules, exact signatures, short correct
   examples, a "Rules for agents" section. No marketing.
4. **Public-safe.** This repo is public. Never include: client or private
   plugin/theme names, marketplace/hub server internals, licence formats,
   secrets, pricing, private URLs, local machine paths, or details that would
   help bypass security, licensing or tamper detection.
5. **Guideline stays short.** `core.blade.php` is loaded into every agent
   session; keep it to the non-negotiable rules plus pointers. Depth lives in
   `docs/` and skills. Blade file: avoid `@` directives and `{{` in prose.
6. **Skills**: `SKILL.md` with `name` + `description` frontmatter; the
   description must say WHEN to use it so agents auto-select it.

## Phases

### Phase 1 — knowledge layer (in progress)

Docs, guideline and five skills (seeded). Remaining work is in TASKS.md:
review, package plumbing, Packagist, SDK copy, core adoption, pickup proof.

### Phase 2 — Magna Developer MCP + installer

Built with `laravel/mcp`, registered by the package's service provider,
enabled only in local/dev environments.

Read-only tools (default):
- `magna_project_info` — core version, SDK version, PHP, Filament, enabled plugins and themes, panel path.
- `magna_list_contracts` — SDK capability contracts with exact method signatures, by reflection of the INSTALLED SDK (version-true by construction).
- `magna_list_plugins` / `magna_plugin_info` — wraps `magna:plugin:list/info`.
- `magna_validate_plugin` — wraps `magna:plugin:validate --json`; returns structured findings.
- `magna_plugin_doctor` — wraps `magna:plugin:doctor`.
- `magna_theme_check` — wraps `magna:theme:check`.
- `magna_list_permissions` — wraps `magna:permissions:list`.
- `magna_list_content_types` — registered schemas and fields.
- `magna_list_blocks` — registered blocks, dynamic tags, data sources, display conditions.
- `magna_docs_search` — search this package's docs, filtered to the installed versions.

Approval-required tools: `magna_scaffold_plugin` (wraps `magna:plugin:make`),
`magna_scaffold_theme_addon`, `magna_enable_plugin`, `magna_run_plugin_check`.

Installer: `php artisan magna:ai:install` — detects agents, runs Boost's
installer when present (or writes guideline + skills directly when not),
registers the Magna MCP server in each agent's config, verifies the
connection, prints what it did.

Prerequisite worth building first: a **doc-lint** script that parses
`docs/**/*.md` for cited relative paths, class names and `magna:*` commands and
checks they exist in a given core checkout — this keeps docs from rotting as
core changes and can run in CI against core's main branch.

### Phase 3 — advanced

- Capability registry: plugins declare named capabilities (input/output
  schema, permission, read-only vs mutating) once; exposed through MCP and
  docs. Mutating capabilities always require auth + permission + human
  confirmation.
- Browser-driven visual theme verification workflow.
- Marketplace release assistant (packaging + checks + changelog).
- Starter templates: reference plugin (migrations, permissions, Filament, API,
  tests) and reference theme, kept green in CI.

## Coordination

- Work happens on branches named `phase1/<topic>` etc., merged to `main` via
  pull request. `main` must always be publishable.
- TASKS.md is the shared queue: tick a box in the same PR that completes it;
  add new tasks at the bottom of the right section.
- Questions for the owner go in a GitHub issue labelled `question` — do not
  guess architecture decisions.
- Content that needs knowledge of a specific core checkout (verification,
  doc-lint) is run against a local clone of `Magna-CMS/Magna`.
