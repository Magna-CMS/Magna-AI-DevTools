# Plugin manifest and entry class

`magna.json` and `EntryClass.php` belong to the fictional plugin `acme/events`.
In a real plugin the class lives at the PSR-4 path for `Acme\Events\EventsPlugin`.
Classes it references under `Acme\Events\` are placeholders.

"SDK" is `magna-cms/plugin-sdk` 1.9.0; "core" is Magna 1.7.6.

| Field | Required | Rule | Source |
|---|---|---|---|
| `name` | yes | Lowercase `vendor/package`. The package part must not be a reserved slug: `admin`, `audit`, `auth`, `blocks`, `content`, `delivery`, `install`, `management`, `media`, `plugins`, `privacy`, `settings`, `users`, `webhooks`. | schema `properties.name`; SDK `ManifestValidator::RESERVED_SLUGS` |
| `displayName` | yes | String; schema wants at least 1 character. | schema |
| `description`, `author`, `license` | yes | Strings. | SDK `Manifest::fromArray` |
| `version` | yes | Starts with `x.y.z`. | validator |
| `compat.magna` | yes | String constraint against the core version. | validator; core `PluginCompatibilityCheck` |
| `compat.php` | no | Defaults to `^8.3`. Checked against the running PHP. | SDK `Manifest::fromArray`; core `PluginCompatibilityCheck` |
| `entry` | yes | Class extending `Magna\Plugins\Plugin`. | schema, validator |
| `permissions` | yes | Array (may be empty). Each key matches `^[a-z0-9-]+(\.[a-z0-9-]+)+$`: two or more segments, no underscores. | schema, validator |
| `icon` | no | Relative path to `svg`, `png`, `jpg`, `jpeg` or `webp`. No `..`, leading `/` or URL; only `A-Z a-z 0-9 _ - / .`. | validator |
| `provides` | no | Capability hints. The schema allows boolean values only. | schema `properties.provides` |
| `requires` | no | Plugin name to semver constraint. Must be enabled and compatible; boots first. Cannot list itself. | schema, `validateDependencyMap` |
| `conflict` | no | Same shape. Enabling both is refused. | schema, `validateDependencyMap` |
| `uninstall.tables` | no | Dropped on `--purge`. Core tables and tables another plugin claims are refused. | core `PluginContentTypeSyncer` |
| `uninstall.contentTypes` | no | Content type handles the plugin owns. | core `PluginContentTypeSyncer` |
| `uninstall.settingsGroups` | no | Settings groups deleted on `--purge`. Core groups are refused. Not listed in the schema. | core `PluginSettingsPurger` |
