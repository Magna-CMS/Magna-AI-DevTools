# Frontend forms and localisation

> Written against Magna core 1.7.x (SDK 1.9.x).

How a public (guest-facing) form survives the page cache, how a plugin handles the POST, and how translation strings and locales work for admin, frontend and delivery API. Content-row translation (`translation_group`, `createTranslation`) is in [content-and-delivery.md](content-and-delivery.md) section 5 and is not repeated here. Captcha contracts are in [platform-services.md](platform-services.md) ("Auth: login checks and captcha").

Source of truth: `src/Magna/Frontend/Forms/` (`FormTokenController.php`, `SignedFormTimestamp.php`), `src/Magna/Frontend/resources/views/components/form-token.blade.php`, `src/Magna/Frontend/FrontendServiceProvider.php`, `src/Magna/Frontend/LocaleUrls.php`, `src/Magna/Settings/LocalizationSettings.php`, `src/Magna/Settings/GeneralSettings.php`, `src/Magna/Delivery/DeliveryQueryBuilder.php`, `src/Magna/Plugins/PluginRouteRegistrar.php`, first-party `forms` and `blog` plugins.

## Part A. Public forms

There is **no `FormToken` class**. The "form token" feature is three core pieces plus the framework's CSRF.

| Piece | What it is |
|---|---|
| `GET /_magna/form-token` (route name `magna.form-token`) | `Magna\Frontend\Forms\FormTokenController` (invokable). Registered under the `web` middleware group in `FrontendServiceProvider::boot()`. |
| `<x-magna::form-token/>` | Blade anonymous component (`magna::components.form-token`). Renders an empty hidden `_token` input plus one inline script. |
| `Magna\Frontend\Forms\SignedFormTimestamp` | Static helper for the signed render-time field `_ts` (anti-bot timing check). Not a CSRF token. |

### Why it exists
The Pages plugin caches public pages for guests. A page cached with `@csrf` bakes in the first visitor's token and every later guest gets HTTP 419. So a form on a possibly-cached page must **never** use `@csrf` or `csrf_token()`; it uses `<x-magna::form-token/>`.

### Token endpoint
- `GET /_magna/form-token` returns JSON `{"token": "<session csrf token>"}` (`$request->session()->token()`), status 200.
- Response headers: `Cache-Control: no-store, private, max-age=0` and `setPrivate()`. No CORS header is sent, so another origin cannot read it.
- The token is the visitor's normal Laravel session CSRF token: it lives as long as the session (`config('session.lifetime')`); there is no separate expiry or one-time use. Validation is the framework's own `web`-group CSRF check on the POST (`_token` field or `X-CSRF-TOKEN` header).

### The component
`<x-magna::form-token/>` outputs `<input type="hidden" name="_token" value="" data-magna-form-token>` and (once per page, `@once`) a script that:
- fetches the endpoint (`credentials: 'same-origin'`, `cache: 'no-store'`, headers `Accept: application/json` and `X-Requested-With: XMLHttpRequest`; the XHR header stops the session recording the endpoint as the previous URL) on first `focusin` inside a form that contains the field;
- fills **all** `input[data-magna-form-token]` on the page;
- on `submit` with an empty token, cancels, fetches, then re-submits (`requestSubmit`); if the fetch fails it submits anyway (the POST then fails CSRF with 419).

Consequence: a form needs JavaScript to carry a valid token. A no-JS submit fails with 419.

### Theme author: rendering a form
```blade
<form method="POST" action="{{ url('/forms/'.$handle) }}">
    <x-magna::form-token/>                       {{-- never @csrf on a cacheable page --}}
    <input type="hidden" name="_ts" value="{{ $stamp }}">   {{-- optional anti-bot timing --}}
    {{-- honeypot: real input moved off-screen, tabindex=-1, autocomplete=off, aria-hidden wrapper --}}
    ...fields...
</form>
```
Themes normally do not hand-write form markup; they place the first-party form block and style `.magna-form*` classes. Admin-only or uncacheable pages (logged-in portals) may still use `@csrf`.

### Plugin author: handling the POST
Rules taken from the first-party `forms` and `blog` plugins:
1. Put the route in `routes/web.php` (mounted at the application root under the `web` group by `PluginRouteRegistrar`; there is no automatic plugin prefix, pick a prefix no permalink can produce, e.g. blog uses `/_blog/{post}`). Plugin web routes cannot be un-shadowed; core only logs collisions.
2. Add `throttle:N,M` middleware (forms: `throttle:10,1`, blog comments: `throttle:10,1`). Per-IP rate limiting is the only mandatory brake; captcha validation runs before service-level throttles.
3. Keep the controller thin; decide spam/validation/storage in a handler class.
4. Return JSON when `$request->expectsJson()` (200 on ok, 422 on validation failure), otherwise `back()->withInput()->withErrors(...)` / `back()->with(...)`.
5. Spam traps stay silent: a honeypot hit or too-fast post returns the same success response and stores nothing.

