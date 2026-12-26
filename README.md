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

## Install

```bash
composer require --dev magna-cms/devtools
```

With Laravel Boost (recommended):

```bash
composer require --dev laravel/boost
php artisan boost:install
```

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

Boost only discovers packages that are direct dependencies of your project
(listed in your own `composer.json`), so a copy pulled in transitively is
ignored. Without Boost, point your agent at `docs/` directly — every file is
plain Markdown.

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
