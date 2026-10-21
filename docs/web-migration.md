# Inertia → Next.js + Laravel API migration

The source was `foreverlife.pro_redesign`: Laravel 13 with Inertia 3 and React
SSR, plus a JSON API for Flutter under `/api/v1`. It is now split into two
applications:

- `foreverlife`: Next.js. It owns pages, SEO, the sitemap, `robots.txt`, redirects, and the browser session as HttpOnly cookies.
- `api_foreverlife`: Laravel. It is the JSON API under `/api/v1`. It owns auth, authorization, validation, business rules, payments, Telegram, queues and the scheduler.

`foreverlife_mobile` (Flutter) keeps talking to `api_foreverlife` with no
changes.

## Route checklist

Every route of the former app, and where it lives now. In this table, "API"
means `api_foreverlife` under `/api/v1`, and "page" means a Next.js page.

### Website, SEO and legacy URLs

| Former route | Now |
| --- | --- |
| `GET /` | Next `app/route.ts`: redirect to the remembered language (`/ru` by default) |
| `GET /{locale}`, `/{locale}/{page}`, `/{locale}/business`, `/{locale}/blog/{slug}` | Pages; texts in `src/content/site-*.json`; products and programs from API `website/products`, `website/programs` |
| `GET /{locale}/{path}` (not found) | `[locale]/[...rest]` → localized 404 |
| `GET /catalog`, `GET /shop` | Next route handlers: redirect to `/{locale}/catalog` |
| WordPress URLs (`/about`, `/product/*`, `/{locale}/product/*`, `/2025/…`, `/my-account`, …) | `src/proxy.ts` 301 redirects (`lib/site/legacy.ts`) |
| `GET /wp-content/uploads/{path}` | Next route handler (redirects to the moved media in `/website/media`) |
| `GET /sitemap.xml`, `GET /robots.txt` | Next route handlers; sitemap data from API `website/sitemap` |
| `GET /maintenance` | Page; API `maintenance` |

### Shop

| Former route | Now |
| --- | --- |
| `GET /{locale}/catalog`, `/{locale}/catalog/{type}` | Pages; API `catalog`, `catalog/products` |
| `GET /{locale}/products/{slug}` | Page; API `catalog/products/{slug}` |
| `GET /{locale}/programs/{program}`, `/{program}/{variant}` | Pages; API `catalog/programs/…` |
| `GET /{locale}/packages/{slug}` | Page; API `catalog/packages/{slug}` |
| `GET /{locale}/packages/{slug}/upgrade` | Page; API `{locale}/packages/{slug}/upgrade` |
| `GET\|POST /{locale}/cart`, `PATCH /{locale}/cart/{item}` | Page; API `{locale}/cart` (same verbs) |
| `GET\|POST /{locale}/favorites` | Page; API `{locale}/favorites` |
| `GET\|POST /{locale}/checkout`, `GET …/checkout/regions/{region}/districts` | Page; API `{locale}/checkout…`. POST answers `201 {order, confirmationUrl}` |
| `GET /{locale}/orders/{order}/confirmation` | Page; API `{locale}/orders/{order}/confirmation` |
| `GET /{locale}/shopping/intent` | Page that POSTs API `{locale}/shopping/intent` after sign-in |
| `POST /region` | Next `POST /api/region` (cookie `region`, sent to Laravel as `X-Region`) |

### Authentication and workflows

| Former route | Now |
| --- | --- |
| `GET /login` | Page `/login` (form only; see removed endpoints) |
| `POST /login` | API `login` → `{status: 'authenticated', …tokens}` or `{status: 'branch_selection_required'}` |
| `GET\|POST /login/branch` | Page; API `login/branch` |
| `DELETE /logout` | API `POST auth/logout` (the gateway adds the refresh token from its cookie and clears the cookies) |
| `GET /register`, `POST /register`, `/register/edit`, `/register/resend`, `/register/verify`, `GET /register/sponsors` | Page `/register`; API `register*` (state via `X-Flow-Token`) |
| `GET /forgot-password`, `POST`, `DELETE`, `/branch`, `/resend`, `/verify`, `POST /reset-password` | Page `/forgot-password`; API `forgot-password*`, `reset-password` → `{status: 'password_reset'}` |
| `POST /locale` | API `locale` (also stores the account language) |
| `POST /impersonation/leave` | API `impersonation/leave` |

