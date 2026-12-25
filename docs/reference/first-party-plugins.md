# First-party plugins — index

> Written against Magna core 1.7.x (SDK 1.9.x). Source of truth: `plugins-dev/magna/<slug>` in the core checkout (`magna.json`, entry class, `src/`).

Eight plugins ship with Magna and are public surface for integrators. Each has a dedicated page covering manifest, permissions, SDK contracts implemented, extension points it provides, settings, commands, routes, admin screens and tables. Enable state decides whether a plugin's commands, routes and permissions exist.

| Plugin | Page | One-line purpose |
|---|---|---|
| `pages` | first-party-plugins/pages.md | Page builder, menus, site kits, experiments, theme content bindings |
| `forms` | first-party-plugins/forms.md | `form` block, submissions, notification mail |
| `blog` | first-party-plugins/blog.md | Posts, taxonomies, comments, feeds, import/export |
| `docs` | first-party-plugins/docs.md | Documentation sites: collections, pages, export/import/sync |
| `seo` | first-party-plugins/seo.md | Meta, sitemaps, robots, llms.txt, redirects, scans |
| `message-lite` | first-party-plugins/message-lite.md | Messaging API, events, push and email jobs |
| `defence` | first-party-plugins/defence.md | Captcha providers, login checks, security monitoring |
| `plugin-manager` | first-party-plugins/plugin-manager.md | Zip install/update of plugins from the admin |

## Rules for agents
- Extend these plugins only through the extension points their page lists; never patch plugin source for a site-specific need.
- Declare the plugin in `requires` in your own `magna.json` when you depend on it, and guard optional integrations with a runtime enabled-check.
- Do not call another plugin's internal classes; use its events, registries and HTTP API as documented.
