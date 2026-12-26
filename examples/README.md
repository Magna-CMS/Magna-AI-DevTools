# Examples

All use the fictional vendor `acme`.

- `plugin/magna.json`: plugin manifest with every schema and validator field (annotated in `plugin/README.md`).
- `plugin/EntryClass.php`: entry class implementing admin navigation, commands, personal data and site-kit contracts.
- `theme/theme.json`: theme manifest (notes in `theme/README.md`).
- `sitekit/Section.php`: a `SiteKitSection` that also implements `RemovesSiteKitRows`.

Verified against Magna core 1.7.6 and Plugin SDK 1.9.0 (2026-12-26).
