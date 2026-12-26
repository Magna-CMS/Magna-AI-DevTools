# Mail and notifications

> Verified against Magna core 1.7.6 and Plugin SDK 1.9.0 (2026-12-26), Forms 0.4.1, message-lite 1.3.0.

How core configures and sends mail, which transports exist, how the admin bell and mail notifications work, and how a plugin should send either without depending on a queue worker. Queue and scheduler details are in [queues-scheduler-and-caching.md](queues-scheduler-and-caching.md).

Source of truth: `src/Magna/Settings/` (`MailSettings.php`, `MailConfigurator.php`, `MailTransports.php`, `MailTester.php`, `SettingsServiceProvider.php`), `src/Magna/Admin/Pages/MailSettingsPage.php`, `src/Magna/Notifications/DeferredNotifier.php`, `src/Magna/Admin/Notifications/NotificationRecipients.php`, `src/Magna/Admin/Console/NotificationsPruneCommand.php`, `src/Magna/Auth/`, `src/Magna/Backup/Notifications/`, `src/Magna/Notices/`, `config/mail.php`, `config/queue.php`.

## 1. Mail settings and transports

`Magna\Settings\MailSettings` (typed settings class, edited on the admin Settings page, "Email" tab; the underlying Mail Settings page is hidden from the sidebar and requires permission `settings.manage`):

| Property | Default | Notes |
|---|---|---|
| `driver` | `'smtp'` | mailer name |
| `host` / `port` | `'localhost'` / `25` | SMTP only |
| `username` | `null` | |
| `password` | `null` | `#[Secret]` |
| `encryption` | `null` | `'ssl'`/`'smtps'` -> scheme `smtps`; anything else -> negotiated STARTTLS |
| `from_address` / `from_name` | `'noreply@example.com'` / `'Magna CMS'` | placeholders are treated as "unset" |
| `ses_key` / `ses_secret` (secret) / `ses_region` | `null` / `null` / `'us-east-1'` | |
| `mailgun_domain` / `mailgun_secret` (secret) / `mailgun_endpoint` | `null` / `null` / `'api.mailgun.net'` | |
| `resend_key` (secret) | `null` | |
| `postmark_token` (secret) | `null` | |

### Drivers (`MailTransports`)
`MailTransports::options(): array<string,string>` lists what this install can actually use:

| Driver | Always available | Needs Composer package |
|---|---|---|
| `smtp`, `sendmail`, `log`, `array` | yes | none |
| `ses` | no | `aws/aws-sdk-php` |
| `mailgun` | no | `symfony/mailgun-mailer` |
| `postmark` | no | `symfony/postmark-mailer` |
| `resend` | no | `resend/resend-laravel` |

`available(string $driver): bool`, `packageFor(string $driver): ?string`. Detection uses `Composer\InstalledVersions::isInstalled()`. A stored driver whose package is absent silently falls back to `smtp` at apply time.

### `MailConfigurator::apply()`
Folds stored `MailSettings` over `config('mail')` and `config('services.*')`. Applied at boot and again per Octane operation (listener registered in `SettingsServiceProvider`); it forgets cached mailers (`mail.manager->forgetMailers()`) when the resulting config fingerprint changed. Rules:
- No `settings` table yet (fresh install, migrate) or any throwable -> returns, `.env`/config values stay.
- Driver `smtp` with host `''` or `'localhost'` -> treated as "never configured": only the from address/name is applied; `.env` SMTP config keeps working.
- Other drivers set `mail.default` and write only their own credentials (`services.ses.*`, `services.mailgun.*` plus `mail.mailers.mailgun.transport`, `services.resend.key`, `services.postmark.token`). `log`, `array`, `sendmail` set the name only.
- from address/name overwrite `mail.from.*` only when they differ from the placeholders.
- `config/mail.php` default is `env('MAIL_MAILER', 'log')`: with nothing configured, mail goes to the log channel.

### `MailTester`
`MailTester::send(string $to): array{ok: bool, message: string}` runs `apply()`, refuses when `mail.default` is `log` or `array` (`ok=false`, "does not send anything"), otherwise sends a raw message (subject `Magna test email`) **inline, unqueued**, returning the transport's exception message on failure. The admin page action `sendTest` calls it (`MailSettingsPage::sendTestToSignedInUser()`) with the signed-in user's address.

## 2. How mail is sent

- Core and plugins use plain Laravel mail: `Mail::to($addr)->send(new SomeMailable)` or a `Notification` with `via(): ['mail']` and `toMail(): MailMessage`. There is no Magna-specific mail wrapper and no editable mail-template system in core.
- Core notifications (all `via() = ['mail']`, subject/lines hard-coded English): `Backup\Notifications\BackupFailedNotification`, `BackupSucceededNotification`, `BackupSizeWarningNotification`. Success and size-warning mail goes only to `BackupSettings.notify_emails` (nothing is sent when empty); failure mail goes to `notify_emails`, else all super admins (`NotificationRecipients::superAdmins()`).
- First-party plugin mail: `forms` -> `Magna\Forms\Notifications\SubmissionMail` (Mailable, view `magna-forms::mail.submission`, sent synchronously per address); `message-lite` -> `Jobs\SendOfflineEmail` (queued, sends `Mail\NewMessageNotice`, at most one per conversation per person per time window via atomic `Cache::add`; queue name from `config('message-lite.email.queue')`) and `Jobs\SendMessagePush` (queued push; queue from `config('message-lite.push.queue')`).
- Default queue connection is `database` (`config('queue.default')`, `QUEUE_CONNECTION`; the Performance setting overrides it). Core drains the queue from the scheduler, but a site installed through the web installer may have **no worker or cron**, so anything `ShouldQueue` can sit in `jobs` unsent.

