# CLI Reference — every `magna:*` and first-party plugin command

> Written against Magna core 1.7.x (SDK 1.9.x). Generated from `php bin/inventory.php <core>`; Source of truth: `src/Magna/*/Console/`, plugin `Console/` directories, and the `Command::$signature` of each class.

Run everything with `php artisan <command>`. Arguments in `[brackets]` are optional, `name*` is an array, an option ending in `=` takes a value. Run `php artisan <command> --help` for the authoritative option text on your checkout. Laravel's own commands (`migrate`, `queue:work`, `schedule:run`, `storage:link`, `optimize:clear`) are not repeated here.

## How commands are registered
- Core commands are registered by each subsystem's service provider (`$this->commands([...])` inside `runningInConsole()`).
- A plugin registers commands by implementing `Magna\Contracts\RegistersCommands` on its entry class; the commands exist only while the plugin is **enabled**.
- Several commands documented as "core" in other pages are shipped by the first-party `pages` plugin (`magna:block:check`, `magna:theme:check`, `magna:theme-addon:make`, `magna:site:*`). They are absent when `pages` is disabled — check the Origin column.

## Which command for which job
| Job | Command(s) |
|---|---|
| Scaffold, validate, diagnose a plugin | `magna:plugin:make`, `magna:plugin:validate --json [--strict] [--all]`, `magna:plugin:doctor` |
| Plugin lifecycle | `magna:plugin:list/info/enable/disable/install/uninstall [--purge]` |
| Content types and schema | `magna:type:make`, `magna:schema:diff/sync/export/encrypt`, `magna:content:add-indexes`, `magna:content:add-translation-groups` |
| Themes, blocks, site kits | `magna:theme:check`, `magna:theme-addon:make`, `magna:block:check`, `magna:site:export/diff/sync` |
| Permissions | `magna:permissions:list` |
| Operations | `magna:backup:run/prune`, `magna:core:status/resume/rollback/repair`, `magna:updater:check`, `magna:licensing:verify`, `magna:panel:path` |
| Privacy | `magna:privacy:export/erase/purge-exports` |
| Housekeeping (scheduled) | `magna:audit:prune`, `magna:notifications:prune`, `magna:revisions:prune`, `magna:webhooks:prune-deliveries`, `magna:publish:scheduled` |

## Core commands
| Command | Arguments | Options | Description | Origin |
|---|---|---|---|---|
| `magna:audit:export` |  | --from= --to= | Export audit log entries as JSON lines for SIEM ingestion. | core |
| `magna:audit:prune` |  | --days= | Delete audit log entries older than the retention window | core |
| `magna:backup:prune` |  |  | Delete backups past the configured retention policy. | core |
| `magna:backup:run` |  |  | Run a backup using the current Backup Manager settings. | core |
| `magna:bench:seed` |  | --types= --entries= --media= --fresh | Seed benchmark data for the delivery API performance harness | core |
| `magna:content:add-indexes` |  |  | Add missing performance indexes to existing content-type tables | core |
| `magna:content:add-translation-groups` |  |  | Add and backfill the translation_group column on existing content-type tables. | core |
| `magna:core:repair` |  | --archive= --sha256= | Re-apply the running core release from its archive and record the delivery | core |
| `magna:core:resume` |  |  | Finish a switched core update under the new code, or clear one that stopped early | core |
| `magna:core:rollback` | [run] |  | Rename the previous release back over a switched core update | core |
| `magna:core:status` |  | --config | Show the running core version, the recorded delivery, and any unfinished update | core |
| `magna:licensing:verify` |  |  | Re-verify this site's licences and enforce any that have ended | core |
| `magna:media:reconvert` |  | --preset= --id= | Re-queue conversion jobs for existing media items. | core |
| `magna:notifications:prune` |  | --days= | Delete read bell notifications older than the retention window | core |
| `magna:panel:path` |  | --root --admin | Show, or move, the path the admin panel answers on | core |
| `magna:permissions:list` |  |  | List all registered permission keys and the roles that hold them | core |
| `magna:plugin:disable` | name |  | Disable an enabled Magna plugin (data is preserved). | core |
| `magna:plugin:doctor` | [name] |  | Diagnose the health of enabled plugins (files, autoload, dependencies, drift). | core |
| `magna:plugin:enable` | name |  | Enable a discovered Magna plugin (validates manifest, runs migrations, registers permissions). | core |
| `magna:plugin:info` | name |  | Show metadata, dependencies and status for a plugin. | core |
| `magna:plugin:install` | name |  | Install and enable a Magna plugin (assumes the Composer package is already required). | core |
| `magna:plugin:list` |  |  | List all discovered Magna plugins and their current state. | core |
| `magna:plugin:make` | name |  | Scaffold a new Magna plugin (SDK-based) in plugins-dev/. | core |
| `magna:plugin:uninstall` | name | --purge | Remove a plugin from Magna. Use --purge to also drop its data (irreversible). | core |
| `magna:plugin:validate` | [name] | --all --json --strict | Validate plugin manifests, dependencies and cross-plugin collisions. | core |
| `magna:privacy:erase` | [identifier] | --id= --force | Erase a user's personal data (GDPR erasure request) | core |
| `magna:privacy:export` | [identifier] | --id= | Export a GDPR personal-data archive for a user | core |
| `magna:privacy:purge-exports` |  | --days= | Delete GDPR export archives older than the TTL | core |
| `magna:publish:scheduled` |  |  | Publish entries that were scheduled for a past or current time. | core |
| `magna:revisions:prune` |  | --keep= | Prune old revisions (labeled revisions are kept) and sweep revisions orphaned by deleted entries. | core |
| `magna:schema:diff` |  |  | Compare registered content type schemas against the live database. | core |
| `magna:schema:encrypt` |  | --type= --field= --chunk= | Encrypt existing plaintext values for a schema field marked encrypted=true | core |
| `magna:schema:export` |  | --dir= --force | Export database-defined content types to JSON schema files. | core |
| `magna:schema:sync` |  | --allow-destructive | Apply schema changes to the live database. | core |
| `magna:type:make` | handle | --displayName= --localizable --draftable | Scaffold a new content type schema file at schemas/{handle}.json | core |
| `magna:updater:check` |  |  | Check in with Update Manager for core and plugin updates | core |
| `magna:webhooks:prune-deliveries` |  | --days= | Delete webhook delivery log entries older than the retention window | core |

