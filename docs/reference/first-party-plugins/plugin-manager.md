# Core Plugin Manager (`magna/plugin-manager`)

> Verified against Magna core 1.7.6 and Plugin SDK 1.9.0 (2026-12-26). Covers public core behaviour only.

A separate first-party plugin, **not public** and not part of a standard Magna install. Its source and internals are not documented here; do not depend on it.

What core itself provides for installing and managing plugins:

- Plugins are Composer packages: `composer require <vendor/package>`, then `php artisan magna:plugin:install <vendor/package>` (installs and enables).
- The admin Plugins page manages installed plugins and catalog installs.
- Core permissions: `plugins.view` (see installed plugins) and `plugins.manage` (enable, disable, uninstall). Treat `plugins.manage` as the right to run third-party code.

See [plugin-runtime-and-distribution.md](../plugin-runtime-and-distribution.md) and [packaging](../../plugin-development/packaging.md).
