# Plugin structure

> Verified against Magna core 1.7.6 and Plugin SDK 1.9.0 (2026-12-26).

Scaffold — never hand-create the layout:

```bash
php artisan magna:plugin:make acme/blog
```

This creates `plugins-dev/acme/blog/` with the SDK-conformant skeleton. A
Magna plugin is a Composer package:

```
plugins-dev/acme/blog/
├── composer.json          # name acme/blog, requires magna-cms/plugin-sdk ^1.0
├── magna.json             # the Magna manifest (see manifest.md)
├── src/
│   ├── BlogPlugin.php     # entry class extending Magna\Plugins\Plugin
│   └── ...                # models, services, Filament resources, controllers
├── database/migrations/
├── routes/api.php
├── tests/
├── README.md
├── phpunit.xml.dist
└── .gitignore
```

No `resources/views/` is scaffolded — add it yourself if the plugin has views.
Neither are `database/factories/` or the quality kit (`pint.json`,
`phpstan.neon.dist`, `.githooks/`; see `quality.md`). The scaffold also adds a
`path` repository to the app's root `composer.json`.

## Rules

- **Entry class** extends `Magna\Plugins\Plugin` and is named in `magna.json`
  `entry` (fully qualified). Capabilities = interfaces on this class.
- **Namespace** follows PSR-4 from composer.json (e.g. `Acme\Blog\`). Every
  class declares `strict_types=1`.
- **SDK constraint**: `composer.json` requires `magna-cms/plugin-sdk` with a
  caret constraint (`^1.0`). The SDK copy that actually runs is the one the
  host Magna installation owns — a plugin cannot require a newer SDK than the
  host core ships. Target the oldest SDK minor you need and declare real core
  compatibility in `magna.json` `compat.magna`.
- **One plugin, one responsibility set.** Don't reach into another plugin's
  tables or classes; integrate through contracts, events or runtime
  enabled-checks.
- Tables, permission keys, settings keys, site-kit section keys: prefix with
  the plugin's short name (`blog_posts`, `blog.posts.view`, `blog:categories`)
  to avoid cross-plugin collisions (convention). `magna:plugin:validate` checks
  core compatibility and the dependency graph, and only warns on duplicate
  permission keys; manifest schema validity is applied at discovery.

## Development loop

1. Scaffold with `magna:plugin:make`.
2. Implement; keep controllers thin, services fat; classes under 600 lines.
3. `php artisan magna:plugin:enable acme/blog` (validates manifest, runs
   migrations, registers permissions).
4. Iterate; `php artisan magna:plugin:doctor` diagnoses drift (files,
   autoload, dependencies).
5. Validate: `php artisan magna:plugin:validate acme/blog --json`.
6. Quality gate: `composer plugin-check -- acme/blog` (pint + phpstan + pest).

Further reading shipped with the SDK itself:
`vendor/magna-cms/plugin-sdk/docs/` — getting started, manifest, lifecycle,
capabilities, dependencies, testing, best practices, publishing.
