# Media: conversions, URLs and serving

> Written against Magna core 1.7.x (SDK 1.9.x).

Extends the "Media" section of [platform-services.md](platform-services.md) (ingest call, `MediaUrlResolver` signatures, preset registration, `RegistersMediaSources`), which is not repeated. This doc covers limits, the full ingest pipeline behaviour, conversion jobs, serving routes and headers, CDN, SVG handling, events and upload entry points.

Source of truth: `src/Magna/Media/` (`MediaIngestor.php`, `MediaTypePolicy.php`, `MediaUrlResolver.php`, `ConversionPreset.php`, `ConversionPresetRegistry.php`, `MediaServiceProvider.php`, `Jobs/ProcessMediaConversionJob.php`, `Console/MediaReconvertCommand.php`, `Http/Controllers/MediaServeController.php`, `Events/`), `src/Magna/Settings/MediaSettings.php`, `StorageSettings.php`, `UrlSettings.php`, `src/Magna/Management/`, `src/Magna/Admin/Resources/Media/CreateMedia.php`, `config/magna.php` (`media.disk`).

## 1. Data model
- `Magna\Media\Media`: table `magna_media`, ULID `id` (`HasUlids`), `SoftDeletes`. Columns: `folder_id`, `uploaded_by`, `disk`, `path`, `filename`, `original_filename`, `mime_type`, `size`, `width`, `height`, `alt`, `title`, `metadata` (array), timestamps, `deleted_at`. Relations: `folder()`, `uploader()`, `conversions()`. `isImage()` is true for any `image/*` except `image/svg+xml`.
- `MediaConversion` rows: `media_id`, `preset`, `format` (`webp` or `avif`), `path`, `width`, `height`, `size`; upserted per (media, preset, format).
- Stored path: `media/YYYY/MM/<ulid>.<ext>` where the extension comes from the sniffed MIME map, never from the upload name. Conversions: `media/conversions/<media id>/<preset>.<format>` on the same disk.

## 2. Ingest rules (exact behaviour)
Pipeline order in `MediaIngestor::ingest()`: finfo MIME sniff -> allowlist -> size cap -> pixel guard -> process -> store -> `Media` row -> dispatch conversions.

- **Allowlist** (`MIME_EXTENSIONS`, 41 types): jpeg, png, gif, webp, avif, svg, heic, heif, tiff, bmp; pdf; mp4, webm, ogv, mov, avi, mkv; mp3, ogg, wav, weba, m4a, flac, aac; zip, 7z, rar, gz, tar; doc/docx, xls/xlsx, ppt/pptx, odt/ods/odp, rtf, csv, txt. Absent by design: HTML, PHP, JS, executables. Unknown MIME -> `MimeTypeNotAllowedException`.
- **Size caps** (`MediaSettings`, bytes, evaluated per MIME): `max_image_upload_bytes` 20 971 520 (any `image/*` except SVG), `max_svg_upload_bytes` 2 097 152, `max_document_upload_bytes` 52 428 800 (everything else, including audio/video). Over cap -> `MediaIngestException`.
- **Pixel guard**: any raster over 40 000 000 pixels (`getimagesize` header) -> `MediaIngestException`.
- **Re-encode** (strips EXIF/payload) for jpeg, png, gif, webp, avif via Intervention GD at `MediaSettings::default_image_quality` (default 90). If the GD build cannot decode the format (e.g. no AVIF) the upload is **refused**, not stored.
- **Verbatim types**: heic, heif, tiff, bmp get Imagick metadata stripping only when Imagick exists, else stored as-is; PDF, archives, office, text, audio/video are stored byte-for-byte with no content scan.
- `MediaSettings` other fields: `webp_enabled` (default true), `avif_enabled` (default **false**).
- Disk: `ingest(..., ?string $disk)` else `config('magna.media.disk')` (env `MAGNA_MEDIA_DISK`, default `public`).
- `StorageSettings` (`disk` default `'local'`, `s3_key`, `s3_secret`, `s3_bucket`, `s3_region`, `s3_url`) is edited in admin Settings but is **not read by the ingest/serve path** (verified: ingest reads `config('magna.media.disk')`; `StorageSettings` is read only by the settings page and the backup collision checks). Do not assume changing it moves media.