### Notes on core commands (verified in the command classes)
- `magna:bench:seed` is a development/benchmark harness for the Delivery API — never run it against a real site (`--fresh` drops existing benchmark data first).
- `magna:schema:sync` is non-destructive by default; destructive column drops need `--allow-destructive`. Always run `magna:schema:diff` first.
- `magna:plugin:uninstall` keeps data unless `--purge` is passed; purge is irreversible and limited to the tables/content types listed in the manifest's `uninstall` block.
- `magna:core:*` belong to the in-place core updater (see `plugin-runtime-and-distribution.md` §10). `magna:core:rollback [run]` renames the previous release back over a switched update (the pending run when `run` is omitted).
- `magna:panel:path` with no options prints the current admin path; `--root` / `--admin` move it (see `plugin-runtime-and-distribution.md` §12).
- `magna:privacy:erase` and `magna:plugin:uninstall --purge` destroy data; never run them on behalf of a user without explicit instruction.

## Commands shipped by first-party plugins
These exist only while the plugin is enabled. Deep detail per plugin lives in `first-party-plugins/<slug>.md`.

### `pages`

| Command | Arguments | Options | Description | Origin |
|---|---|---|---|---|
| `magna:block:check` | path |  | Validate a block.json definition file | plugin:pages |
| `magna:pages:cache-prune` |  |  | Delete expired entries from the Magna Pages page cache. | plugin:pages |
| `magna:pages:demo` |  | --force | Install the Magna Pages demo site (pages, menu, home page, Launch theme). | plugin:pages |
| `magna:pages:e2e-user` |  | --password= | Create the end-to-end test user for the Pages builder Playwright suite. | plugin:pages |
| `magna:pages:prune-fixtures` |  | --dry-run --quiet-unless-found | Delete the pages left behind by the Playwright end-to-end suite. | plugin:pages |
| `magna:site:diff` | path |  | Compare a site-kit bundle against this environment | plugin:pages |
| `magna:site:export` | path |  | Export pages, templates, menus, and site settings as a site-kit bundle | plugin:pages |
| `magna:site:sync` | path |  | Apply a site-kit bundle to this environment (upserts only) | plugin:pages |
| `magna:theme-addon:make` | name | --extends= --pairs-with= | Scaffold a theme addon (extends + pairsWith) in the themes directory | plugin:pages |
| `magna:theme:check` | [theme] |  | Audit theme packages: manifest, tokens, and the restricted view rules | plugin:pages |

### `blog`

| Command | Arguments | Options | Description | Origin |
|---|---|---|---|---|
| `blog:export` |  | --out= | Export all blog content (posts, taxonomies, meta) to a JSON bundle. | plugin:blog |
| `blog:flush-views` |  |  | Persist cache-buffered blog post view counts to the database. | plugin:blog |
| `blog:import` | file |  | Import blog content from a JSON bundle (idempotent, matched by slug). | plugin:blog |
| `blog:import-wxr` | file |  | Import posts, categories and tags from a WordPress WXR export. | plugin:blog |
| `blog:publish-scheduled` |  |  | Publish scheduled blog posts whose publish date has passed. | plugin:blog |
| `blog:reindex` |  |  | Rebuild the search_text column for all blog posts. | plugin:blog |

