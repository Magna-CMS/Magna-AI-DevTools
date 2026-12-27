# Maintenance: the harvest loop

> Verified against: this repository's own process. Last updated: 2026-12-27.

This package is a curated snapshot of how Magna works. Core keeps moving, and
the people (and AI agents) who work on Magna keep learning things the docs do
not yet say. The harvest loop is the standing procedure that folds both back
into the package — detection and drafting can be done by an agent; publishing
is always a reviewed pull request.

## When to run it

- **After every core release** (the main cadence). A release is exactly when
  docs go stale: new commands, changed signatures, new behaviour the docs
  describe as "upcoming".
- **When the advisory doc-lint job goes red.** CI lints every cited path,
  class and `magna:*` command against core's default branch as an advisory
  matrix entry; a failure there means core moved under a doc.

## The procedure

1. **Walk core's changes** since the release the docs were last verified
   against: `git log vX.Y.Z..vX.Y.(Z+n) --oneline` in a core checkout. For
   each change that touches a plugin-facing surface (Contracts, commands,
   manifest fields, HTTP APIs, admin resources plugin authors use), note the
   doc or skill that describes it.
2. **Collect new lessons.** Anything learned since the last harvest that a
   plugin, theme or integration developer would hit: a failure mode for
   `docs/pitfalls/`, a convention, a sharper example. Only public, verifiable
   facts qualify — if a lesson references private infrastructure or
   unreleased work, it stays out.
3. **Draft the updates.** Edit the affected docs and skills; update each
   file's "verified against" header to the core/SDK versions actually
   checked. Remove "enforced from version X" phrasing once X is released —
   describe the released behaviour plainly.
4. **Advance the CI pin** in `.github/workflows/ci.yml` (the blocking
   `doc-lint` matrix entry) to the new core release tag, and fix whatever the
   lint then reports.
5. **Verify:** `composer doc-lint -- <core> --sdk=<sdk> --pages=<pages>`,
   `php bin/check-links.php`, `php bin/sync-to-sdk.php <sdk> --check` (run
   the sync first if skills changed).
6. **Open one pull request per harvest.** Never push doc changes directly to
   `main`; the PR is the review gate.

## What never goes in

- Unreleased or unfixed weaknesses of any Magna component.
- Private infrastructure, customer or project names, credentials, internal
  URLs.
- Anything the linter cannot verify against a public checkout — when unsure,
  omit (see the content rules in `PLAN.md`).