### Partner office

| Former route | Now |
| --- | --- |
| `GET /office` | Page; API `dashboard` |
| `GET /office/balance` | Page; API `balance`, `transactions` |
| `GET /office/balance/recipients`, `POST /office/balance/transfers` | API `balance/recipients`, `balance/transfers` |
| `GET /office/balance/top-ups/quote`, `POST /office/balance/top-ups` | API `balance/top-ups/quote`, `balance/top-ups` (browser goes to `checkout_url`) |
| `GET /api/v1/ledger/transactions` (web session) | API `transactions` (the endpoint Flutter already used) |
| `GET /office/orders`, `/office/orders/{order}` | Pages; API `orders`, `orders/{order}` |
| `GET /office/tree`, `/tree/available`, `/tree/search`, `/tree/subtree`, `POST /tree/placements` | Page; API `tree*` |
| `GET /office/partners`, `/office/partners/data` | Page; API `partners` |
| `GET /office/status` | Page; API `status` |
| `GET /office/settings`, `PATCH /office/settings/password` | Page; API `profile`, `profile/password` |
| `GET /office/notifications`, `/unread-count`, `POST /read-all`, `PATCH /{id}/read` | API `notifications*` |

### Admin panel

Every admin page is a Next page under `/office/admin/*` that reads API
`admin/*`. Every admin endpoint requires `auth` + `admin`.

| Former route | Now |
| --- | --- |
| `GET /office/admin/users`, `PATCH /users/{id}`, `POST\|DELETE /users/{id}/ban`, `POST /users/{id}/impersonate` | API `admin/users…` |
| `products` resource (`index`, `create`, `store`, `edit`, `update`, `destroy`) | Pages `products`, `products/create`, `products/{id}/edit`; API `admin/products` (+ `GET admin/products/{id}`) |
| `categories` resource | Same pattern; API `admin/categories` (+ `GET admin/categories/{id}`) |
| `packages` (`index`, `edit`, `update`), `GET packages/products`, `package-upgrade-rules` | Pages; API `admin/packages…` (+ `GET admin/packages/{id}`), `admin/package-upgrade-rules` |
| `geography`, `regions`, `districts` | Page; API `admin/geography`, `admin/regions`, `admin/districts` |
| `orders`, `orders/{order}` | Pages; API `admin/orders…` |
| `bonuses`, `PATCH bonus-settings` | Page; API `admin/bonuses`, `admin/bonus-settings` |
| `settings/payments`, `settings/maintenance` | Pages; API `admin/settings/…` |

### Unchanged

- `POST /api/payme/merchant` (Payme JSON-RPC)
- `POST /api/telegram/webhook`
- Every `/api/v1/*` route the Flutter app uses: same method, path, payload and response.

## Removed

- **Inertia.** `Inertia::render`, the Inertia middleware, shared props, the SSR bundle and `resources/js`.
- **Session flash flags.**
  - `passwordReset` is now the `?notice=password-reset` presentation state on `/login`.
  - The failed shopping intent is now `?notice=intent-failed` on the cart.
- **Redirect-to-JSON conversion middleware.** Controllers now return explicit JSON.
- **Form-display endpoints:**
  - `GET /login` and `GET /api/v1/login`. They only returned the `passwordReset` flash; Flutter never called them.
  - The admin `create` / `edit` responses. Record reads are now `GET admin/{resource}/{id}`, and the options come from the index endpoints.
- **Web-session routes.** `GET /api/v1/ledger/transactions` was replaced by `transactions`, and `GET /office/partners/data` by `partners`.

Kept, because they are genuine workflow reads:

- `GET register` and `GET forgot-password`: the current step, the masked phone and resend timers.
- `GET login/branch`: the accounts to choose from.
- `GET register/sponsors`.
- `GET checkout/regions/{region}/districts`.

## Compatibility decisions

