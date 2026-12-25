---
name: magna-plugin-testing
description: Write and run Pest tests for a Magna CMS plugin — feature tests for HTTP/API, permissions and Filament resources, lifecycle (enable/migrate/uninstall) tests, and the plugin quality gate. Use when adding tests to a Magna plugin, debugging a failing plugin test, or verifying a plugin change.
---

# Magna plugin testing

Knowledge pack: `vendor/magna-cms/devtools/docs/` — see `reference/plugin-runtime-and-distribution.md` for the test helpers core provides.

## Ground rules

- Pest. Most tests are feature tests. Create test files by hand inside the plugin's `tests/` (`php artisan make:test` writes to the app's `tests/`, not the plugin's).
- The suite runs on SQLite in-memory — always. Never point tests at a real database. Production runs on both MySQL and PostgreSQL: anything driver-specific (index name length, JSON column behavior, collation, PostgreSQL type strictness and case-sensitive `LIKE`) is invisible to the suite — test migrations and key queries against both before release.
- Use factories for models; check existing factory states before building data by hand.
- Test the changed behavior and its important failure modes; no padding tests.

## What to cover for a typical plugin

1. **Authorization**: each management endpoint/resource denies a user without the permission (403) and allows one with it. Permissions are manifest strings — grant them through Magna's role API, not by mocking Gate.
2. **Validation**: invalid input returns 422 with the field errors.
3. **Not found**: unknown ids return the standard 404 JSON (`{"message":"X not found."}`).
4. **Domain services**: unit-level behavior of services, including edge cases.
5. **Lifecycle**: plugin enables cleanly (migrations run, permissions registered); uninstall `--purge` drops exactly the declared tables.
6. **Contracts**: each capability method returns the expected class list/structure (e.g. `adminResources()`), and site-kit sections round-trip export → apply.
7. **Personal data**: if `HandlesPersonalData` is implemented, export includes and erase removes the user's data.

## API tokens in tests

`createToken()` sets Sanctum abilities only. Magna reads the token's own `scope` column, which defaults to `delivery`, so a `magna.api:management` route answers 403 `A management-scope token is required for this endpoint.` Set both, as core's own tests do:

```php
$role = Magna\Auth\Role::factory()->create();
$role->grant('enquiries.enquiries.manage');
$user = Magna\Users\User::factory()->create();
$user->assignRole($role);

$token = $user->createToken('test', ['management'], now()->addDay());
$token->accessToken->forceFill(['scope' => 'management'])->save();

$this->withToken($token->plainTextToken)->getJson('/api/v1/enquiries/enquiries')->assertOk();
```

## Plugin factories

The scaffolded `composer.json` maps only `src/`. For `database/factories/`, add a second entry under `autoload.psr-4` (not `autoload-dev`; core's plugin autoloader reads only `autoload`), e.g. `"Acme\\Enquiries\\Database\\Factories\\": "database/factories/"`, run `composer dump-autoload`, and point the model at its factory (`#[UseFactory(...)]` or `newFactory()`).

## Running

```bash
vendor/bin/pest plugins-dev/acme/enquiries/tests          # quick loop
composer plugin-check -- acme/enquiries                    # gate: pint + phpstan + pest
```

A filtered run is for iteration only; before declaring done run the plugin's full suite — filtered runs can hide class-loading and cross-test issues.

## Debugging failures

- Class not found in tests but fine in the browser: autoload/discovery issue — run `php artisan magna:plugin:doctor`.
- Test passes alone, fails in the full run: shared static state or fixed temp paths; isolate per test.
- `config.php` cached: tests refuse to run while `bootstrap/cache/config.php` exists — `php artisan config:clear`.
