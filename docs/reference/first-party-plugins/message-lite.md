# Message Lite plugin (`magna-cms/message-lite`)

> Verified against Magna core 1.7.6 and Plugin SDK 1.9.0 (2026-12-26), Message Lite plugin 1.3.0.

Public surface of the first-party **Message Lite** plugin: plain-text conversations between users for any host plugin that needs them. Threads carry an opaque polymorphic context; who may read or write is decided by the host through a contract. Read this before opening threads from your plugin, binding rules, wiring push/email, or building a client against the API. Generic plugin mechanics: [`../plugin-runtime-and-distribution.md`](../plugin-runtime-and-distribution.md); API credentials: [`../api-credentials-and-app-connections.md`](../api-credentials-and-app-connections.md).

Source: https://github.com/Magna-CMS/message-lite (`magna.json`, `src/MessageLitePlugin.php`, `routes/api.php`, `config/message-lite.php`, `src/Contracts/*`, `src/Services/*`, `src/Events/*`, `src/Http/*`, `docs/06-message-lite-developer-integration.md`).

## 1. Manifest facts

| Key | Value |
|---|---|
| name / version | `magna-cms/message-lite` / `1.3.0` (display "Message Lite") |
| entry | `Magna\MessageLite\MessageLitePlugin` |
| compat | `magna: ^1.0`, `php: ^8.3` |
| provides | `apiRoutes: true` |
| uninstall tables | `message_lite_mentions`, `message_lite_device_tokens`, `message_lite_blocks`, `message_lite_attachments`, `message_lite_messages`, `message_lite_participants`, `message_lite_conversations` |

Permission: `message-lite.threads.oversee` — read the moderation queue (`GET /reports`) via `Gate::forUser($user)->allows(...)`, and gates the plugin's media source (below). It grants no right to read thread contents; that is `DecidesParticipation`.

## 2. SDK contracts implemented

`MessageLitePlugin extends Plugin implements RegistersMediaSources`:

| Contract | Contribution |
|---|---|
| `RegistersMediaSources::mediaSources()` | `AttachmentsMediaSource` — lists attachments in the media library as a confidential source (never opened there); permission `message-lite.threads.oversee` |

It also registers the broadcast channel `message-lite.conversation.{conversationId}` (authorised through the same `mayRead` path as HTTP), listens `MessageCreated -> QueueMessageDeliveries`, merges config `message-lite`, and defines a private local disk (default name `message-lite`, root `storage/app/message-lite`, no `url`) unless the site already defines a disk of that name. Routes are mounted by core at `/api/v1/message-lite` with the `api` middleware group; the plugin must not mount them again. The plugin has no admin pages, resources, commands, scheduled tasks, Blade components, blocks or content types.

## 3. What it provides to other plugins

### 3.1 Host contracts (bind your own; the plugin uses `bindIf`, so yours wins)

| Contract | Default | Methods |
|---|---|---|
| `Magna\MessageLite\Contracts\DecidesParticipation` | `Support\ParticipationOnly` (read = is a participant; write = thread open **and** participant) | `mayRead(User $user, Conversation $conversation): bool`, `mayWrite(User $user, Conversation $conversation): bool` |
| `Contracts\PushChannel` | `Push\FcmPushChannel` (FCM HTTP v1) | `send(string $deviceToken, array{conversation_id,message_id,sender_name,body} $payload): PushOutcome`; must not throw for ordinary delivery failure |
| `Contracts\SendsDataMessages` | `FcmPushChannel` | `sendData(string $deviceToken, array $data, ?string $collapseKey = null, ?int $ttlSeconds = null): PushOutcome` (silent data push) |
| `Contracts\DeviceTokenSource` | `Push\DeviceTokenRegistry` (`message_lite_device_tokens`) | `tokensFor(list<string> $userIds): array<string, list<string>>`, `recordOutcome(string $deviceToken, PushOutcome $outcome): void` |

`User` is `Magna\Users\User`. On write, `ConversationService::mayWrite` additionally refuses when a block exists between participants (`BlockService::isBlockedInThread`), whatever your `DecidesParticipation` says.

### 3.2 Services (singletons; resolve from the container)

`ConversationService`:

| Method | Notes |
|---|---|
| `open(?Model $context, array $participants, ?string $subject = null): Conversation` | `$participants` is `userId => role\|null`; reuses an existing thread for the same context + participants |
| `openChannel(?Model $context, string $name, array $participants, ?string $topic = null, string $kind = 'channel'): Conversation` | named group thread, idempotent per (context, name, kind) |
| `openDirect(User $first, User $second, ?Model $context = null): Conversation` | kind `direct`, reuses a two-person thread |
| `addParticipant(Conversation, string $userId, ?string $role = null): Participant`, `removeParticipant(Conversation, string $userId): void` | |
| `close(Conversation): Conversation` | status `closed`; default rules then refuse writes |
| `visibleTo(User): Builder`, `forContext(Model): Builder`, `mayRead`, `mayWrite`, `unreadCount`, `unreadPerThread`, `markRead`, `setMuted`, `updateDetails` | |

