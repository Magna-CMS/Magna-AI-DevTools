# Routes, controllers and APIs in plugins

> Verified against Magna core 1.7.6 and Plugin SDK 1.9.0 (2026-12-26).

## Route registration

Plugins declare routes in their `routes/` files; `PluginRouteRegistrar` loads
them for enabled plugins:

- `routes/api.php` → `/api/v1/{package-slug}/` with only the `api` middleware
  (add `magna.api` / auth yourself).
- `routes/web.php` → application root (no prefix) with `web`.
- Reserved slugs get no routes.
- Manifest `permissions` are only registered — routes add their own auth
  middleware and `Gate::authorize()`.

Use named routes and the `route()` helper for links — never hardcode paths
(the admin panel path itself is runtime-configurable).

For a management-scope route use `magna.api:management`. In tests,
`createToken()` alone yields a delivery-scope token (the `scope` column
defaults to `delivery`) and gets a 403; set it explicitly:

```php
$token = $user->createToken('test', ['management'], now()->addDay());
$token->accessToken->forceFill(['scope' => 'management'])->save();
```

## Controller discipline (enforced by core's architecture tests for
first-party code — follow it in third-party plugins too)

- Controllers only: authorize → validate/resolve input → call ONE
  service/repository method → shape the response. Multi-step persistence
  logic lives in a service class.
- **Errors are thrown, never union-returned.** A lookup helper throws
  `NotFoundHttpException` (rendered as `{"message":"X not found."}` 404 by
  the API exception handler); callers are a single line. Never return
  `Model|JsonResponse` unions with `instanceof` guards, and never hand-roll
  `not found` JSON.
- Every public management action contains its own authorization:

```php
public function update(Request $request, string $id): JsonResponse
{
    Gate::authorize('blog.posts.manage');
    // validate, call service, respond
}
```

`Gate::authorize('permission.string')` is the canonical idiom. No
`abort_unless(...can...)`, no Policy classes — abilities are dynamic strings
from the manifest.

## APIs

- Default to Eloquent API Resources for response shaping.
- Content delivered through Magna's delivery API can be decorated via the
  `DecoratesDeliveryResponse` contract instead of new endpoints — prefer it
  when you are only adding fields to existing entry responses.
- Register custom webhook event keys through `RegistersWebhookEvents` rather
  than dispatching HTTP calls yourself; core handles delivery, retries and
  the delivery log.

## Frontend pages

A plugin serving its own public pages implements `ProvidesFrontendPages`.
Blade views: fetch data in the page/component class, never call `app()` or
`Model::query()` inside a Blade view, and split views that grow past ~300
lines into partials.