### `docs`

| Command | Arguments | Options | Description | Origin |
|---|---|---|---|---|
| `magna:docs:export` |  | --output= --collection= --no-drafts --no-media --settings | Export docs collections, pages, translations and media to a portable .zip archive. | plugin:docs |
| `magna:docs:import` | archive | --conflict= --dry-run --no-media --settings | Import a Magna Docs archive (collections, pages, translations, media). | plugin:docs |
| `magna:docs:sync` |  | --source= --collection= --dry-run | Sync canonical Markdown docs into the Magna Docs site. | plugin:docs |

### `seo`

| Command | Arguments | Options | Description | Origin |
|---|---|---|---|---|
| `seo:analyse` | [source] [id] | --keyword= --all | Analyse a page for on-page SEO against a focus keyword. | plugin:seo |
| `seo:bing` |  |  | Submit indexable URLs to Bing Webmaster Tools. | plugin:seo |
| `seo:import` | file | --type= --apply | Import SEO meta from a WordPress WXR export (Yoast, Rank Math, AIOSEO, SEOPress). | plugin:seo |
| `seo:indexnow` |  |  | Submit all indexable URLs to IndexNow. | plugin:seo |
| `seo:redirects` | action file |  | Import or export redirect rules as CSV. | plugin:seo |
| `seo:robots` |  | --restore | Take over robots.txt and favicon.ico by moving the static files in public/ aside, or --restore them. | plugin:seo |
| `seo:scan` |  | --strict --queue | Run the static SEO site scan over all registered content sources. | plugin:seo |
| `seo:scorecard` |  |  | Check the technical-SEO invariants that must hold for every Magna site. | plugin:seo |

### `defence`

| Command | Arguments | Options | Description | Origin |
|---|---|---|---|---|
| `magna:defence:audit-snapshot` |  |  | Record a daily snapshot of the security-audit score | plugin:defence |
| `magna:defence:baseline` |  |  | Capture a file-integrity baseline of executable files | plugin:defence |
| `magna:defence:baseline-scan` |  |  | Check the last hour against the learned event-rate baseline | plugin:defence |
| `magna:defence:cve-scan` |  |  | Check installed packages for known vulnerabilities (composer audit) | plugin:defence |
| `magna:defence:digest` |  |  | Email a summary of Magna Defence security events (daily or weekly) | plugin:defence |
| `magna:defence:disable` |  |  | Turn Magna Defence captcha off (database setting) | plugin:defence |
| `magna:defence:enable` |  |  | Turn Magna Defence captcha on | plugin:defence |
| `magna:defence:hub-report` |  |  | Send a signed security summary of this install to the central hub | plugin:defence |
| `magna:defence:purge-events` |  |  | Delete Magna Defence events past their retention window | plugin:defence |
| `magna:defence:reputation-refresh` |  |  | Refresh the IP reputation feed | plugin:defence |
| `magna:defence:scan` |  |  | Scan executable files against the integrity baseline | plugin:defence |
| `magna:defence:status` |  |  | Show the current Magna Defence captcha configuration | plugin:defence |
| `magna:defence:test-captcha` | surface |  | Report whether captcha would challenge a given surface | plugin:defence |
| `magna:defence:unban` | [ip] | --all | Lift Magna Defence auto-response IP bans | plugin:defence |

`magna:pages:e2e-user`, `magna:pages:prune-fixtures` and `magna:pages:demo` exist for the page builder's own test suite and demo site: do not run them on a production site. `forms`, `plugin-manager` and `message-lite` register no CLI commands in 1.7.x.

## Scheduled commands
The scheduler runs only if the host calls `php artisan schedule:run` every minute. Core and plugin tasks are listed in `queues-scheduler-and-caching.md`.

## Rules for agents
- Prefer `--json` output (`magna:plugin:validate --json`) when you need to parse results.
- Run `magna:plugin:validate` and `magna:plugin:doctor` after any manifest, dependency or boot-order change; run `magna:theme:check` after any theme view change; run `magna:schema:diff` before `magna:schema:sync`.
- Never invent a `magna:*` command: confirm with `php artisan list magna` on the checkout, or the table above.
- Never run destructive commands (`--purge`, `--allow-destructive`, `magna:privacy:erase`, `magna:core:rollback`, `magna:core:repair`) without explicit user approval in the conversation.
- A command defined by a plugin is not available until the plugin is enabled; enable it first (`magna:plugin:enable`).
- Do not hand-edit generated files that a command owns (`schemas/*.json` from `magna:schema:export`, site-kit bundles).