## 3. Sending a notification correctly (queue-aware)

`Magna\Notifications\DeferredNotifier` (constructor `Application $app`):
```php
public function send(array|object $recipients, \Illuminate\Notifications\Notification $n): void;     // runs in app()->terminating(), via Notification::sendNow
public function sendNow(array|object $recipients, \Illuminate\Notifications\Notification $n): void;  // immediate, for console/scheduled code
```
Both use `Notification::sendNow`, so a notification implementing `ShouldQueue` is **not** queued, and any `Throwable` is caught and logged with `Log::warning('A notification could not be delivered.', [notification, exception])`. `send()` defers to after the response (needs an HTTP request lifecycle; in a console command use `sendNow()`). Nothing in core or the public first-party plugins calls it; it is there for plugins. Tradeoff: no retries or backoff.

Choose:
| Situation | Use |
|---|---|
| Web request, must arrive even with no queue worker | `app(DeferredNotifier::class)->send(...)` |
| Console command / scheduled job | `app(DeferredNotifier::class)->sendNow(...)` or `Notification::sendNow` |
| Site known to run a worker, want retries | `ShouldQueue` notification/job, set `->onQueue()` from config |
| Visitor-facing action where mail failure must not fail the request | wrap in `try { } catch (\Throwable $e) { report($e); }` (forms plugin pattern) |

Never put user-controlled text into markup of a mail view unescaped.

## 4. Admin bell (database) notifications

- Table `notifications` (migration `create_notifications_table`, data column converted to JSON). Written through Filament's database notifications: `$user->notifyNow($filamentNotification->toDatabase())`.
- `Magna\Admin\Notifications\NotificationRecipients`:
  - `superAdmins(): Collection<User>`: users with a role where `is_super_admin = true`.
  - `notifyDashboard(string $title, string $body, string $status = 'info'): void` pushes one bell notification to every super admin. `$status` is `'success' | 'danger' | 'warning' | 'info'` (anything else -> info). It uses `notifyNow()` because `sendToDatabase()` is queued and would need a worker. Used by backup, marketplace plugin install, updater and finalizer.
- Prune: `php artisan magna:notifications:prune {--days=90}` deletes **read** rows (`read_at` not null) with `created_at` older than the cutoff; unread are never pruned; `--days` is clamped to at least 1. Scheduled daily in `AdminServiceProvider`.
- Channels in use in core and first-party plugins: `mail` and `database` only. No Slack/SMS/broadcast channel is used by core.

## 5. Dashboard notices

`Magna\Notices\DashboardNotice` (table `dashboard_notices`) is a local cache of announcement banners received during the update check. Categories `system_upgrade`, `welcome`, `announcement`; `DashboardNotice::toShow()` returns the single highest-priority undismissed one (priority order `system_upgrade`, `welcome`, `announcement`). Rendered by Livewire component `magna-dashboard-notices` (`DashboardNoticesBanner`, `dismiss(int $id)` sets `dismissed_at`). Plugins cannot publish notices through an SDK contract; use bell notifications or Filament notifications instead.

## 6. Verification and password-reset mail

- `Magna\Users\User` implements `Illuminate\Contracts\Auth\MustVerifyEmail`; verification and reset mails are the framework's default notifications (no custom `ResetPassword`/`VerifyEmail` class or URL override found in core `src`).
- Verification: `GET /auth/verify-email` (`verification.notice`), `GET /auth/verify-email/{id}/{hash}` (`verification.verify`, middleware `signed`, throttled), `POST /auth/email/verification-notification` (`verification.send`, throttled); all under `auth` + `EnsureTwoFactorEnrolled`. The registration POST (`POST /auth/register`, `auth.register.store`, throttled) fires `Registered`; when `SecuritySettings::require_email_verification` is true it redirects to `verification.notice` instead of logging in.
- Reset: `GET /auth/forgot-password` (`password.request`), `POST /auth/forgot-password` (`password.email`, throttled) calls `Password::sendResetLink` and always flashes `passwords.sent` (same message whether or not the email exists, anti-enumeration); `GET /auth/reset-password/{token}` (`password.reset`), `POST /auth/reset-password` (`password.update`, throttled). All guest-only.
- These depend on working mail settings; on a site whose mail driver is `log`, no mail leaves the server.

## 7. Testing mail
- In the admin: Mail Settings page header action `sendTest` (`MailTester`; not usable with `log`/`array`).
- In development: set driver `log` (messages written to the log channel) or `array`.
- In plugin tests: `Mail::fake()` / `Notification::fake()` (Laravel). `DeferredNotifier::send()` defers to terminating callbacks, so assert with `sendNow()` or run the terminating callbacks.

## Rules for agents
- Never read `.env` mail values to decide how mail is configured; effective config is `.env` plus `MailSettings` folded by `MailConfigurator`.
- Never call `sendToDatabase()` for core admin alerts; use `NotificationRecipients::notifyDashboard()` (no worker needed).
- Use `DeferredNotifier` for notifications that must arrive on worker-less installs; do not assume `ShouldQueue` delivers.
- Never let a mail failure fail or hide a stored user action: catch, `report()`, continue.
- Do not offer or hard-code SES/Mailgun/Postmark/Resend: check `MailTransports::available()`.
- Never log or echo `MailSettings` secrets (`password`, `ses_secret`, `mailgun_secret`, `resend_key`, `postmark_token`).
- Escape all user input in mail views; submissions are public input.
- Add `throttle:` to any route that triggers outgoing mail.
- Do not invent a mail-template registry or notification-channel SDK contract; none exists in core.
- To clean the bell, schedule/run `magna:notifications:prune`; do not delete unread rows.