## 3. Conversions
- `ConversionPreset(string $name, int $width, int $height, bool $fit = true, bool $generateWebP = true, bool $generateAvif = true)`, all `readonly`. Built-ins registered in `MediaServiceProvider::register()`: `thumb` 150x150 fit, `card` 600x400 fit, `hero` 1920x1080 `fit: false`. `fit: true` = `cover()` crop to exact size; `fit: false` = `scaleDown()` keeping aspect ratio. Register more at plugin `boot()` via `ConversionPresetRegistry::register()` (same name replaces).
- Job `Magna\Media\Jobs\ProcessMediaConversionJob(string $mediaId, string $presetName)` implements `ShouldQueue` (default queue, no custom tries/backoff, `SerializesModels`). One job per (media, preset), dispatched only for re-encoded rasters (jpeg, png, gif, webp, avif) at ingest. `handle()` silently returns when the media row is gone (it loads with `withTrashed()`, so trashed rows are still processed), the preset is unknown, the media is not an image, or the source file is missing (warning logged). It writes `webp` when `preset->generateWebP && MediaSettings::webp_enabled`, and `avif` when `preset->generateAvif && avif_enabled`, the AVIF encode failure being caught and logged at info level. Output is written to the media's own disk.
- **No on-demand conversion**: a variant that was never generated is never created on request. Without a running queue worker (the default `database` queue needs one) conversions never appear and URLs fall back to the original.
- `php artisan magna:media:reconvert {--preset=} {--id=}`: queues jobs for every `Media` row whose MIME is jpeg/png/gif/webp/avif (not trashed), filtered by `--id` (ULID); `--preset` narrows to one preset; unknown preset names are skipped silently; prints `Queued N conversion job(s).`. Run it after registering a preset or toggling `webp_enabled`/`avif_enabled`.
- Only `webp` variants are ever referenced by `MediaUrlResolver` (`publicUrl`, `srcset`, `conversionPath`, signed route preset). AVIF files are generated and stored but nothing in core links to them.

## 4. URLs and serving routes
`MediaUrlResolver` behaviour beyond the signatures in platform-services.md:

| Call | Result |
|---|---|
| `publicUrl($m)` / `publicUrl($m, 'card')` | webp conversion path if it exists for that preset, else the original path. If `UrlSettings::cdn_url` is non-empty: `rtrim(cdn,'/').'/'.path`. Else if the MIME is **not** inline-safe and route `magna.media.serve.public` exists: `route('magna.media.serve.public', ['media' => id])` (no preset). Else `Storage::disk(disk)->url(path)`. |
| `signedUrl($m, ?$preset, ?Carbon $exp)` | default expiry 1 hour. Disks `s3`, `r2`, `gcs`: `temporaryUrl()` (preset -> its webp path if any, else original). Other disks: `URL::temporarySignedRoute('magna.media.serve', $exp, ['media' => id, 'preset' => $preset])`. |
| `srcset($m)` | all webp conversions ordered by width, `"<url> <width>w"` joined by `, `; URL from CDN or `Storage::disk()->url()`; empty string if none. |

Routes (declared in `MediaServiceProvider::boot()`, outside the `web`/`api` groups: no session, no CSRF; `SubstituteBindings` attached):

| URI | Name | Middleware | Purpose |
|---|---|---|---|
| `GET /_media/{media}` | `magna.media.serve` | `signed` | signed, expiring delivery for private (non-S3) disks; optional `?preset=<name>` (part of the signature) |
| `GET /_media/pub/{media}` | `magna.media.serve.public` | none (unsigned, permanent) | public-disk media that must not render inline |

`MediaServeController` rules:
- Unsigned route: `abort_unless(isPubliclyServable(), 404)`: the media must be **not** inline-safe **and** on disk `public`, `s3`, `r2` or `gcs`. A private-disk row requested here returns 404; inline-safe types (jpeg, png, gif, webp, avif, pdf, mp4, webm, ogv, mov, mp3, m4a, oga, wav, flac, aac) also 404 here by design (they use raw disk URLs).
- The signed route performs **no** disk or type check; the signature is the access control.
- `preset` query: unknown/ungenerated preset -> 404 (never falls back to the original); known -> serves that webp.
- SVG (`image/svg+xml`): always `$disk->download()` (attachment, original filename) with `X-Content-Type-Options: nosniff`.
- Everything else: `$disk->response()` with `X-Content-Type-Options: nosniff`; if not inline-safe also `Content-Disposition: attachment` (RFC 6266 encoded filename).
- No `Cache-Control`, `ETag` or `Expires` is set by this controller; caching is whatever Laravel's streamed file response defaults to (not verified beyond the absence of explicit headers). The doc comment in `publicUrl` about "immutable cache headers" is not implemented in core: set them at the web server/CDN for raw disk URLs.
- `Media` is resolved by route model binding; soft-deleted media is not found (404).

Raw disk URLs (`/storage/media/...` for `public` disk) are served by the web server directly, bypassing the controller entirely. That is why only inline-safe types may use them.