- **One token authority.** The website uses the same rotating bearer tokens (`MobileTokenService`) as Flutter.
  - Next.js keeps them server-side and gives the browser only HttpOnly cookies.
  - Refresh reuse detection, family revocation, the "remember me" lifetime and `X-Refresh-Request` idempotency apply to both clients.
- **Workflows use the flow session.** Registration, recovery, branch selection and the shopping intent use the Laravel flow session (`X-Flow-Token`), as the mobile app already did.
- **Security guarantees are unchanged.** These all stay in Laravel and are covered by tests:
  - OTP expiry, resend cooldown, attempt limits and one-time consumption;
  - session-fixation protection, because a new token family is issued on every sign-in;
  - invalidation of every token after a password change.
- **Impersonation.** An impersonation is a token family marked with `impersonator_id`. Leaving it issues the administrator a fresh pair.
- **Schema changes are additive only.** The single migration is `2026_10_21_000001_add_impersonator_id_to_mobile_tokens_table` (a nullable column).
- **Locale and region.**
  - The language comes from the URL prefix, then the `locale` cookie, then the account. It reaches Laravel as `X-Locale`.
  - The market comes from the `region` cookie. It reaches Laravel as `X-Region`.
- **Caching.**
  - Every page renders per request (`cacheComponents: false`).
  - API and gateway responses are `private, no-store`.
  - After a mutation the client refreshes the server data with `router.refresh()`.
  - Links do not prefetch, as with Inertia.
- **Client addresses.** Laravel's throttles key on the client address.
  - Next.js forwards the address that its trusted reverse proxy appended to `X-Forwarded-For` (`TRUSTED_PROXY_COUNT`). A client-supplied `X-Forwarded-For` cannot bypass the limits.
  - Laravel trusts only the addresses in `TRUSTED_PROXIES`.
- **Error pages.**
  - A missing record inside the office or admin panel now shows the branded 404 inside the panel, instead of Laravel's plain "404 | Not Found".
  - A non-admin on `/office/admin/*` gets a localized 403 page with no admin navigation, instead of Laravel's plain "403 | Forbidden".

## Verification (2026-10-21)

- **Laravel.** `php artisan test`: 374 tests and 2,328 assertions pass. This includes:
  - the unchanged `MobileApiTest` (the Flutter contract);
  - the new `WebApiContractTest` and `WebsiteApiTest`.
- **Pint.** Passes.
- **Next.js.** `tsc` passes, `next build` passes, and `check:i18n` passes (1,112 keys × 3 locales). ESLint reports 0 errors and 22 warnings, all React Compiler advisories carried over from the original components.
- **Playwright.** 39 of 39 journeys pass on desktop (1440×900) and mobile (Pixel 7):
  - public pages, SEO and language switching;
  - sign-in, branch selection, return paths, sign-out, and HttpOnly cookies that survive reloads;
  - password recovery up to the Telegram step, and the reset confirmation shown once;
  - expired access tokens rotated before render, and revoked sessions;
  - cart, quantities, checkout and confirmation;
  - every office screen;
  - every admin screen, impersonation and maintenance mode;
  - the gateway refusing cross-site writes and token exposure.
- **Visual parity.** Old and new were compared screenshot by screenshot at 1440 px and 390 px. All of these are pixel-identical (0.00 % difference):
  - every public page;
  - every office page (signed in as a partner);
  - every admin page (signed in as an administrator).

  The only differences are the two improved error pages described above.

## Known gaps

- **Telegram OTP and registration.** The Telegram OTP was not exercised end to end in a browser, because no bot was available. Registration has no browser journey. The OTP and registration rules are covered by the Laravel feature tests (`Http/AuthFlowTest`, `MobileApiTest`).
- **Payme.** Not tested against the live checkout. The merchant callback and the top-up are covered by `PaymeTopUpTest`.
- **Flutter.** The Flutter test suite was not run (no Flutter SDK in the build environment). Compatibility rests on two checks:
  - the unchanged `MobileApiTest`;
  - a route comparison showing that every `/api/v1` path the app calls still exists.
- **Caching.** `cacheComponents` is off. Public pages could be cached later with explicit tags.
- **Concurrency tests.** `php artisan test --parallel` fails them in sandboxed environments; run the suite without `--parallel`.