#### `SignedFormTimestamp`
```php
final class SignedFormTimestamp {
    public const FIELD = '_ts';
    public static function issue(string $purpose): string;                       // "<unix>.<hmac>"
    public static function passes(mixed $stamp, string $purpose, int $minSeconds): bool;
}
```
- Stamp = `{now()->getTimestamp()}.{hash_hmac('sha256', "$purpose:$ts", config('app.key'))}`; compared with `hash_equals`; the timestamp part must be digits, at most 12 characters.
- `$purpose` scopes the stamp: a stamp issued for `magna-forms` fails for `blog-comments`. Use a unique purpose string per form (`vendor-feature`).
- `passes()` is true only if the signature is valid and `now - issuedAt >= $minSeconds`. There is **deliberately no maximum age** (a cached page keeps its stamp) and no replay tracking, so a captured stamp is reusable forever for the same purpose. Treat it as a speed bump, not an authentication factor.
- Uses the app clock (`now()`), so tests can freeze time.

#### Captcha
Declare a surface with `Magna\Contracts\RegistersCaptchaSurfaces` (see platform-services.md) and add core's rule to the validator:
```php
use Magna\Auth\Captcha\Rules\Captcha;
$rules['captcha_token'] = ['nullable', 'string', new Captcha('acme.feature.form')];
```
`blog` does this for its comment form (surface key `blog.comments`, `CaptchaKeypair::Portal`, guarded by `class_exists(Captcha::class)`). With no captcha plugin bound the rule passes. The first-party `forms` plugin declares **no** captcha surface and does not use the rule (verified: no `RegistersCaptchaSurfaces` in it); its protection is throttle + honeypot + timing.

### First-party `forms` plugin: submission flow (integration level)
- Manifest `magna-cms/forms`, permissions `forms.manage`, `forms.submissions`; tables `forms_forms`, `forms_submissions`. Admin pages: forms index and submissions (settings pages).
- Contributes one block, handle `form` (fields `heading`, `form` = select of form handles via `FormOptions`). The block view `resources/views/blocks/form.blade.php` is also registered on the shared `magna::` view namespace so the theme -> `magna` block-view chain finds it. A deleted form renders nothing.
- Public route: `POST /forms/{handle}`, name `forms.submit`, `throttle:10,1`, controller `Magna\Forms\Http\Controllers\FormSubmissionController@store`. Unknown handle -> 404.
- Posted fields: `_token`, `_ts`, honeypot `website_url` (`FormSubmissionHandler::HONEYPOT`, must stay empty), and `fields[<handle>]` values. Stamp purpose `magna-forms`, minimum 2 seconds (`MIN_SECONDS`).
- `FormSubmissionHandler::handle(Form, Request): array{ok, errors, message}`: automated -> silent success; else validate with rules derived from the form definition (`FormFields::rules`); if `store_submissions`, create a `Submission` (`data`, `ip_hash` = `Submission::hashIp($ip)`); then email each valid address in `notify_emails` via `Mail::to()->send(new SubmissionMail(...))` synchronously. A mail failure is reported (`report($e)`), never shown to the visitor. See [mail-and-notifications.md](mail-and-notifications.md).
- On success a non-JSON post flashes `magna_form_sent.<handle>` which the block view shows instead of the form.
- Forms travel in site kits (`FormsSection` via `RegistersSiteKitSections`).

## Part B. Localisation

### Three separate locale concepts
| Concept | Source | Used for |
|---|---|---|
| Content locale | `locale` column on localizable content rows | which translation of an entry is served |
| Site locales | `LocalizationSettings` + `GeneralSettings::default_locale` | allowed locales, fallback, URL prefix |
| UI string locale | Laravel `app()->getLocale()` (`config('app.locale')`, env `APP_LOCALE`, default `en`) | `__()` lookups |

### Settings (typed, admin-editable at Settings -> General)
`Magna\Settings\LocalizationSettings` (`src/Magna/Settings/LocalizationSettings.php`):

| Property | Default | Meaning |
|---|---|---|
| `available_locales` | `['en']` | every supported locale code. `EntryLocales::resolve()` throws `ValidationException` (key `locale`) for a non-empty locale not in this list. |
| `fallback_locale` | `'en'` | locale served at bare (unprefixed) URLs and tried second in delivery fallback |
| `rtl_locales` | `[]` | stored and edited; **no consumer found** in core, first-party plugins or `themes/magna` (docblock says the admin panel and Pages renderer use it; not verified in code). A theme must set `dir` itself. |

