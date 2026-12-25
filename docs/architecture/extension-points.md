# Extension points — how plugins hook into Magna

> Verified against Magna core 1.7.6 and Plugin SDK 1.9.0 (2026-12-26).
> The authoritative contract list is the SDK
> source: `magna-cms/plugin-sdk` `src/Contracts/`.

All extension is through **capability contracts**: interfaces from
`Magna\Contracts\` that a plugin's entry class opts into. Core calls the
matching method at the right lifecycle point. Not implementing a contract is
always valid — capabilities are additive. Exception: `ExtendsEntryTable` is
defined in the SDK but core 1.7.6 never calls it (inert).

## Capability contracts (SDK 1.9)

Entry-class contracts (namespace `Magna\Contracts\`; signatures copied from the SDK source):

| Contract | Method signature(s) | Provides |
| --- | --- | --- |
| `RegistersAdminResources` | `adminResources(): array` | Filament resources (CRUD screens) |
| `RegistersAdminNavigation` | `adminNavigation(): NavGroup` | A sidebar nav group (`Magna\Admin\Nav\NavGroup` of `NavItem`s) |
| `RegistersDashboardWidgets` | `dashboardWidgets(): array` | Admin dashboard widgets |
| `RegistersSettingsPages` | `settingsPages(): array` | Pages under Settings |
| `RegistersBlocks` | `blocks(): array` | Page-builder block definitions |
| `RegistersWebhookEvents` | `webhookEvents(): array` | Custom webhook event keys |
| `RegistersCommands` | `commands(): array` | Artisan console commands |
| `RegistersMediaSources` | `mediaSources(): iterable` | `MediaSource`s for files the plugin stores outside the media library |
| `RegistersSiteKitSections` | `siteKitSections(): array` | `SiteKitSection`s: plugin entities that travel in a site-kit bundle |
| `RegistersDataSources` | `dataSources(): array` | Dynamic data sources for the page builder |
| `RegistersDynamicTags` | `dynamicTags(): array` | Dynamic tags for templated content |
| `RegistersDisplayConditions` | `displayConditions(): array` | Display conditions for builder content |
| `RegistersLoginChecks` | `loginChecks(): array` | `LoginCheck`s: extra checks in the login flow |
| `RegistersCaptchaSurfaces` | `captchaSurfaces(): array` | `CaptchaSurface`s: captcha-protected surfaces |
| `ExtendsEntryForm` | `entryFormExtensions(string $contentType): array` | Extra fields on a content-type form |
| `ExtendsEntryTable` | `entryTableColumns(string $contentType): array`, `entryTableFilters(string $contentType): array` | Extra columns/filters on entry lists (**inert**: core 1.7.6 never calls it) |
| `DecoratesDeliveryResponse` | `decorateDeliveryEntry(string $contentType, string $entryId, array &$payload): void` | Inject data into delivery API entries |
| `HandlesPersonalData` | `exportPersonalData(Authenticatable $user): array`, `erasePersonalData(Authenticatable $user): void` | GDPR export/erase hooks |
| `ProvidesFrontendPages` | `frontendPages(): array` | Frontend page routes served by the plugin |

Supporting contracts and value types (implemented by classes the entry class returns, not by the entry class):

| Type | Members | Used by |
| --- | --- | --- |
| `SiteKitSection` (interface) | `key(): string`, `export(): array`, `diff(array $rows): array`, `apply(array $rows, ?string $actorId = null): int` | `RegistersSiteKitSections` |
| `RemovesSiteKitRows` (interface, since 1.9.0) | `keep(array $row): ?string`, `remove(array $rows, ?string $actorId = null): int` | Optional companion a `SiteKitSection` may also implement |
| `MediaSource` (interface) | `key(): string`, `label(): string`, `permission(): ?string`, `isConfidential(): bool`, `count(): int`, `items(int $page, int $perPage, string $search = ''): array` | `RegistersMediaSources` |
| `MediaSourceItem` (final readonly class) | value object returned by `MediaSource::items()` | `MediaSource` |
| `LoginCheck` (interface) | `surface(): string`, `view(): ?string`, `failMode(): FailMode`, `assert(array $state, Request $request): void` | `RegistersLoginChecks` |
| `FailMode` (enum: `Open`, `Closed`) | what happens when a `LoginCheck` crashes with an unexpected exception: `Open` logs and continues, `Closed` denies the attempt | `LoginCheck` |
| `CaptchaProvider` (interface) | `enabled(): bool`, `provider(): string`, `siteKey(string $surface): ?string`, `verify(CaptchaAttempt $attempt): CaptchaResult` | Bound by a security plugin; core ships a null provider |
| `CaptchaSurface`, `CaptchaAttempt`, `CaptchaResult` (final classes), `CaptchaKeypair` (string enum) | value types | `RegistersCaptchaSurfaces`, `CaptchaProvider` |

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
