# Extension points — how plugins hook into Magna

> Written against Plugin SDK 1.8.x. The authoritative contract list is the SDK
> source: `magna-cms/plugin-sdk` `src/Contracts/`.

All extension is through **capability contracts**: interfaces from
`Magna\Contracts\` that a plugin's entry class opts into. Core calls the
matching method at the right lifecycle point. Not implementing a contract is
always valid — capabilities are additive.

## Capability contracts (SDK 1.8)

| Contract | Method(s) | Provides |
| --- | --- | --- |
| `RegistersAdminResources` | `adminResources()` | Filament resources (CRUD screens) |
| `RegistersAdminNavigation` | `adminNavigation()` | A sidebar nav group (`NavGroup` of `NavItem`s) |
| `RegistersDashboardWidgets` | `dashboardWidgets()` | Admin dashboard widgets |
| `RegistersSettingsPages` | `settingsPages()` | Pages under Settings |
| `RegistersBlocks` | `blocks()` | Page-builder block definitions |
| `RegistersWebhookEvents` | `webhookEvents()` | Custom webhook event keys |
| `RegistersCommands` | `commands()` | Artisan console commands |
| `RegistersMediaSources` | `mediaSources()` | Declares files the plugin stores outside the media library |
| `RegistersSiteKitSections` | `siteKitSections()` | Plugin entities that travel in a site-kit bundle |
| `RegistersDataSources` | — | Dynamic data sources for the page builder |
| `RegistersDynamicTags` | — | Dynamic tags for templated content |
| `RegistersDisplayConditions` | — | Display conditions for builder content |
| `RegistersLoginChecks` | — | Extra checks in the login flow |
| `RegistersCaptchaSurfaces` | — | Captcha-protected surfaces |
| `ExtendsEntryForm` | `entryFormExtensions()` | Extra fields on a content-type form |
| `ExtendsEntryTable` | `entryTableColumns()`, `entryTableFilters()` | Extra columns/filters on entry lists |
| `DecoratesDeliveryResponse` | `decorateDeliveryEntry()` | Inject data into delivery API entries |
| `HandlesPersonalData` | `exportPersonalData()`, `erasePersonalData()` | GDPR export/erase hooks |
| `ProvidesFrontendPages` | — | Frontend page routes served by the plugin |

Check the exact method signatures in the installed SDK before implementing —
`vendor/magna-cms/plugin-sdk/src/Contracts/`. Do not guess parameters.

## Rules that keep extensions correct

1. **Prefer an existing contract over a new one.** If core would need to
   branch on which plugin is installed, that behavior belongs behind a
   contract/hook, not a special case.
2. **Hard vs soft dependencies.** `requires`/`conflict` in the manifest are
   for hard constraints only — they gate enable/boot. For optional
   integrations, check at runtime whether the other plugin is enabled and
   adapt.
3. **Site-kit sections**: keys are `plugin:entity` (colon required). Rows
   reference other records by handle/slug/name, never by database id — ids
   are environment facts and do not survive export/import. `apply()` runs in
   the kit's single transaction: skip a malformed row, throw only when the
   whole section cannot apply.
4. **Media**: every file a plugin stores must be visible to the operator.
   Either ingest through core's `MediaIngestor` (appears in the media
   library), or store on your own disk AND implement `RegistersMediaSources`.
   Confidential sources: no thumbnail, non-null `permission()`.
5. **Public API stability**: contracts and hook payloads are a long-term
   promise to third-party plugins. Changing a contract signature requires a
   deprecation cycle, never an in-place break.