`MessageService`: `post(Conversation, User $sender, string $body, ?string $replyToId = null, ?string $threadRootId = null, array $mentions = [], ?string $clientId = null): Message`, `publish(Message)`, `latest/since(...)`, `edit(Message, string $body)`, `withdraw(Message)`. Replies and thread roots are only accepted inside the same conversation; mentions are filtered to thread participants. Also `BlockService`, `AttachmentService`, `PresenceService`, `RecipientResolver`.

**There is deliberately no HTTP endpoint that opens a conversation.** The host opens threads in code in response to its own events.

Context: `context_type` is the model's morph class, `context_id` its ULID key. The API can filter by both (`context_type` + `context_id`, required together).

### 3.3 Events (all in `Magna\MessageLite\Events`, extend `ConversationEvent`, `ShouldBroadcast`, broadcast only when config `message-lite.broadcast === true`, on private channel `message-lite.conversation.{id}`)

| Event | Constructor payload |
|---|---|
| `MessageCreated` | `string $conversationId`, `string $messageId`, `array $message` |
| `MessageEdited` | `string $conversationId`, `array $message` |
| `MessageWithdrawn` | `string $conversationId`, `string $messageId` |
| `ReadCursorAdvanced` | `string $conversationId`, `string $userId`, `string $lastReadAt` |
| `UserTyping` | `string $conversationId`, `string $userId`, `?string $userName` |
| `ConversationUpdated` | `string $conversationId`, `?string $kind`, `?string $name`, `?string $topic` |

`MessageCreated` is also a plain Laravel event: a host can `Event::listen` it to react (audit, notifications) regardless of the broadcast flag. No webhook events are registered.

### 3.4 Jobs

| Job | Dispatched when |
|---|---|
| `Jobs\SendMessagePush` | `MessageCreated` and `message-lite.push.enabled === true`; queue `message-lite.push.queue` (null = default) |
| `Jobs\SendOfflineEmail` | `MessageCreated` and `message-lite.email.enabled === true`; one `Mail\NewMessageNotice` per conversation per person per `email.window_hours`, only for people with no live device token and no read activity in `email.active_minutes` |

## 4. Settings and config

Settings class `Magna\MessageLite\Push\MessageLitePushSettings`, group `message_lite_push`:

| Field | Type | Default | Secret | Note |
|---|---|---|---|---|
| `service_account_path` | ?string | null | **yes** | Path to the FCM service-account credentials, held in the encrypted settings store. Never commit it or print it. |

Config `config/message-lite.php` (merged under `message-lite`):

| Key | Default | Meaning |
|---|---|---|
| `attachments.disk` / `.root` | `message-lite` / `storage_path('app/message-lite')` | private disk |
| `attachments.max_mb` / `.max_per_message` | `10` / `5` | limits |
| `attachments.mime_allowlist` | PDF, JPEG, PNG, WebP, HEIC, text/plain, Word, Excel (docx/xlsx too); no SVG, no archives | matched against the type sniffed from file bytes; keep it an explicit list of types |
| `cors_origins` | `[]` | exact origins (`scheme://host[:port]`) allowed from a browser; empty = no CORS headers |
| `presence.ttl_seconds` | `90` | online window after `POST /presence` (cache only) |
| `broadcast` | `false` | enable real-time broadcast events |
| `typing.throttle_seconds` | see config | min gap between typing broadcasts (faster clients get 202 and nothing is sent) |
| `push.enabled`, `.stale_after_failures` (5), `.body_limit` (120), `.queue` | `false`, ... | push delivery |
| `email.enabled`, `.window_hours` (6), `.active_minutes` (15), `.action_url`, `.queue` | `false`, ... | offline email; `action_url` may contain `{conversation}` |

## 5. CLI commands and schedule

None registered; no scheduled tasks.

## 6. HTTP routes (prefix `/api/v1/message-lite`)

Authentication: every route except the CORS preflight catch-all runs `AllowConfiguredOrigins` + `magna.api:management`, i.e. it requires a valid **management-scope** API token (or an `X-Magna-Key`/`X-Magna-Secret` pair with the same scope rules); delivery-scope tokens get 403. The token's user must be a `Magna\Users\User` (else 401). Some write routes are rate-limited. No route is unauthenticated apart from `OPTIONS`.