`GeneralSettings::default_locale` (default `'en'`) is a separate property (the delivery chain's third step).

### Locale resolution by surface
| Surface | How the locale is chosen |
|---|---|
| Frontend (Pages) | URL prefix only. `LocaleUrls::split($path)`: the fallback locale lives at bare paths; any other **available** locale as first segment (`/fr/about`) is stripped and used; a first segment that is not an available non-fallback locale is just a slug. `PageController` then calls `app()->setLocale($locale)` when a prefix matched. Bare paths do **not** call `setLocale`, so they use `config('app.locale')`. No Accept-Language, cookie or session detection exists (verified: no such code in core `src` or plugins). |
| Delivery API | `?locale=` query parameter only, on localizable types. Chain: requested -> `LocalizationSettings::fallback_locale` -> `GeneralSettings::default_locale` -> `''`; first locale with a matching row wins; resolved locale is added to `Surrogate-Key` as `locale:<code>`. No Accept-Language handling (verified). The requested value is not checked against `available_locales`; an unknown one just matches no row and the chain continues. |
| Admin | Filament panel; no per-user locale switch found in core (not verified beyond the absence of `setLocale` calls in `src/`). Strings are English. |
| Content writes | `EntryManager` -> `EntryLocales::resolve()` as above. |

Use `Magna\Frontend\LocaleUrls` (`split`, `effective`, `urlFor`, `fallback`, `available`) for every locale-prefixed URL or hreflang; never concatenate prefixes by hand. `RenderContext::locale()` gives the locale of the current public render.

### Translation groups command
`php artisan magna:content:add-translation-groups` (no options): adds and backfills the `translation_group` column on content-type tables created before it existed. Idempotent; run once on old installs. `EntryLocales::hasTranslationGroupColumn()` falls back to the legacy "same first slug field" identity until then.

### Translation strings (`__()`)
- **Core ships no `lang/` files** (the repo `lang/` contains only `vendor/`). Core Filament admin and notification strings are plain English literals, not translation keys. `__()` is used in only a handful of places (the captcha rule message, forgot-password status `passwords.sent`, `partials/pagination.blade.php` with the English-text keys `Page navigation`, `Newer`, `Older`, `Page :page of :last`). Missing key -> the key itself is shown, so those English-text keys are safe.
- **Plugins** ship `lang/<locale>/<file>.php` and register a namespace in `boot()`. There is no SDK helper and no manifest field; the SDK base class deliberately leaves it to a container call:
```php
$this->app->make('translator')->addNamespace('acme', $this->basePath.'/lang');
```
Then `__('acme::file.key', $replace, $locale)`. `blog` registers namespace `blog` from `lang/` (files `builder`, `enums`, `resources`, `settings`, `frontend`; extra `frontend.php` for `hi`, `kn`, `ml`, `ta`); `docs` registers `docs` from `resources/lang/` (nine locales). Keys are dotted file-relative (`blog::enums.post_status.draft`), enum labels resolve via `__()` in the enum.
- Public-page strings that must follow the URL locale pass the locale explicitly (blog: `__('blog::frontend.breadcrumbs.home', [], $locale)`), because bare paths do not set the app locale.
- **Themes** ship no translation files (none under `themes/magna`); theme text is authored in block/page content per locale or hard-coded in views.
- JSON translation files (`lang/<locale>.json`) are standard Laravel and would work for the application lang path; none are shipped and this is not verified for plugins.

## Rules for agents
- Never put `@csrf` or `csrf_token()` in a form that can be served from the page cache; use `<x-magna::form-token/>` and remember it needs JavaScript.
- There is no `FormToken` class; do not invent one. The endpoint is `GET /_magna/form-token`; CSRF validation is the framework's.
- Give every public POST route `throttle:` middleware; put it on a prefix that cannot collide with a page permalink.
- Use a unique `SignedFormTimestamp` purpose per form, treat it as a timing hint only (no expiry, replayable), and never as authentication.
- Protect a new public form with a declared captcha surface and core's `Captcha` rule; guard with `class_exists`. Do not assume the `forms` plugin has captcha: it does not.
- Spam traps (honeypot, timing) must return the normal success response and store nothing.
- Register plugin translations with `translator->addNamespace(<slug>, $this->basePath.'/lang')` in `boot()`; prefix every key with the namespace.
- Pass the locale explicitly to `__()` for strings on locale-prefixed public pages; do not rely on `app()->getLocale()` on bare paths.
- Never hand-build `/{locale}/...` URLs or hreflang; use `LocaleUrls`.
- Do not rely on `rtl_locales` to change rendering; set `dir` in the theme layout.
- Do not add Accept-Language negotiation assumptions to the delivery API; it only reads `?locale=`.
