# Tasks

Shared work queue. See PLAN.md for decisions and content rules. Tick a box in
the PR that completes it.

## Phase 1 — knowledge layer

### Content
- [x] Coverage audit: `bin/inventory.php`, `docs/COVERAGE.md`, catalogue docs under `docs/reference/` (zero missing rows)
- [x] Seed architecture, plugin-development, theme-development docs
- [x] Seed subsystem references in `docs/reference/`
- [x] Seed core-development docs
- [x] Seed pitfalls catalogue
- [x] Guideline `resources/boost/guidelines/core.blade.php`
- [x] Five skills in `resources/boost/skills/`
- [x] Review pass: read every doc against a current core + SDK checkout; fix anything stale; bump version stamps. Acceptance: every cited path, class, signature and command verified to exist.
- [x] `docs/README.md` index: one line per doc, grouped, so agents can pick the right file fast.
- [x] Examples: `examples/plugin/magna.json` (full annotated manifest), `examples/plugin/EntryClass.php` (entry class implementing 3–4 contracts), `examples/theme/theme.json`, `examples/sitekit/Section.php`.

### Package plumbing
- [x] Service provider `Magna\DevTools\DevToolsServiceProvider` (auto-discovered via `extra.laravel.providers`), no-op in Phase 1 except publishing docs path.
- [x] CI workflow: `composer validate --strict`, markdown link check, SKILL.md frontmatter check (name + description present), Blade guideline renders.
- [x] Tag `v0.1.0`; register package on Packagist (owner action: needs the Magna Packagist account). Done 2026-12-26: `magna-cms/devtools` 0.1.0 is live; core adds it in `require-dev` as `^0.1`.

### Distribution
- [x] SDK copy: add `resources/boost/guidelines/core.blade.php` + `resources/boost/skills/` to `Magna-CMS/Magna-Plugin-SDK` (additive, no code change), plus a script in this repo `bin/sync-to-sdk.php` that copies them. Release as an SDK patch. Done 2026-12-26: SDK PR #4 merged, tagged v1.9.1; `composer sync-check` passes.
- [x] Core adoption: add `magna-cms/devtools` to core's `require-dev`. Done 2026-12-26: core PR #79 merged (`^0.1`, resolves v0.1.1). Note: core tracks no generated agent config (its agent instruction files are machine-local by repo policy), so `boost:install` output stays per machine — nothing to commit.
- [x] Pickup proof: in a fresh Laravel/Magna project that requires the SDK + this package directly, run `php artisan boost:install`; confirm both packages are listed under third-party guidelines/skills and the five skills land in the agent's skills directory. Record the output in the PR.

## Maintenance — standing, not a phase
- [x] Harvest loop documented (`docs/maintenance/harvest.md`): after every core release, walk core's changes and new lessons into the docs, advance the blocking doc-lint CI pin to the new tag, one reviewed PR per harvest. CI keeps a single "Doc drift against core default branch" issue in sync with the advisory doc-lint entry.
- [ ] First harvest due when core ships the release after 1.7.7: reword "enforced from core 1.7.8" to released behaviour, advance the CI pin from v1.7.6.

## Phase 2 — MCP + installer
- [x] doc-lint script (`bin/doc-lint.php`, `composer doc-lint`) + CI job against core release v1.7.6 (blocking) and core's default branch (advisory, `continue-on-error`)
- [ ] MCP server skeleton on `laravel/mcp`, local-env only
- [ ] Read-only tools: project_info, list_contracts (reflection), list_plugins, plugin_info, validate_plugin, plugin_doctor, theme_check, list_permissions, list_content_types, list_blocks, docs_search
- [ ] Approval-required tools: scaffold_plugin, scaffold_theme_addon, enable_plugin, run_plugin_check
- [ ] `magna:ai:install` installer with per-agent adapters (Claude Code, Cursor, Codex, Copilot, OpenCode)
- [ ] Pest test suite for every tool (fixture plugin + theme)

## Phase 3 — advanced
- [ ] Capability registry design doc (owner review before code)
- [ ] Reference starter plugin + theme, green in CI
- [ ] Visual theme verification workflow skill
- [ ] Release assistant
