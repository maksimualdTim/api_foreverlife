# MITI: legacy analysis and migration into Laravel + Next.js

MITI is the Forever Life learning platform. It used to be three separate
pieces of the legacy system; it is now a module of `api_foreverlife`
(Laravel) and `foreverlife` (Next.js), inside the partner cabinet.

## 1. Legacy architecture (what the source code actually does)

| Piece | Role |
| --- | --- |
| `legacy/foreverlife` (Go, gorilla/mux, sqlx, MySQL) | One API process for both markets. Two MySQL databases (`foreverlife_uz`, `foreverlife_kz`); the JWT carries the shard. MITI handlers live in `internal/handlers/{video*,material*,first_steps,news_handler,event_handlers,miti_*,language,translation,admin_translation}.go`. It also runs **two Telegram bots** (long polling) and the broadcast workers. |
| `legacy/foreverlife_miti` (React 19 + Vite) | The Telegram Web App. Phone + password sign-in (the same `/auth/signin` as the cabinet); **no Telegram `initData` authentication** — Telegram is only used for the colour theme. Pages: home, lessons, media, player, materials, first steps, news, profile. Bunny `playerjs` drives progress saving. |
| `legacy/foreverlife-dashboard` (Next.js) | Admin pages for categories, videos (TUS upload with `tus-js-client`), media, materials, first steps, news, events, languages, DB translations, MITI users and broadcasts. Preview images are written to the dashboard's own `public/sys/upfile/{category-previews,video-previews,news}`. |

### Content is mastered in UZ

`migrations/sync_miti_tables_.up.sql` creates a MySQL event that copies languages,
categories, videos, first steps, materials, translations, news and events from
`foreverlife_uz` to `foreverlife_kz` **every hour with the same IDs**. Admins
always edited with `?tenant=uz`. Per-market data is only: `user_video_progress`,
`users.rank_override`, `miti_telegram_users`, `miti_broadcasts`.

### Database (MySQL, MITI part)

| Table | Notes | Local rows (UZ / KZ) |
| --- | --- | --- |
| `languages` | ru (default), uz, kk | 3 / 3 |
| `video_categories` | `section` = `learning` \| `media`, `language_id`, `translation_group_id`, `bunny_collection_id` (one Bunny collection per category), `required_status` (-1..9), `sort_order`, `is_published`, `preview_url` (dashboard path), cached `videos_count`/`total_duration_seconds` | 24 / 24 |
| `videos` | `category_id`, `bunny_video_id` (unique), `translation_group_id`, `status` (`created`/`uploading`/`processing`/`ready`/`failed`), `is_published`, `duration_seconds`, `thumbnail_url` (Bunny CDN), `preview_url`, soft delete | 150 / 150 |
| `user_video_progress` | PK (`user_id`, `video_id`), `watched_seconds`, `completed`, `completed_at` | 3192 / 12 |
| `material_categories` | `language_id`, `translation_group_id`, `required_status` | 2 / 2 |
| `materials` | file in **Bunny Storage** (`storage_path`), mime, size; no language of its own (inherits category) | 2 / 2 |
| `first_steps` | `language_id`, `video_id`, title, description, order, active, soft delete | 0 / 0 |
| `news` | `language_id`, title, HTML `content`, `preview` image, active, soft delete | 0 / 0 |
| `events` | `language_id`, title, `event_type` online/offline, `event_at`, `join_url` | 0 / 0 |
| `translations` | 144 UI strings × ru/uz/kk (namespaces common, home, learning, media, materials, first_steps, events, profile) | 432 / 432 |
| `miti_telegram_users` | subscribers of the **MITI bot** (telegram id, chat id, names, active/blocked). **No link to a user account.** | 853 / 0 |
| `miti_broadcasts`, `miti_broadcast_deliveries` | queued broadcasts with per-recipient delivery state | 0 / 0 |
| `users.rank_override` | MITI access override set by an admin | 1 / 0 |
| `users.id_telegram` | chat id attached by the **auth bot** after contact sharing; not unique (418 MITI subscribers match 1610 accounts) | 7060 / 51 |

### Access rules (source of truth: `video_learning_service.go`, `material_repository.go`)

- Effective status = `users.rank_override` when set, otherwise the partner's
  rank (`user_rank_history.rank`, `LIMIT 1` without `ORDER BY`), -1 when none.
- Access is granted when `effective status >= required_status` of the **category**.
  Videos have no requirement of their own.
