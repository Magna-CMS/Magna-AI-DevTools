# Theme manifest

Rules from core 1.7.6 `Magna\Themes\ThemeManifest`:

- Enforced: `name` (`vendor/name`, lowercase, no dots) and a non-empty string `version`.
- `compat.magna` missing means `^1.0`, so always set it.
- `compat.plugins` entries that are not `"vendor/name": "constraint"` are silently dropped. Checked at activation.
- `displayName` falls back to `name`. Non-string `tags` are dropped.
- `type` other than `magna-theme-addon` becomes `magna-theme`.
- `blockSeeds`: block handle to a map of field handle to value; anything else is dropped.
- `demoContent` is read by `Magna\Themes\ThemeContent`, not `ThemeManifest`. Paths are relative to the theme root.

Addons only (ignored on a normal theme):

```json
{
    "type": "magna-theme-addon",
    "extends": "acme/aurora",
    "pairsWith": ["acme/events"],
    "priority": 10
}
```

`extends` is a theme name or `"*"`, `pairsWith` must be a non-empty list, `priority` is an integer (default `0`).