### CDN
`UrlSettings::cdn_url` (default `''`, e.g. `https://cdn.example.com`): when set, `publicUrl()` and `srcset()` prefix every media/conversion **path** with it (`<cdn>/media/2026/12/<ulid>.jpg`). The CDN must mirror the storage disk's public tree. Two consequences: the CDN branch is evaluated **before** the inline-safe check, so SVG and verbatim-stored types get a raw CDN URL with no attachment/nosniff headers from Magna (set them at the CDN); and private-disk media must never be given a CDN origin, use `signedUrl()`.

## 5. SVG handling (integration level)
- Content-sniffed `image/svg+xml` is sanitised with `enshrined\svgSanitize\Sanitizer` (scripts, event handlers, foreign objects removed; `removeRemoteReferences(true)`) before storage. Sanitiser result empty/false -> `MediaIngestException`. Plain `<image href="https://...">` external references are accepted (documented accepted risk in core's security audit notes).
- SVG is never converted, has no `width`/`height`, and is served as a download, so it cannot be used as an inline `<img>` through `MediaServeController`. Use it from a theme only via a URL you control; do not embed user SVG markup inline in Blade.

## 6. Upload entry points
| Entry | Path | Notes |
|---|---|---|
| Management API | `POST /api/v1/manage/media` (multipart: `file`, optional `alt`, `title`, `folder_id`) | `Gate::authorize('media.upload')`; ingest errors -> 422 `{message}`; success 201 `{data: MediaResource}`; fires `MediaCreated` and an audit entry `media.uploaded`. `GET /api/v1/manage/media/{media}` (`media.view`), `DELETE /api/v1/manage/media/{media}` (`media.delete`, fires `MediaDeleted`, audit `media.deleted`), folder routes `GET|POST /api/v1/manage/media/folders`, `DELETE .../folders/{folder}`. |
| Admin Media resource | Filament form -> `CreateMedia::handleRecordCreation()` | Filament's `FileUpload` first writes the raw file to disk `public` under `media/` (accepted types jpeg/png/gif/webp/avif/svg/pdf, max 100 MB), then the page calls `MediaIngestor::ingest(..., disk: 'public')` and deletes the raw file. Disk is hard-coded `public`, not `magna.media.disk`. Does not dispatch `MediaCreated`. |
| Media picker | `Livewire` component `magna-media-picker` (`MediaPickerModal`) | picker URLs use `Storage::disk($m->disk)->url($m->path)`. |
| Plugin code | `IngestsMedia::ingestToMedia(?string $path, string $disk = 'public')` trait, or inject `MediaIngestor` | prefer `MediaIngestor` directly |

API media fields (`Magna\Media\Http\Resources\MediaResource`, used by the Management API): `url` = `publicUrl($media)`, `srcset` = `srcset($media)`.

## 7. Events
`Magna\Media\Events\MediaCreated(public readonly Media $media, public readonly ?string $actorId = null)` and `MediaDeleted(same)`. Dispatched by the Management API controller only (verified: no other dispatcher in core `src`). `DeliveryServiceProvider` listens to both to invalidate delivery caches (`DeliveryCacheInvalidator::handleMediaCreated/handleMediaDeleted`). Webhook events `media.created` / `media.deleted` are listed in platform-services.md (the event-to-webhook wiring was not traced here). A plugin that ingests files itself and needs the same fan-out must dispatch `MediaCreated` itself.

## 8. Plugin-owned files
Files a plugin stores outside `MediaIngestor` are declared with `RegistersMediaSources` (see platform-services.md "Media sources"); declaring does not expose them.

## Rules for agents
- Always ingest uploads through `MediaIngestor::ingest()`; never `Storage::put()` user files into a web-reachable disk, never trust the filename extension or client MIME.
- Never link a private-disk media with `publicUrl()`; use `signedUrl()` (default 1 hour) and do not put it in cacheable pages.
- Never construct `/_media/...` URLs by hand; use `MediaUrlResolver` or the route names `magna.media.serve` / `magna.media.serve.public`.
- Add new presets in a plugin `boot()` and tell the operator to run `php artisan magna:media:reconvert --preset=<name>`; do not expect on-demand generation.
- A working queue worker is required for conversions; do not assume `srcset` is populated immediately after upload.
- Do not rely on AVIF output being referenced anywhere; only webp is linked.
- Do not set `cdn_url` for installs with private media, and set `nosniff` plus attachment-disposition for SVG/verbatim types at the CDN.
- Never inline user SVG into HTML; keep SVG as a downloaded/linked asset.
- If your code ingests files, dispatch `MediaCreated` (and `MediaDeleted` on removal) so delivery caches and webhooks stay correct.
- Do not treat `StorageSettings` as the media disk switch; the effective disk is `config('magna.media.disk')` / the `$disk` argument.