- **Video categories that are locked are shown** (`can_access: false`, "opens at
  status X"), including their video titles; playback and progress saving return
  403. **Material categories that are locked are hidden** (filtered in SQL) and
  their downloads return 404.
- Only published categories and published, `ready`, non-deleted videos are visible.
- Playback returns a Bunny embed URL signed with the library token key,
  valid 15 minutes (`sha256(key + videoId + expires)`).
- Progress upsert never decreases: `watched_seconds = GREATEST(...)`,
  `completed` sticks, `completed_at` set once; seconds are capped to the duration.
- A request may address any language version of a video/category: the server
  resolves it to the version in the requested language through the
  translation group and stores progress against the resolved video.
- First Steps playback signs any published `ready` video **without a status check**.
- Status changes apply immediately (the status is read on every request): a
  rank increase opens content, an override can raise or lower access.

### Video lifecycle

1. Admin creates a category → Bunny collection created.
2. Admin creates an upload session → Bunny video created in the category's
   collection + DB row (`status=created`) + TUS credentials
   (`sha256(libraryId + apiKey + expire + videoId)`, 6 h).
3. Browser uploads directly to `https://video.bunnycdn.com/tusupload`.
4. Bunny webhook (`HMAC-SHA256` with the read-only API key) and a periodic
   sync update `status`, `duration_seconds`, `thumbnail_url`.
5. Delete removes the Bunny video, then the row. Category delete requires no
   videos and deletes the Bunny collection.

### Telegram bots

| Bot | Code | Function |
| --- | --- | --- |
| Auth bot (`TELEGRAM_BOT_TOKEN`, `@best_spoty_bot`) | `cmd/web/main.go` `runBotListener` | `/start reg_{uz,kz}_{id}`, `/start recover_{token}`, `/start adminotp_{token}` + contact sharing → OTP delivery; `/ids` debug. **Already reimplemented in Laravel** (`TelegramWebhookController`, `TelegramVerificationService`) with the same token. |
| MITI bot (`MITI_TELEGRAM_BOT_TOKEN`) | `cmd/web/miti_bot.go`, `miti_worker.go` | `/start` only: upserts `miti_telegram_users`. Broadcast worker sends text/photo/video/document to every active subscriber, retries on 429, marks blocked users. |

### Admin authorization

Every MITI admin endpoint requires `admin` **or** `manager`
(`RequireAdminOrManagerClaims`), translations require `admin`.

## 2. Differences from the current platform

| Legacy | Now |
| --- | --- |
| MySQL × 2 markets, shard in JWT | One PostgreSQL; `users.market` |
| `user_rank_history LIMIT 1` | `users.current_rank` (latest awarded rank, maintained by Laravel) |
| Language rows with numeric IDs | Locale codes `ru`, `uz`, `kk` (the platform's locales; no other content language exists in the legacy data) |
| UI strings in the `translations` table | Next.js i18n (`src/i18n/locales/*/miti.json`) |
| Separate Web App with its own sign-in | Pages inside the cabinet, opened in a browser or as a Telegram Mini App |
| Two bots | One bot (the existing Laravel bot) |
| Admin via a separate dashboard | `/office/admin/miti/*` in the existing admin panel |

## 3. Decisions and documented ambiguities

1. **Effective rank** = `users.miti_rank_override ?? users.current_rank ?? -1`.
   The legacy `LIMIT 1` read an arbitrary history row; the current platform's
   `current_rank` is used instead. The override applies to **materials too**
   (legacy forgot it there; videos and materials share one rule now).
2. **Locked video categories are shown as locked, locked material categories
   are hidden** — exactly as in the legacy code.
3. **First Steps are open to every signed-in partner** (legacy behaviour).
   Progress of a First Steps video can be saved even if its category is locked,
   because the playback was authorized (legacy rejected it — a bug).
4. The content of `foreverlife_kz` is a copy of UZ; the importer reads content
   from UZ and verifies that KZ has the same IDs. Progress, overrides and
   subscribers are imported from both markets.
5. The admin "create language" and DB-translation endpoints are not ported.
   Content languages are the platform locales (`MITI_CONTENT_LANGUAGES`).
6. The unified bot is the **existing Laravel bot** (it is the legacy auth bot:
   same token). The MITI bot's 853 subscribers cannot be transferred: they are
   imported as subscribers; the broadcast worker deactivates those who never
   started the unified bot (Telegram 403), and `miti:announce-bot-migration`
   can send them a one-time message *through the old bot* pointing to the new one.
7. Telegram identities are linked to accounts only through a verified flow:
   the existing registration/recovery contact check, or a password sign-in
   performed inside the Mini App (Telegram identity proven by `initData`).
   Legacy `users.id_telegram` values are **not** imported by default
   (`--link-telegram` imports only unambiguous ones).
8. Signed Bunny URLs cannot be bound to an account; their lifetime
   (`MITI_PLAYBACK_TTL_MINUTES`, default 15) bounds sharing. Embed token
   authentication must stay enabled on the Bunny library.

## 4. What was built

### Database (`2026_10_24_000001_create_miti_tables`, additive only)

| Table | Purpose |
| --- | --- |
| `users.miti_rank_override` | Admin override of the MITI access rank (-1..9, nullable) |
| `miti_video_categories` | `section` learning/media, `language`, `translation_group` (uuid), `required_rank`, order, published, `bunny_collection_id`, `preview_path` |
| `miti_videos` | `category_id`, `translation_group`, `bunny_video_id`, status, duration, thumbnail, preview, soft delete |
| `miti_video_progress` | unique (`user_id`, `video_id`); `watched_seconds`, `completed`, `completed_at`, `last_played_at` |
| `miti_material_categories`, `miti_materials` | files on `disk` (`bunny` = the legacy Bunny Storage zone) + `storage_path` |
| `miti_first_steps`, `miti_news`, `miti_events` | per `language`; news HTML is sanitized |
| `telegram_subscribers` | everyone who started the unified bot (`source` bot / legacy_miti), optional `user_id` |
| `miti_broadcasts`, `miti_broadcast_deliveries` | queued broadcasts and per-chat delivery state |
| `miti_import_runs` | audit record of each importer run |

Every imported table keeps `legacy_id` (unique) for idempotent re-runs.

### API (`/api/v1`, Laravel)

Partner (`auth` + `office-available`), content language in `?lang=` (default: the request language):

| Method and path | Notes |
| --- | --- |
| `GET miti/overview` | rank, First Steps progress, continue watching, 3 events, 3 news |
| `GET miti/{learning\|media}/categories`, `GET …/categories/{id}` | locked categories included with `can_access: false`; any language version id resolves |
| `POST miti/videos/{id}/playback` | rank check, signed Bunny URL (15 min) |
| `PUT miti/videos/{id}/progress` | `{watched_seconds, completed}`; only grows |
| `GET miti/first-steps`, `POST miti/first-steps/{id}/playback` | open to all partners |
| `GET miti/material-categories`, `GET …/{id}`, `GET miti/materials/{id}/download` | locked categories hidden; file streamed by the API |
| `GET miti/news`, `GET miti/news/{id}`, `GET miti/events` | per language; events from now |
| `POST auth/telegram` | Mini App sign-in with `init_data` → token pair, `{status: link_required}` or 403 |
| `POST telegram/link` | links the verified Telegram user to the signed-in account (refused during impersonation) |

Admin (`auth` + gate `manage-miti` = admin or manager), prefix `admin/miti`:
`{section}/categories` (CRUD, `POST …/{id}/translations`, `DELETE …/{id}/translations`),
`{section}/videos` (list/filter, `upload-session`, update, `sync`, delete, translations),
`material-categories` (CRUD + translations), `materials` (multipart upload/replace, delete, download),
`first-steps` (+ `video-options`), `news`, `events`, `users` (+ `PATCH users/{id}/rank-override`),
`subscribers`, `broadcasts`. Updates with files use `POST` (multipart).

Integrations: `POST /api/bunny/stream-webhook` (HMAC), `POST /api/telegram/webhook` (now also
`my_chat_member`). Schedule: `miti:sync-videos` every 10 minutes.

Not ported on purpose: `POST /admin/languages`, `GET/POST/DELETE /admin/translations`,
`GET /api/translations` — UI strings are now in `foreverlife/src/i18n/locales/*/miti.json`
(the 144 legacy strings × 3 languages were re-used for wording), and content languages are
`MITI_CONTENT_LANGUAGES`. The legacy `translations` table is not imported and can be dropped
together with the legacy database.

### Next.js

- Partner pages: `/office/miti` (home), `/office/miti/first-steps`, `/office/miti/{learning|media}`,
  `/office/miti/{section}/{category}`, `/office/miti/{section}/{category}/videos/{video}` (Bunny
  player with resume and progress saving every ~15 s / pause / end / close),
  `/office/miti/materials[/{category}]`, `/office/miti/news[/{id}]`, `/office/miti/events`.
  «Обучение MITI» is in the cabinet sidebar and mobile menu. The language switch of the cabinet
  switches the content language.
- Admin pages: `/office/admin/miti/{learning|media}` (categories), `/office/admin/miti/{section}/videos`
  (direct TUS upload to Bunny, no extra dependency), `materials`, `first-steps`, `news`, `events`,
  `users` (access/overrides), `broadcasts`, `subscribers`. Managers see only the MITI section.
- Telegram Mini App: `/tg` is the entry. It sets the `fl_tg` cookie; in this mode website pages
  redirect to `/office` (the shop stays: it is part of the cabinet), website links and footer are
  hidden, Telegram's Back Button follows history, safe areas are applied, and credential cookies
  become `SameSite=None; Secure; Partitioned` so Telegram Web's iframe works.
  Sign-in: linked Telegram → straight in; otherwise the sign-in form once (with a notice), then the
  link is made from the verified `initData`; an existing session gets an explicit «Привязать
  Telegram?» prompt. Explicit sign-out is respected until the next launch.

### Unified bot

The Laravel bot (the legacy auth bot, same token) now also: records subscribers on `/start`,
answers `/start`, `/cabinet`, `/app`, `/miti` with a «Открыть кабинет» Mini App button,
deactivates subscribers who block it (`my_chat_member`), and sends MITI broadcasts
(`DeliverMitiBroadcast`: batches of 25 per second, honours 429 `retry_after`, marks 403/«chat not
found» as blocked, retries other errors up to 5 times, re-uses the uploaded `file_id`).
The MITI bot is retired.

## 5. Legacy import

```
php artisan miti:import-legacy --dry-run --assets-base-url=https://<legacy-dashboard-host>
php artisan miti:import-legacy --assets-base-url=https://<legacy-dashboard-host> --check-files
```

Options: `--only=content,assets,progress,overrides,subscribers,broadcasts,telegram-links`,
`--update-existing` (overwrite earlier imported rows; default only adds what is missing),
`--link-telegram` (opt-in, see §3.7), `--assets-path=<dashboard public dir>`, `--check-files`
(HEAD every material in Bunny Storage). Each run writes `storage/logs/miti-import-*.log` and a
`miti_import_runs` row with the full report and a verification block (source vs target counts,
translation groups, progress orphans). Requires `legacy_user_mappings` from `legacy:import`.

Local result (2026-10-24, against the local copies of `foreverlife_uz`/`foreverlife_kz`):
24 categories, 150 videos (incl. soft-deleted), 2 material categories, 2 materials,
3 192 + 12 progress rows (0 unmapped users, 0 orphans), 1 override, 853 subscribers;
KZ content identical to UZ (0 drift); 93 video translation groups preserved. A second run
added nothing. Previews: 0 of 156 found in the local dashboard copy — run with
`--assets-base-url` (or `--only=assets` later) where the legacy dashboard files are reachable;
videos fall back to Bunny thumbnails meanwhile. `--link-telegram` would link 5 139
unambiguous ids and skip 239 shared ones.

## 6. Production cutover (not executed)

1. Deploy Laravel and Next.js; `php artisan migrate` (additive).
2. Set the env vars (`.env.example`, «MITI» and «Telegram Mini App» blocks) with the Bunny values
   of the legacy Go `.env`; keep embed token authentication on in the Bunny library.
3. In Bunny Stream → library → webhook URL: `https://<api>/api/bunny/stream-webhook`.
4. Freeze MITI edits in the legacy dashboard, then run the importer (dry run first, read the log).
5. `php artisan telegram:webhook:set` (adds `my_chat_member`), then
   `php artisan telegram:configure-mini-app https://<site>/tg`; in BotFather set the Mini App /
   main app URL to the same `/tg` URL.
6. Stop the Go MITI bot listener and broadcast workers.
7. Optionally `php artisan miti:announce-bot-migration --dry-run`, then without `--dry-run`
   (sends through the old MITI bot token in `MITI_LEGACY_BOT_TOKEN`).
8. Point the old MITI Web App URL to `https://<site>/tg`.

## 7. Verification and known gaps

- Laravel: new suites `MitiLearningTest`, `MitiAdminTest`, `MitiTelegramTest`,
  `MitiLegacyImportTest` (access rules incl. direct-API bypass, override both ways, language
  resolution, progress monotonicity, materials hiding/streaming, TUS/embed signatures, webhook
  HMAC, translation linking rules, initData forgery/expiry, linking conflicts and impersonation,
  broadcasts with blocked users and file re-use, importer idempotency/dry run/opt-in links).
  Two existing tests were updated for intended changes (`telegram/link` now exists for verified
  initData; the webhook subscribes to `my_chat_member`).
- Browser (local, real imported data): partner pages, locked category and 403 on direct playback,
  language resolution, admin pages as a manager, event creation, Mini App sign-in/link flow with a
  locally signed initData, website unaffected outside Telegram.
- Not verified: real video playback and uploads (no Bunny keys locally), a real Telegram client,
  production preview assets, and `next build` (the running dev server uses `.next`).
