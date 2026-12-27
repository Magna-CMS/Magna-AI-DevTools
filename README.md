# Magna AI DevTools

**[Website](https://magna.jrstudios.dev) · [Documentation](https://magna.jrstudios.dev/docs)**

Make your AI coding agent Magna-aware.

Magna AI DevTools teaches AI coding agents — Claude Code, Cursor, Codex, GitHub
Copilot and any other agent that reads AI guidelines or skills — how Magna CMS
actually works: its plugin SDK, theme architecture, extension contracts,
HTTP and management APIs, validation tools and quality conventions. With it
installed, you can describe a plugin, theme, core change or app integration in
plain language and your agent builds it the Magna way, validates it with
Magna's own tooling, and prepares it for distribution.

## Why

Magna is young: AI models have almost no Magna code in their training data,
and its conventions — the plugin manifest, its own role system, the delivery
API's key pairs, the Filament 5 admin — are not guessable from general Laravel
knowledge. An agent without this package improvises: it writes code for
packages Magna doesn't use, invents manifest fields and hand-rolls what the
SDK already provides. With it installed, the agent:

- **scaffolds correctly the first time** — real commands
  (`magna:plugin:make`), a valid `magna.json`, the actual SDK contracts;
- **validates its own work** — the skills instruct it to run
  `magna:plugin:validate`, `magna:plugin:doctor`, `magna:theme:check` and
  `magna:block:check` before calling anything done;
- **avoids known traps** — `docs/pitfalls/` catalogues real failure modes
  (zip path separators, manifest/tag version mismatch, stale plugin records)
  so you don't rediscover them;
- **integrates from outside** — the delivery and management API references
  cover key-pair headers, caching, pagination and preview tokens for headless
  frontends and app integrations;
- **contributes to core safely** — the `magna-core-development` skill carries
  core's architecture rules and definition of done;
- **ships marketplace-ready plugins** — the publishing skill walks the
  quality kit and release checklist.

Current scope: this release is knowledge (docs, guidelines, skills) — the
agent runs Magna's artisan tooling itself. The [roadmap](#roadmap) adds an
MCP server that turns these capabilities into structured tool calls.

## What you get

- **AI documentation** (`docs/`) — Magna architecture, plugin development,
  theme development, core contribution rules, API and app-integration
  references, and a catalogue of real-world pitfalls, written for AI agents
  and grounded in the actual core and SDK implementation.
- **Agent skills** (`resources/boost/skills/`) — task-focused instructions for
  building, testing and publishing Magna plugins and themes, and contributing
  to core (`magna-core-development`).
- **Boost guidelines** (`resources/boost/guidelines/`) — picked up
  automatically by [Laravel Boost](https://github.com/laravel/boost) when this
  package is a direct dependency of your project.

## Before you install

Have these in place first:

1. **A Magna project** — a Magna CMS core checkout (1.7+), or a plugin/theme
   project that requires `magna-cms/plugin-sdk` (1.8+), on PHP 8.3+.
2. **An AI coding agent** — Claude Code, Cursor, Codex, GitHub Copilot, or any
   agent that reads AI guidelines or skill files.
3. **Laravel Boost** (recommended) — the delivery vehicle that writes this
   package's guidelines and skills into your agent's configuration:

   ```bash
   composer require --dev laravel/boost
   ```

   Boost is optional: without it you can still point your agent at the
   Markdown docs directly (see "Without Boost" below), but you lose the
   automatic per-agent setup and Boost's own Laravel tools.

## Install

Step 1 — require the package (it must be a **direct** dev dependency of your
project; Boost ignores copies pulled in transitively):

```bash
composer require --dev magna-cms/devtools
```

Step 2 — run Boost's installer:

```bash
php artisan boost:install
```

Third-party packages are opt-in: tick `magna-cms/devtools` when the installer
asks "Which third-party AI guidelines/skills would you like to install?".

Step 3 — verify: your agent's instructions now include a Magna guideline, and
its skills list shows the `magna-*` skills (in Claude Code, `/skills` or the
available-skills list). Re-run `php artisan boost:install` after upgrading the
package to refresh them.

Boost's installer discovers the Magna guidelines and skills from this package
and writes them into your agent's configuration. Third-party packages are
opt-in: tick `magna-cms/devtools` when the installer asks "Which third-party AI
guidelines/skills would you like to install?". Boost remembers the choice in
`boost.json` under `packages`; a non-interactive run
(`php artisan boost:install --guidelines --skills --no-interaction`) installs
only the packages already listed there:

```json
{
    "packages": ["magna-cms/devtools"]
}
```

### Without Boost

Every doc is plain Markdown. Point your agent at
`vendor/magna-cms/devtools/docs/` directly — for example, reference it from
your `CLAUDE.md` / agent instructions file — or publish the docs into your
project (see below) for agents that cannot read `vendor/`.

`magna-cms/plugin-sdk` also ships a generated copy of the same guideline and
skills (from the SDK release that adds `resources/boost/`), so projects that
require only the SDK are covered too. If your project requires both packages
directly, tick only `magna-cms/devtools`: selecting both installs the skills
once but adds the guideline to your agent's instructions twice.

## Requirements

| Component | Version |
|---|---|
| PHP | 8.3+ |
| Magna CMS core | 1.7+ |
| Magna Plugin SDK | 1.8+ |

The documentation is version-stamped; each file states the core and SDK
versions it was written against.

## Using it

Once installed, just describe what you want in plain language — the agent
picks the right skill and follows Magna's own conventions and tooling:

- *"Build a Magna plugin that adds a testimonials content type with an admin
  resource"* — scaffolds with `magna:plugin:make`, writes the manifest,
  content type and Filament resource, validates with `magna:plugin:validate`
  and `magna:plugin:doctor`.
- *"Create a theme with a pricing block and a blog layout"* — builds the theme
  the Magna way and checks it with `magna:theme:check` and
  `magna:block:check`.
- *"Fetch published articles from my Magna site in this Next.js app"* — uses
  the delivery API reference: key-pair headers, caching and pagination
  included.
- *"Prepare this plugin for the marketplace"` — runs the quality kit and
  release checklist from the publishing skill.
- *"Add a setting to core and document it"* — follows the core contribution
  rules (architecture tests, settings pattern, definition of done).

The skills name real commands and real contracts, so the agent verifies its
work with Magna's validators instead of guessing.

## Publishing the docs into your project

The package's service provider is auto-discovered. To copy the docs into your
project (for agents that cannot read `vendor/`):

```bash
php artisan vendor:publish --tag=magna-devtools-docs
```

This writes them to `docs/magna-devtools/`. Re-run it after upgrading the
package to refresh them.

## Checking the docs against core

`bin/doc-lint.php` checks that the paths, `Magna\...` classes and `magna:*`
commands the docs, guideline and skills cite exist in a core checkout (and, when
given, the Plugin SDK and Pages checkouts):

```bash
composer doc-lint -- ../Magna --sdk=../Magna-Plugin-SDK --pages=../Magna-Pages
```

It exits 1 on any miss and prints `file:line: kind: citation (reason)`; `--json`
gives a machine-readable report. A line can exempt a deliberately false citation
with `<!-- doc-lint-ignore: <citation> -->`. CI runs it against core v1.7.6.

## Roadmap

- **Phase 1 (this release):** AI documentation, Boost guidelines, agent skills.
- **Phase 2:** Magna Developer MCP server (hook/service/capability discovery,
  structured validation reports) built on `laravel/mcp`, plus a
  `magna:ai:install` one-command setup.
- **Phase 3:** browser-based visual theme testing, marketplace release
  assistance, capability registry integration.

See [PLAN.md](PLAN.md) for the full architecture and [TASKS.md](TASKS.md) for
the current work queue.

## License

MIT.
