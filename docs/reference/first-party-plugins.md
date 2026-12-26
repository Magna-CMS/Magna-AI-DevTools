# First-party plugins — index

> Verified against Magna core 1.7.6 and Plugin SDK 1.9.0 (2026-12-26). Sources: each plugin's public repository under https://github.com/Magna-CMS; the two marked "not public" have no published source.

First-party plugins integrators meet. Each public one has a page covering manifest, permissions, SDK contracts implemented, extension points it provides, settings, commands, routes, admin screens and tables. Enable state decides whether a plugin's commands, routes and permissions exist.

| Plugin | Page | Source (version verified) | One-line purpose |
|---|---|---|---|
| `pages` | [pages](first-party-plugins/pages.md) | [Magna-Pages](https://github.com/Magna-CMS/Magna-Pages) 0.9.4-alpha | Page builder, menus, site kits, experiments, theme content bindings |
| `forms` | [forms](first-party-plugins/forms.md) | [Magna-Forms](https://github.com/Magna-CMS/Magna-Forms) 0.4.1 | `form` block, submissions, notification mail |
| `blog` | [blog](first-party-plugins/blog.md) | [Blog](https://github.com/Magna-CMS/Blog) 1.7.3 | Posts, taxonomies, comments, feeds, import/export |
| `docs` | [docs](first-party-plugins/docs.md) | [Magna-Docs](https://github.com/Magna-CMS/Magna-Docs) 1.3.4 | Documentation sites: collections, pages, export/import/sync |
| `seo` | [seo](first-party-plugins/seo.md) | [Magna-SEO](https://github.com/Magna-CMS/Magna-SEO) 1.3.1 | Meta, sitemaps, robots, llms.txt, redirects, scans |
| `message-lite` | [message-lite](first-party-plugins/message-lite.md) | [message-lite](https://github.com/Magna-CMS/message-lite) 1.3.0 | Messaging API, events, push and email jobs |
| `defence` | [defence](first-party-plugins/defence.md) | not public | Security hardening: login protection, request firewall, integrity scanning |
| `plugin-manager` | [plugin-manager](first-party-plugins/plugin-manager.md) | not public | Plugin management add-on; not part of a standard install |

## Rules for agents
- Extend these plugins only through the extension points their page lists; never patch plugin source for a site-specific need.
- Declare the plugin in `requires` in your own `magna.json` when you depend on it, and guard optional integrations with a runtime enabled-check.
- Do not call another plugin's internal classes; use its events, registries and HTTP API as documented.
