# ForeverLife API (Laravel)

This is the backend of ForeverLife. Two clients use it:

- the Next.js website (`foreverlife`)
- the Flutter app (`foreverlife_mobile`)

It owns:

- authentication and authorization
- validation and all business rules (MLM tree, bonuses, ledger, commerce)
- Payme payments
- Telegram OTP and notifications
- queues and the scheduler

It renders no pages. Every endpoint returns JSON under the versioned prefix
`/api/v1`. The two exceptions are the Payme merchant callback and the
Telegram webhook.

- Laravel 13, PHP 8.4, PostgreSQL, Redis (cache, queues, sessions), Horizon
- Pest / PHPUnit feature suite in `tests/`
- Migration notes: `docs/web-migration.md`

## Setup

```bash
cp .env.example .env
composer install
php artisan key:generate
php artisan migrate
php artisan storage:link
php artisan serve --port=8000
```

These settings in `.env` matter for the split:

| Variable | Purpose |
| --- | --- |
| `FRONTEND_URL` | Origin of the Next.js website. Links that leave the API point here: the Payme return page and Telegram messages. |
| `TRUSTED_PROXIES` | Addresses whose `X-Forwarded-For` is trusted. Include the Next.js server and any reverse proxy in front of Laravel. Rate limits (sign-in, OTP, transfers, checkout) are keyed by the resolved client address. |
| `HASH_DRIVER=argon2id` | Existing password hashes are Argon2id. |
| `REDIS_*`, `QUEUE_CONNECTION=redis`, `CACHE_STORE=redis` | Queues, cache and the workflow (flow-token) sessions. |
| `PAYME_*` | Payme merchant credentials and checkout URL. |
| `TELEGRAM_*` | Bot token, username, webhook secret and the transfers chat. |

Background processes in production:

```bash
php artisan horizon          # queue workers
php artisan schedule:work    # or cron: * * * * * php artisan schedule:run
```

The scheduler runs:

- `outbox:process` every minute;
- `bonuses:settle-period` monthly, on the 8th at 00:00 Asia/Tashkent.

Telegram webhook commands:

- `php artisan telegram:webhook:set [url]` registers the webhook.
- `php artisan telegram:webhook:unset` removes it.

## API overview

| Area | Endpoints (`/api/v1`) | Notes |
| --- | --- | --- |
| Auth | `login`, `login/branch`, `auth/refresh`, `auth/logout`, `auth/me`, `session`, `locale` | Bearer access tokens with rotating refresh tokens (`MobileTokenService`), shared by web and Flutter |
| Workflows | `register*`, `forgot-password*`, `reset-password` | State lives in the flow session addressed by `X-Flow-Token` |
| Office | `dashboard`, `balance*`, `transactions`, `orders*`, `tree*`, `partners`, `status`, `notifications*`, `profile*`, `impersonation/leave` | `auth` |
| Shop | `catalog*` (public), `{locale}/cart`, `favorites`, `checkout*`, `orders/{order}/confirmation`, `packages/{slug}/upgrade`, `shopping/intent` | Prices depend on the region (`X-Region`) |
| Website | `website/products`, `website/programs`, `website/sitemap`, `maintenance` | Public data for the Next.js pages, SEO and sitemap |
| Admin | `admin/*` | `auth` + `admin` role |

Request context headers:

| Header | Meaning |
| --- | --- |
| `Authorization: Bearer …` | Access token |
| `X-Flow-Token` | Registration, recovery or branch-selection workflow |
| `X-Locale` | Language of messages |
| `X-Region` | Shopping market |
| `X-Refresh-Request` | Idempotency key for concurrent refreshes |

Errors use standard status codes:

| Status | Meaning |
| --- | --- |
| 401 | Not signed in or expired |
| 403 | Not allowed |
| 404 | Not found |
| 409 `already_authenticated` | Signed-in user called a guest-only workflow |
| 422 | Validation (`{message, errors}`) |
| 429 | Throttled |
| 503 `office_maintenance` | Office is under maintenance |

## Tests

```bash
php artisan test        # run without --parallel: the concurrency tests fork their own workers
vendor/bin/pint --test
```

The tests use the `foreverlife_test` database (`phpunit.xml`).

The website's browser suite uses separate fixtures:

- Seeder: `php artisan db:seed --class=BrowserAcceptanceSeeder`.
- It runs only with `APP_ENV=testing` on the `foreverlife_mobile_test` database.
- See the Next.js README for the full procedure.