| Method | URI | Name | Notes |
|---|---|---|---|
| OPTIONS | `/{path}` | (none) | Preflight; returns 204; adds CORS headers only for an origin listed in `cors_origins` (allowed methods `GET, POST, PATCH, DELETE, OPTIONS`; credentials true; origin echoed, never `*`) |
| GET | `/conversations` | `conversations.index` | Caller's threads, 25 per page; optional `context_type`+`context_id` |
| GET | `/conversations/unread` | `unread` | `{unread}` total |
| GET | `/conversations/{conversation}` | `conversations.show` | 403 unless `mayRead`; includes `may_write` |
| PATCH | `/conversations/{conversation}` | `conversations.update` | `name` (max 100), `topic` (max 255); needs `mayWrite` |
| POST | `/conversations/{conversation}/read` | `conversations.read` | mark read |
| POST | `/conversations/{conversation}/muted` | `conversations.muted` | body `muted` boolean |
| GET | `/conversations/{conversation}/messages` | `messages.index` | `after`, `thread`, `include_replies`; **marks the thread read** |
| POST | `/conversations/{conversation}/messages` | `messages.store` | Rate-limited; `body` (max 5000, optional only when files attached), `reply_to_id`, `thread_root_id`, `client_id` (max 64, idempotent retry), `mentions[]` (max 50), `attachments[]` (files); 201 |
| PATCH / DELETE | `/conversations/{conversation}/messages/{message}` | `messages.update` / `messages.destroy` | author only (403 otherwise); delete is a soft withdraw |
| GET | `/conversations/{conversation}/messages/{message}/attachments/{attachment}` | `attachments.download` | `mayRead`; message and attachment ownership both verified (404); 410 if withdrawn; always `Content-Disposition: attachment`, `X-Content-Type-Options: nosniff` |
| POST | `/conversations/{conversation}/messages/{message}/report` | `messages.report` | Rate-limited; needs `mayRead`; `reason` max 500; 422 for own message; first report wins; 202 |
| GET | `/reports` | `reports.index` | needs Gate `message-lite.threads.oversee` (403) |
| POST | `/conversations/{conversation}/typing` | `typing` | Rate-limited; needs `mayWrite`; 202 `{broadcast: bool}` |
| POST | `/presence` | `presence.heartbeat` | `{ttl_seconds}` |
| GET | `/conversations/{conversation}/presence` | `presence.show` | `mayRead`; `{online: [...]}` |
| POST | `/broadcasting/auth` | `broadcasting.auth` | 404 unless `broadcast` is on; channel must start `message-lite.conversation.` and pass `ConversationChannel::join` |
| GET / POST / DELETE | `/blocks`, `/blocks/{blockedUserId}` | `blocks.*` | caller's own block list only; unblock is idempotent |
| POST / DELETE | `/device-tokens` | `device-tokens.store` / `.destroy` | `token` (max 255), `platform` in `android`, `ios`, `web`; 201 |

Authorisation model for per-thread routes: `mayRead`/`mayWrite` (your `DecidesParticipation`, plus block check on write). Route-model-bound ids are ULIDs.

## 7. Admin

No Filament pages or resources. Moderation is via the `GET /reports` API and the `message-lite.threads.oversee` permission.

## 8. Database tables

`message_lite_conversations` (`kind`, `name`, `topic`, `subject`, `status`, `context_type`, `context_id`, `last_message_at`), `message_lite_participants` (unique `conversation_id`+`user_id`, `role`, `last_read_at`, `muted_at`), `message_lite_messages` (soft deletes; `thread_root_id`, `reply_count`, `client_id` unique per conversation+sender, report columns `reported_at`, `reported_by_user_id`, `report_reason`), `message_lite_attachments` (`disk`, `path`, `original_name`, `mime_type`, `size_bytes`, `checksum`), `message_lite_mentions`, `message_lite_blocks`, `message_lite_device_tokens` (`token` unique, `failure_count`, `stale_at`). User foreign keys cascade on delete.

## 9. Extending correctly

- Open threads from your plugin with `ConversationService`; add `"requires": {"magna-cms/message-lite": "^1.0"}` to your manifest so Magna boots it first and blocks disabling it.
- Put access rules in a `DecidesParticipation` binding in your own provider (`bind`, not `bindIf`, if you must override a default), never in a controller.
- For a mobile client use a management-scope token and read `may_write` from `conversations.show` before enabling the composer.
- For push through your own transport bind `PushChannel` (and `SendsDataMessages` if you need data pushes); share device registrations by binding `DeviceTokenSource`.

## Rules for agents

- Never add a route that opens a conversation or takes two user ids; threads are opened only from server code.
- Never read `message_lite_messages` or attachments directly for a user-facing feature; go through the services and `mayRead`.
- Never expose attachments by URL or on the public disk; the only download path is the authorised controller.
- Do not allow SVG, HTML or archive types; keep `attachments.mime_allowlist` an explicit list of types.
- Keep `Content-Disposition: attachment` and `nosniff` on downloads.
- Do not add `*` to `cors_origins` or wildcard origins; list exact origins.
- Treat `service_account_path` and device tokens as secrets: never log or document real values.
- Do not give `message-lite.threads.oversee` to ordinary users; it exposes the report queue (message bodies and reasons).
- Keep new routes inside the `magna.api:management` group and throttle any route that creates rows.
- Do not rely on `broadcast` being on: polling `GET .../messages?after=` must keep working.
