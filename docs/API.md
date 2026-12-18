# HalalBizs REST API: Integration Guide

> Generated from code at 4be1f88 on 2026-12-09.
> Source of truth: `routes/api.php`, `bootstrap/app.php`, `app/Http/Controllers/Api/**`, `app/Http/Resources/**`, `app/Http/Api/ApiResponse.php`, `app/Providers/AppServiceProvider.php`.
> Where a behaviour could not be confirmed from code it is marked **UNVERIFIED** with the reason.

## Contents

1. [Overview](#1-overview)
2. [Authentication](#2-authentication)
3. [Rate limits](#3-rate-limits)
4. [Errors](#4-errors)
5. [Pagination, filtering, sorting](#5-pagination-filtering-sorting)
6. [Endpoint reference](#6-endpoint-reference)
7. [Payment flow for apps](#7-payment-flow-for-apps)
8. [Order and sub-order statuses](#8-order-and-sub-order-statuses)
9. [Outbound webhooks](#9-outbound-webhooks)
10. [Quick start](#10-quick-start)
11. [Route index](#11-route-index)
12. [Partner: Muslim Hub](#12-partner-muslim-hub)

---

## 1. Overview

The HalalBizs API is the JSON API behind the HalalBizs mobile app (a Flutter app for iOS and Android: buyer tabs plus a seller centre). It serves the public catalog (products, categories, stores, halal certificates, content pages), the signed-in buyer's account (cart, checkout, orders, returns, reviews, wishlist, coins, notifications, chat) and the seller centre (orders, products, earnings, store settings, reviews). It is the same marketplace data and the same business services as the website; there is no separate data path.

**Base URL.** `https://halalbizs.com/api/v1`

The `/api` prefix comes from the framework's API routing (`bootstrap/app.php` registers `routes/api.php` as the API file); the `/v1` prefix comes from `routes/api.php`. The mobile app's own README names `https://halalbizs.com/api/v1` as the production root and requires `https` in release builds. A preview or test environment has a different host but the same `/api/v1` path.

All paths in this guide are relative to the base URL. `GET /products` means `GET https://halalbizs.com/api/v1/products`.

**Versioning.** There is one version, `v1`. There is no version negotiation header. No deprecation policy is stated in the code. Treat new fields in responses as additive: ignore fields you do not know.

**Content type.**

- Send `Accept: application/json` on every request. Every `api/*` request is rendered as JSON (`shouldRenderJsonWhen` in `bootstrap/app.php`), so errors are JSON even without the header, but send it anyway.
- Send request bodies as JSON (`Content-Type: application/json`), except the endpoints marked **multipart** (file uploads), which take `multipart/form-data`.
- Responses are `application/json`.

**Money.** Every amount is an **integer in sen** (1 MYR = 100 sen), in the base currency (MYR; the base currency is the `general.base_currency` setting, seeded as `MYR`). Field names end in `_sen`. Loyalty coins are plain counts, not money, and carry no `_sen` suffix. The API never returns formatted currency strings or converted amounts.

**Locale.** Send `Accept-Language` (for example `ms` or `en-MY`). The middleware (`ApiLocale`) takes the first tag, drops the region and quality (`ms-MY;q=0.9` becomes `ms`) and uses it if it is one of the enabled locales. Otherwise the admin default locale is used. Enabled locales are returned by `GET /config` (`locales`); the seeded defaults are `en` and `ms`, and `vi` is a supported content locale that an admin may enable. Translatable fields (product name and description, category name, page and help text, banner text) come back in the chosen locale. Buyer-facing error messages are also translated.

**Display currency.** Send `X-Display-Currency: <code>` (one of `currencies` from `GET /config`; the seeded list is `MYR, USD, SGD, IDR`, and an admin may add `VND`). An unknown value falls back to the base currency. In the code this header is only read by checkout, which records it as the order's `display_currency`. Response amounts stay in MYR sen regardless. Do not convert amounts yourself and show them as charged amounts.

**Timestamps and dates.**

- Date-times are ISO 8601 strings from `toIso8601String()` (for example `2026-12-09T08:30:00+00:00`). The application timezone and storage are UTC (`config/app.php`: `timezone` = `UTC`). Convert to Malaysia time (`Asia/Kuala_Lumpur`, the site's `display_timezone`) for display.
- Plain dates (`valid_from`, `valid_to`, `halal_packed_on`, certificate event dates) are `YYYY-MM-DD`. Day counts such as `days_remaining` are computed by the server on the Malaysia calendar day, so the phone's clock never decides them.

**Response envelope.** Almost every endpoint answers with the mobile envelope from `App\Http\Api\ApiResponse`:

```json
{ "ok": true,  "data": { }, "meta": { } }
{ "ok": false, "error": { "code": "validation_failed", "message": "…", "fields": { "email": ["…"] } } }
```

`meta` appears only on paginated lists (and a few extras, see section 5). `error.fields` appears only on validation failures.

**Exception: the catalog product endpoints use Laravel's bare resource shape, not the envelope, on success.** `GET /products`, `GET /products/{product}`, `GET /products/{product}/related`, `GET /recommended` and `GET /search` answer `{"data": …}` (plus `links` and `meta` on the paginated two) with **no `ok` key**; `GET /categories` answers `{"data": [...]}`, also with no `ok`. Errors from these endpoints still use the `{"ok": false, "error": …}` envelope. A client should treat a 2xx as success and read `data`, and only rely on `ok` for errors. Details are in section 5 and on each endpoint.

**CORS.** Browsers may call the API cross-origin only from `https://halalbizs.com` by default (`config/cors.php`; deployments can add origins with the `CORS_ALLOWED_ORIGINS` environment setting). Native apps send no `Origin` header, so CORS does not apply to them.

**Request size.** The mobile endpoints set no custom body cap. Uploads have per-file limits listed on each endpoint. The web server's `post_max_size` still applies. **UNVERIFIED:** the production `post_max_size`/upload limits are server configuration, not in the repository.

**What is not in this API.** There are no endpoints for: affiliate programme, subscriptions, vouchers (vouchers are applied inside checkout, see `POST /checkout/quote`), group buys, flash-sale ordering (flash prices arrive inside product data and checkout), or admin functions. There is no password-reset completion endpoint and no email-verification-confirm endpoint (both finish on the website through emailed links, see section 2).

---

## 2. Authentication

### 2.1 Tokens

The API uses **Laravel Sanctum personal access tokens** sent as bearer tokens.

```
Authorization: Bearer <your-token>
```

- A token is issued by `POST /auth/register`, `POST /auth/login` (when no second factor is required), `POST /auth/two-factor`, and `PUT /me/password` (a fresh token replaces the revoked ones).
- The response carries the plain token once: `{"data": {"token": "<id>|<secret>", "user": { … }}}`. It cannot be read again. Store it in secure storage.
- The token's name is the `device_name` you send (max 100 characters). Use something that helps a user recognise the install.
- **Abilities.** Tokens from register, login and two-factor are created with Sanctum's default ability `*`; what such a user may do is decided by role (see 2.5). The one exception is the Muslim Hub partner token (section 12): name `muslim-hub`, abilities `["buyer"]`. A token without `*` is buyer-only whatever the account's roles: every `/seller/*` route answers 403 `buyer_token`, `?preview=1` is ignored, and `POST /me/web-sign-in-link` allows only `support` and `invoice`, and nothing for an account with the seller role (403 `buyer_token`).
- **Lifetime.** Tokens expire after `SANCTUM_EXPIRATION` minutes; the code default is `60 * 24 * 60` = 86 400 minutes = **60 days** (`config/sanctum.php`). The deployed value is an environment setting. **UNVERIFIED:** the production value of `SANCTUM_EXPIRATION`. There is **no refresh endpoint**: when a call returns 401 `unauthenticated`, discard the token and sign in again.
- **Logout** (`POST /auth/logout`) deletes only the current token. Other devices stay signed in.
- **Suspended accounts.** A suspended user's tokens stop working at once (the request gets 401 and the token is deleted), and login is refused with a validation error on `email`.
- **Password change** (`PUT /me/password`) deletes **every** token of the user, including the one used, and **every registered push device token**. The response contains a fresh token for the calling device. After this the app must call `POST /devices` again to re-register for push.
- **Account deletion** (`DELETE /me`) revokes all tokens and push tokens as part of the deletion.

### 2.2 Register

`POST /auth/register` creates a buyer account and signs the device in (201 with `token` and `user`). It fires the standard email-verification mail. See the endpoint reference for fields.

### 2.3 Login and the second factor (step by step)

1. `POST /auth/login` with `email`, `password`, `device_name`.
2. If the credentials are wrong: 422 `validation_failed` with `fields.email`. If the account is suspended: 422 with `fields.email` ("Your account has been suspended.").
3. If the account needs no further check: **200** with `{"token", "user"}`. Done.
4. If a second factor is required, the answer is **202 Accepted** with:
   ```json
   { "ok": true, "data": { "two_factor": { "challenge": "3f1c0c8e-7d6a-4f4e-9d6e-2a5b8c1d9e01", "method": "email" } } }
   ```
   `method` is `email` (a code was just emailed; it is valid for 10 minutes) or `totp` (the user has an authenticator app). A second factor is required when:
   - the user enabled two-factor authentication on their account, or
   - the user is a **superadmin, admin or seller** with no two-factor set up, who signs in from a **new device** (a device the account has not been seen on; the very first device never asks). The challenge is then always an emailed code.
5. `POST /auth/two-factor` with `challenge` (the UUID), `code`, `device_name`. On success: **200** with `{"token", "user"}`.
6. Challenge rules: it lives **10 minutes**; **5 wrong codes** end it (then log in again); it works **once**. A wrong code is 422 `validation_failed` with `fields.code`; an expired, used up or unknown challenge is 422 with `fields.challenge`. TOTP codes cannot be reused within about two minutes.
7. There is no separate "resend code" endpoint. Calling `POST /auth/login` again with correct credentials starts a new challenge and, for the `email` method, mails a new code (subject to the login rate limits).

Both `POST /auth/login` and `POST /auth/two-factor` are public (no bearer token needed).

### 2.4 Email verification and password reset

- **Email verification.** Registration sends a verification email. The link in that email is a signed website URL (the `verification.verify` web route); the user opens it in a browser. The API has no endpoint that verifies by code. Read `email_verified` from `GET /me` (or the `user` object) to learn the state. `POST /auth/verification/resend` re-sends the mail (5 per hour per user). **Unverified accounts can browse, use the cart, and so on, but `POST /checkout/quote`, `POST /checkout/place` and every `/seller/*` endpoint answer 403 `email_unverified`.**
- **Password reset.** `POST /auth/forgot-password` emails a reset link. The link points to the website's reset page (`/reset-password/{token}`, a web route); the new password is chosen there. There is no API endpoint that completes a reset. The endpoint answers identically whether or not the account exists.
- **Password rules** (register, change password): at least 8 characters, and, while the admin setting `security.breached_password_check` is on (default on), not found in known breach lists (k-anonymity check; it fails open if the checking service is unreachable). Registration additionally requires the confirmation field `password_confirmation`.

### 2.5 Which routes need what

| Class | Meaning | Routes |
|---|---|---|
| Public | No token. Rate limited per IP. | Catalog and content reads (products, categories, search, certificates, home, pages, help, live, stores, config) and `POST /auth/register`, `/auth/login`, `/auth/two-factor`, `/auth/forgot-password` |
| Optional token | Public, but a valid bearer token personalises the answer. | `GET /recommended`, `GET /stores/{store}` (`is_following`) |
| Signed in | Valid bearer token of a non-suspended user. | Everything else outside `/seller` |
| Signed in + verified email | Also `email_verified` is true, else 403 `email_unverified`. | `POST /checkout/quote`, `POST /checkout/place` |
| Seller | Verified email **and** the `seller` role **and** an approved store. | Every `/seller/*` route |

Seller refusals (403 envelopes, from `SellerApi`):

- `store_suspended`: the user's store is suspended.
- `seller_required`: the user has no approved store or lacks the seller role.
- `email_unverified`: email not verified (checked first).

`GET /me` returns the user's `roles` and a `store` summary (`id`, `slug`, `name`, `status`) so the app knows whether to show the seller centre. Seller endpoints only ever see the caller's own store; another store's record id answers 404, never 403.

**Staff preview.** A signed-in staff user who may manage content can add `?preview=1` to content endpoints to read drafts (`can_preview_content` in the user object). For everyone else the parameter is ignored. Preview responses are marked `Cache-Control: no-store, private`.

---

## 3. Rate limits

Limits are Laravel named rate limiters. Counters are per limiter and key, so web-site and API failures do not add up. Over the limit the server answers **429** with the `throttled` envelope (below) and Laravel's standard headers (`Retry-After`, `X-RateLimit-Limit`, `X-RateLimit-Remaining`, `X-RateLimit-Reset`). Back off for `Retry-After` seconds.

IPv6 clients are bucketed by their /64 prefix. The client address used is the connecting address (the app trusts forwarded headers only from loopback).

| Limiter | Limit | Key | Routes |
|---|---|---|---|
| `api` | 60 per minute | client IP | Every public read, `GET /config`, `POST /auth/two-factor`, `POST /auth/forgot-password`, and every signed-in route (including `/seller/*`). One shared bucket per IP, so all calls from one address share the 60 a minute. `POST /auth/login` and `POST /auth/register` do **not** use it. |
| `api-login` | 4 buckets, all must pass: 5 per minute per email; 20 per hour per email; 5 per minute per (email, IP); 20 per hour per IP | email (lower-cased) and IP | `POST /auth/login`. Counts every attempt, successful ones too. |
| `api-register` | 5 per hour | IP | `POST /auth/register` |
| `api-forgot` | 5 per hour | (email, IP) | `POST /auth/forgot-password` (also under `api`) |
| `api-checkout` | 5 per hour | user id | `POST /checkout/place` |
| `api-review` | 3 per minute | user id | `POST /orders/{subOrder}/review` |
| `api-chat` | 30 per minute | user id | `POST /conversations/{conversation}/messages` |
| `throttle:5,60` (unnamed) | 5 per hour | user id | `POST /auth/verification/resend` |
| `throttle:5,1,sensitive` | 5 per minute | user id (one counter shared by the three routes) | `PUT /me/password`, `DELETE /me`, `POST /me/web-sign-in-link` |
| `throttle:30,1,follow` | 30 per minute | user id (one counter shared by both routes) | `POST /stores/{store}/follow`, `DELETE /stores/{store}/follow` |
| manual (`ask-question`) | 3 per minute | user id | `POST /products/{product}/questions`. Answers 429 with code `too_many_attempts` (message says how many seconds), without `Retry-After` headers. |

Shared counters for `sensitive` and `follow` follow Laravel's behaviour for a string prefix on the throttle middleware; they were not exercised against a running server for this guide.

The `ipay88-callback` limiter exists for the gateway's server-to-server calls and the buyer's return page. It is not an app endpoint and is described only in section 7.

**429 shape**

```json
{
  "ok": false,
  "error": { "code": "throttled", "message": "Too many requests. Try again shortly." }
}
```

with headers such as `Retry-After: 37`.

---

## 4. Errors

Every failure of a `/api/*` request is returned as the envelope, whatever the cause (`bootstrap/app.php` routes all exceptions through `ApiResponse::fromThrowable`):

```json
{ "ok": false, "error": { "code": "<machine code>", "message": "<human message, localised>", "fields": { "<field>": ["<message>"] } } }
```

`fields` is present only for validation-style errors. Branch on `error.code` (stable) and the HTTP status, never on `message` text (it is localised and may change).

### 4.1 Validation (422)

```json
{
  "ok": false,
  "error": {
    "code": "validation_failed",
    "message": "The email field is required.",
    "fields": { "email": ["The email field is required."], "password": ["The password field is required."] }
  }
}
```

`message` is Laravel's first validation message (with "(and N more errors)" when there are several). `fields` maps each input name to a list of messages. Nested inputs use dot notation (`items.0.rating`). A few business refusals also use `validation_failed` **without** `fields` (for example a sold-out item when adding to cart, a review on a non-completed order, an ineligible return photo).

### 4.2 Standard statuses

| HTTP | `code` | When |
|---|---|---|
| 401 | `unauthenticated` | Missing, invalid, expired or revoked token; suspended account. |
| 403 | `forbidden` | Not allowed (for example admin account asking for a web sign-in link). Also any other 403 raised by the framework. |
| 404 | `not_found` | Unknown path, unknown or unpublished record, or a record that belongs to someone else. The message is always "Not found." |
| 405, 413 and other HTTP errors | `http_error` | Wrong method, oversize body, and so on. `message` is the framework's text, status as given. |
| 409 | see 4.3 | A state conflict. |
| 422 | `validation_failed` | Input rejected, or a buyer-safe business refusal. |
| 429 | `throttled` or `too_many_attempts` | Rate limit (section 3). |
| 500 | `server_error` | Unexpected failure. The message is generic ("Something went wrong on our side."). |

### 4.3 Custom error codes

| Code | HTTP | Meaning | Raised by |
|---|---|---|---|
| `validation_failed` | 422 | Input invalid, or a buyer-safe refusal from the cart, return or review services (no `fields`). | everywhere |
| `unauthenticated` | 401 | Not signed in. | all signed-in routes |
| `forbidden` | 403 | Not permitted. | `POST /me/web-sign-in-link`; framework 403s |
| `not_found` | 404 | See above. | everywhere |
| `throttled` | 429 | Rate limit hit. | all throttled routes |
| `too_many_attempts` | 429 | Product question limit (3 per minute). | `POST /products/{product}/questions` |
| `purchasing_disabled` | 409 | The marketplace has switched buying off. | cart/checkout services |
| `checkout_failed` | 409 | Checkout refused (stock, store on holiday, empty selection, COD limit or open-COD cap, voucher or coin problem, total not above zero, and so on). On `POST /checkout/place`, when selected lines cannot be bought, `fields` is keyed by **variant id** with the reason. | `POST /checkout/place`, `/checkout/quote` |
| `email_unverified` | 403 | Verify the email first. | checkout, all `/seller/*` |
| `store_suspended` | 403 | The seller's store is suspended. | all `/seller/*` |
| `seller_required` | 403 | An approved seller account is required. | all `/seller/*` |
| `account_deletion_blocked` | 409 | Account cannot be deleted yet (last superadmin, open shop orders including the return window, non-zero store ledger balance, buyer orders in progress). `message` says which. | `DELETE /me` |
| `address_is_default` | 409 | Set another address as default before deleting the default one. | `DELETE /addresses/{address}` |
| `own_store` | 403 | You cannot follow your own shop. | `POST /stores/{store}/follow` |
| `already_checked_in` | 409 | Daily coin check-in already done today (or check-in unavailable). | `POST /coins/check-in` |
| `invalid_transition` | 409 | The order (or seller product) state does not allow this action now. Buyer: cancel, confirm received. Seller: pack, ship, delivered, return actions, product update/publish/delist/relist (message carries the specific reason). | order and seller product actions |
| `return_not_allowed` | 409 | The sub-order is not eligible for a return (wrong status, window closed, or a request already exists). | `POST /orders/{subOrder}/return` |
| `halal_blocked` | 409 | The halal publish policy refuses to make the product live (message gives the reason). | seller publish / relist / update |
| `payout_rejected` | 409 | Payout refused: below minimum, more than available, or a payout already in progress. | `POST /seller/payouts` |
| `reply_locked` | 409 | A review reply can no longer be edited (locks 24 hours after posting). | `POST /seller/reviews/{review}/reply` |
| `http_error` | varies | Other HTTP errors. | framework |
| `server_error` | 500 | Unexpected. | framework |

---

## 5. Pagination, filtering, sorting

### 5.1 Pagination: three styles

Use the `page` query parameter (1-based). **The page size is fixed per endpoint; there is no `per_page` parameter.** A page past the end returns an empty list.

**A. Envelope pagination** (most lists). `data` is the list and `meta` is:

```json
"meta": { "page": 1, "per_page": 10, "total": 37, "last_page": 4 }
```

Some endpoints add extra keys to `meta`: `bucket` (orders list), `unread` (notifications), `conversation` (a thread). Page sizes:

| Endpoint | Page size |
|---|---|
| `GET /orders` | 10 |
| `GET /products/{product}/reviews`, `GET /products/{product}/questions` | 10 |
| `GET /me/followed-stores`, `GET /notifications`, `GET /coins` (ledger) | 20 |
| `GET /conversations/{conversation}` (messages, newest first) | 30 |
| `GET /stores/{store}/products` | 24 |
| `GET /seller/orders` | 15 |
| `GET /seller/products`, `GET /seller/earnings` (ledger) | 20 |
| `GET /seller/reviews` | 10 |

**B. Laravel resource pagination** (catalog products and search only: `GET /products`, `GET /search`; 24 per page). No `ok` key:

```json
{
  "data": [ { "id": 1201, "slug": "…" } ],
  "links": { "first": "https://halalbizs.com/api/v1/products?page=1", "last": "…?page=5", "prev": null, "next": "…?page=2" },
  "meta": { "current_page": 1, "from": 1, "last_page": 5, "links": [ ], "path": "https://halalbizs.com/api/v1/products", "per_page": 24, "to": 24, "total": 112 }
}
```

(The `meta.links` array holds the web pager's link objects; ignore it.) Follow `links.next` or compute from `meta.current_page` and `meta.last_page`.

**C. Unpaginated lists** (all rows returned): addresses, conversations list, wishlist, related products, recommended (12), categories, pages, help, return reasons, order buckets, quick status, couriers, live sessions (max 50), seller payout list inside earnings (latest 20).

### 5.2 Filtering and sorting

**Products (`GET /products`) and search (`GET /search`)** share these query parameters:

| Parameter | Type | Rule |
|---|---|---|
| `category` | string | Category slug. Includes all descendant categories. An unknown slug answers 404. |
| `store` | string | Store slug. |
| `sort` | string | `latest` (default for products), `top` (most sold), `price_asc`, `price_desc`. Search also allows `relevance` (its default). Anything else is 422. |
| `min_sen`, `max_sen` | integer ≥ 0 | Matches products with at least one variant priced within the range (on the variant's list price `price_sen`). |
| `certifier[]` | array of string | Halal certifying body code: `JAKIM`, `MUIS`, `BPJPH`. Send repeated `certifier[]=JAKIM&certifier[]=MUIS`. |
| `assure[]` | array of string | Assurance facet: `valid12` (certificate valid 12 more months), `dedicated` (dedicated facility), `export` (export paperwork). |
| `q` (search only) | string ≤ 100 | Search words. An empty `q` yields no results (empty list). |

**Store products** (`GET /stores/{store}/products`): `sort` = `latest` (default), `top`, `price_asc`, `price_desc`.

**Reviews** (`GET /products/{product}/reviews`): `filter` = `photos` or a star value `1` to `5`. Other values are ignored.

**Orders** (`GET /orders`): `bucket` = `to-pay`, `to-ship`, `to-receive`, `completed`, `cancelled`, `return-refund` (see section 8). Omit for all sub-orders.

**Seller orders** (`GET /seller/orders`): `status` = any sub-order status value. **Seller products**: `status` = any product status (`draft`, `pending_review`, `live`, `delisted`, `banned`) and `q` (name or SKU, max 100).

**Default orderings:** orders newest first (by id); reviews and questions newest first; notifications newest first; coin ledger newest first; conversation list by last message; seller lists newest first.

---

## 6. Endpoint reference

Conventions used below:

- **Auth** says what the route needs (section 2.5). "Public" means no token.
- **Limiter** names the throttle (section 3). Every signed-in route is also under `api` (60/min per IP); it is not repeated unless it is the only limiter.
- Success bodies are shown as the full response. `…` inside a string means "a longer realistic value". All example values are invented.
- `{id}`-style path parameters are as in `routes/api.php`. For route-model-bound parameters the type is noted (slug or numeric id).
- "Errors" lists the cases specific to the route, in addition to the generic 401, 422 validation, 404 and 429 described in section 4.

### 6.0 Shared objects

**User** (`UserResource`; returned by register, login, two-factor, `GET /me`, `PATCH /me`)

```json
{
  "id": 4821,
  "name": "Aina Rahman",
  "email": "user@example.com",
  "phone": "+60123456789",
  "email_verified": true,
  "password_set": true,
  "preferred_locale": "ms",
  "roles": ["buyer"],
  "store": null,
  "can_preview_content": false,
  "unread_notifications": 2,
  "coins": 120
}
```

`store` is `null` for a non-seller, else `{"id": 77, "slug": "dapur-mak-ngah", "name": "Dapur Mak Ngah", "status": "approved"}` (`status`: `pending`, `approved`, `suspended`, `rejected`). `password_set` is false for an account created by Google sign-up on the website that never chose a password. `coins` is the loyalty coin balance (a count).

**Address** (`AddressResource`)

```json
{
  "id": 301,
  "label": "Home",
  "recipient_name": "Aina Rahman",
  "phone": "+60123456789",
  "line1": "12 Jalan Contoh 3/4",
  "line2": "Taman Contoh",
  "postcode": "50450",
  "city": "Kuala Lumpur",
  "state": "Kuala Lumpur",
  "country": "MY",
  "is_default": true
}
```

**Variant** (inside a product)

```json
{
  "id": 5501,
  "sku": "SAMBAL-200",
  "options_label": "200 g",
  "price_sen": 1290,
  "regular_price_sen": null,
  "option_value_ids": [41],
  "stock": 85
}
```

`price_sen` is the price you pay now (a sale or flash price already applied). `regular_price_sen` is the pre-sale price while the variant is on sale, else `null`.

**Halal block** (inside a product; `null` when the product has no certificate record)

```json
{
  "verdict": "verified",
  "number": "MY-JKM-0000-0000",
  "issuing_body": "JAKIM",
  "valid_from": "2025-03-01",
  "valid_to": "2027-02-28",
  "days_remaining": 446
}
```

`verdict` is one of `verified`, `lapsed`, `pending`, `unverified` and is the **only** thing a client should use to decide the halal badge. Do not derive it from the dates. The product detail adds `issuing_body_name`, `scheme`, `scope_note`, `facility`, `dedicated_facility`, `export_paperwork`, `register_url`.

**Product card** (`ProductResource`, list form)

```json
{
  "id": 1201,
  "slug": "kampung-sambal-belacan-200g",
  "name": "Kampung Sambal Belacan 200g",
  "description": "Hand-pounded sambal belacan made in small batches.",
  "min_price_sen": 1290,
  "sold_count": 318,
  "rating_avg": 4.7,
  "image": "https://halalbizs.com/storage/media/1201/card.jpg",
  "store": { "name": "Dapur Mak Ngah", "slug": "dapur-mak-ngah" },
  "variants": [ { "id": 5501, "sku": "SAMBAL-200", "options_label": "200 g", "price_sen": 1290, "regular_price_sen": null, "option_value_ids": [41], "stock": 85 } ],
  "halal": { "verdict": "verified", "number": "MY-JKM-0000-0000", "issuing_body": "JAKIM", "valid_from": "2025-03-01", "valid_to": "2027-02-28", "days_remaining": 446 },
  "store_live": false
}
```

`image` is the card-size picture URL or `null`. When the shop has a live video session now, `store_live` is `true` and `live_slug` is added. `variants`, `store` and `halal` are present on every catalog endpoint.

**Product detail** adds to the card (only on `GET /products/{product}`):

```json
{
  "store": { "name": "Dapur Mak Ngah", "slug": "dapur-mak-ngah", "logo": null, "verified": true, "rating_avg": 4.8, "rating_count": 210, "service_rating_avg": 4.9, "service_rating_count": 188, "product_count": 24, "state": "Selangor", "joined_at": "2025-06-14T03:00:00+00:00" },
  "halal_batch_code": "B2611",
  "halal_cert_number": "MY-JKM-0000-0000",
  "halal_packed_on": "2026-11-20",
  "metafields": [ { "key": "halal", "label": "Halal certification", "rows": [ { "label": "Certifier", "value": "JAKIM" } ] } ],
  "cod_available": true,
  "ships_from": "Selangor",
  "specs": { "brand": "Dapur Mak Ngah", "condition": "New", "weight_grams": 250, "category": "Sauces & Pastes" },
  "images": [ { "large": "https://halalbizs.com/storage/media/1201/photo.jpg", "card": "https://halalbizs.com/storage/media/1201/card.jpg" } ],
  "options": [ { "id": 9, "name": "Size", "values": [ { "id": 41, "value": "200 g" } ] } ]
}
```

(`halal` also gains the extra detail keys named above.) `variants[].option_value_ids` map to `options[].values[].id` so the app can build a variant picker. `cod_available` is true when purchasing is on, the product allows cash on delivery and the platform's COD switch is on.

**Sub-order** (`SubOrderResource`; list form, and detail form which adds `tracking`, `history`, `address`)

```json
{
  "id": 9101,
  "sub_order_no": "SO-0000-0000-A",
  "order_no": "ORD-0000-0000",
  "status": "shipped",
  "status_label": "Shipped",
  "store": { "id": 77, "slug": "dapur-mak-ngah", "name": "Dapur Mak Ngah", "logo": null },
  "items": [
    {
      "id": 15001,
      "product_id": 1201,
      "product_slug": "kampung-sambal-belacan-200g",
      "variant_id": 5501,
      "name": "Kampung Sambal Belacan 200g",
      "variant_label": "200 g",
      "qty": 2,
      "unit_price_sen": 1290,
      "line_total_sen": 2580,
      "product_image": "https://halalbizs.com/storage/media/1201/thumb.jpg",
      "reviewed": false
    }
  ],
  "subtotal_sen": 2580,
  "shipping_sen": 800,
  "discount_sen": 0,
  "total_sen": 3380,
  "payment": { "method": "ipay88", "status": "paid" },
  "placed_at": "2026-12-08T04:10:00+00:00",
  "can": { "cancel": false, "confirm_received": false, "return": false, "review": false },
  "return_request": null,
  "tracking": { "courier": "J&T Express", "no": "JT0000000000", "url": "https://www.jtexpress.my/tracking/JT0000000000", "status": "in_transit" },
  "history": [ { "status": "confirmed", "label": "Confirmed", "at": "2026-12-08T04:12:00+00:00", "note": null } ],
  "address": { "recipient_name": "Aina Rahman", "phone": "+60123456789", "line1": "12 Jalan Contoh 3/4", "line2": null, "postcode": "50450", "city": "Kuala Lumpur", "state": "Kuala Lumpur", "country": "MY" }
}
```

- `items[]` name, variant label and prices are a **snapshot taken at purchase**; they do not change if the seller edits the product. Only `product_slug` and `product_image` read the live product (null once the product is gone). `variant_id` is null if the variant was deleted; use it for "Buy again" via `POST /cart/items`.
- `can` tells the app which buttons to show. Use these flags instead of re-deriving rules from `status`.
- `return_request`, when present: `{"id": 88, "status": "requested", "reason": "Item damaged", "created_at": "…"}`.
- `tracking` (detail only) is `null` until the seller ships. `tracking.status` is one of `pending`, `info_received`, `in_transit`, `out_for_delivery`, `attempt_failed`, `delivered`, `available_for_pickup`, `exception`, `expired`, or `null`.
- `history[].status` is the status value the sub-order moved to; `label` is localised.
- `status_label` shows "Payment expired" when an unpaid online sub-order's payment window has lapsed but it has not yet been swept. Rely on `status` and `payment.status` for logic.

---

### 6.1 Auth

#### POST /auth/register

Auth: public · Limiter: `api-register` (5 per hour per IP)

Create a buyer account and sign the device in. A verification email is sent.

Body (JSON):

| Field | Type | Required | Rules |
|---|---|---|---|
| `name` | string | yes | max 255 |
| `email` | string | yes | valid email, max 255, must not already exist |
| `password` | string | yes | at least 8 characters, not a known breached password (section 2.4) |
| `password_confirmation` | string | yes | must equal `password` |
| `phone` | string | no | max 30 |
| `device_name` | string | yes | max 100 |
| `terms` | boolean | yes | must be `true` (accepts the terms and privacy policy) |

Success **201**:

```json
{ "ok": true, "data": { "token": "123|AbCdEf…", "user": { "id": 4821, "name": "Aina Rahman", "email": "user@example.com", "phone": null, "email_verified": false, "password_set": true, "preferred_locale": null, "roles": ["buyer"], "store": null, "can_preview_content": false, "unread_notifications": 0, "coins": 0 } } }
```

Errors: 422 (`fields.email` "That email already has an account — log in instead.", `fields.terms`, `fields.password`); 429.

#### POST /auth/login

Auth: public · Limiter: `api-login` (section 3)

Body: `email` (required, valid email), `password` (required string), `device_name` (required, max 100).

Success **200** `{"ok": true, "data": {"token": "…", "user": { … }}}`, or **202** when a second factor is needed:

```json
{ "ok": true, "data": { "two_factor": { "challenge": "3f1c0c8e-7d6a-4f4e-9d6e-2a5b8c1d9e01", "method": "totp" } } }
```

Errors: 422 `validation_failed` with `fields.email` for wrong credentials or a suspended account; 429.

#### POST /auth/two-factor

Auth: public · Limiter: `api`

Body: `challenge` (required, UUID from the 202 answer), `code` (required string), `device_name` (required, max 100).

Success **200**: same as login (`token`, `user`).

Errors: 422 with `fields.code` (wrong code, or code already used) or `fields.challenge` (expired, exhausted, unknown). 429.

#### POST /auth/forgot-password

Auth: public · Limiter: `api` and `api-forgot` (5 per hour per email and IP)

Body: `email` (required, valid email).

Success **200**: `{"ok": true, "data": {"message": "If that email exists, a reset link is on the way."}}`. Identical whether or not the account exists.

#### POST /auth/logout

Auth: signed in · Limiter: `api`

No body. Deletes the current token. Success **200**: `{"ok": true, "data": null}`.

#### POST /auth/verification/resend

Auth: signed in · Limiter: `api` and `throttle:5,60` (5 per hour per user)

No body. Sends the verification email again if not yet verified. Success **200**: `{"ok": true, "data": {"verified": false}}` (`true` if already verified, nothing sent).

---

### 6.2 Config and content (public)

#### GET /config

Auth: public · Limiter: `api`

The bootstrap payload to read before sign-in.

```json
{
  "ok": true,
  "data": {
    "purchasing_enabled": true,
    "cod": { "enabled": true, "max_order_sen": 50000 },
    "locales": ["en", "ms"],
    "currencies": ["MYR", "USD", "SGD", "IDR"],
    "states": ["Johor", "Kedah", "Kelantan", "Melaka", "Negeri Sembilan", "Pahang", "Perak", "Perlis", "Pulau Pinang", "Sabah", "Sarawak", "Selangor", "Terengganu", "Kuala Lumpur", "Labuan", "Putrajaya"],
    "min_app_version": "1.0.0",
    "maintenance": { "enabled": false, "message": null },
    "contact": { "email": "support@example.com", "phone": null, "whatsapp": null, "address": null },
    "social": { "facebook": null, "instagram": null, "tiktok": null, "youtube": null, "x": null },
    "urls": { "privacy": "https://halalbizs.com/page/privacy", "terms": "https://halalbizs.com/page/terms", "seller_apply": "https://halalbizs.com/seller/apply", "store_android": null, "store_ios": null }
  }
}
```

`states` is the list of valid values for an address `state`. `min_app_version`: an app below it should block itself and show the update notice (`urls.store_*`). `maintenance.enabled`: show `message`. When `purchasing_enabled` is false, buying is off. `cod.max_order_sen` is the largest order total that may use cash on delivery. The `message` in `maintenance` may be `null` or a localised string (**UNVERIFIED:** exact default text, it is an admin setting).

#### GET /home

Auth: public · Limiter: `api` · Sends an `ETag`; send `If-None-Match` and an unchanged home answers **304** with no body.

The home screen layout as data, cached server-side. Admin staff with a token and `?preview=1` see drafts.

```json
{
  "ok": true,
  "data": {
    "blocks": [
      { "id": 3, "type": "banner", "title": "", "banners": [ { "id": 12, "title": "Raya Sale", "subtitle": "Up to 30% off", "cta_label": "Shop now", "link_url": "https://halalbizs.com/flash-sale", "app_url": "/flash-sale", "image": "https://halalbizs.com/storage/banners/12.jpg", "image_small": "https://halalbizs.com/storage/banners/12-small.jpg" } ] },
      { "id": 4, "type": "product_carousel", "title": "New this week", "source": "latest", "products": [ { "id": 1201, "slug": "kampung-sambal-belacan-200g" } ] }
    ],
    "announcement": { "text": "Free shipping over RM80", "bg": "#0a7a4b", "text_color": "#ffffff" },
    "hero": { "image": "https://halalbizs.com/storage/theme/hero.jpg", "occasion": null },
    "featured": [ { "id": 1201, "slug": "kampung-sambal-belacan-200g" } ],
    "categories": [ { "id": 5, "slug": "sauces-pastes", "name": "Sauces & Pastes", "parent_id": null } ],
    "flash_sale": { "ends_at": "2026-12-10T16:00:00+00:00", "products": [ { "id": 1201, "slug": "…", "flash": { "variant_id": 5501, "price_sen": 990, "remaining": 12, "percent_claimed": 76 } } ] },
    "banners": [ ]
  }
}
```

- `blocks` is the admin's section order. Each block has `id`, `type`, `title` plus type-specific keys:
  - `banner`: `banners[]` (as above).
  - `category_grid`: `categories[]` (category fields plus `image`).
  - `product_carousel`, `product_grid`: `source`, `products[]` (product cards).
  - `picked_products`: `products[]`.
  - `picked_stores`: `stores[]` (`id`, `slug`, `name`, `logo`).
  - `notice`: `text`.
  - `picture_tiles`: `tiles[]` (`image`, `label`, `link_url`, `app_url`).
  Unknown block types must be skipped. 
- `announcement` and `hero` and `flash_sale` can be `null`. `featured`, `categories`, `flash_sale`, `banners` are older top-level keys kept for older app builds; new builds should read `blocks`.
- `app_url` is an in-app route derived from a web link (for example `/p/<slug>`, `/s/<store-slug>`, `/orders/<id>`, `/search?q=…`), or `null` when the link has no app screen.

#### GET /pages

Auth: public · Limiter: `api`

```json
{ "ok": true, "data": [ { "slug": "privacy", "title": "Privacy Policy" }, { "slug": "terms", "title": "Terms of Service" } ] }
```

#### GET /pages/{slug}

Auth: public · Path `slug` (string)

```json
{ "ok": true, "data": { "slug": "privacy", "title": "Privacy Policy", "body": "<p>…</p>", "updated_at": "2026-11-02T09:00:00+00:00" } }
```

`body` is sanitised HTML (the same HTML the website prints). Errors: 404.

#### GET /help

Auth: public. Help articles, ordered by category (`buying`, `selling`, `payments`, `shipping`, `returns`, `account`) then position.

```json
{ "ok": true, "data": [ { "id": 14, "category": "payments", "category_label": "Payments", "title": "How do I pay with FPX?" } ] }
```

#### GET /help/{article}

Auth: public · Path `article` (integer)

```json
{ "ok": true, "data": { "id": 14, "category": "payments", "category_label": "Payments", "title": "How do I pay with FPX?", "body": "<p>…</p>", "updated_at": "2026-11-02T09:00:00+00:00" } }
```

Errors: 404 (also when the id is not numeric, the route does not match).

#### GET /live

Auth: public. Sessions that are live right now (up to 50, newest first). Returns an empty list when the live feature is off.

```json
{ "ok": true, "data": [ { "slug": "raya-deals-live", "title": "Raya deals", "store_name": "Dapur Mak Ngah", "store_slug": "dapur-mak-ngah", "thumbnail": "https://img.youtube.com/vi/xxxxxxxxxxx/hqdefault.jpg", "platform": "youtube", "started_at": "2026-12-09T05:00:00+00:00" } ] }
```

#### GET /live/{session}

Auth: public · Path `session` = session slug.

```json
{
  "ok": true,
  "data": {
    "slug": "raya-deals-live",
    "title": "Raya deals",
    "store": { "name": "Dapur Mak Ngah", "slug": "dapur-mak-ngah" },
    "platform": "youtube",
    "embed_url": "https://www.youtube.com/embed/xxxxxxxxxxx",
    "external_url": "https://www.youtube.com/watch?v=xxxxxxxxxxx",
    "is_live": true,
    "started_at": "2026-12-09T05:00:00+00:00",
    "products": [ { "id": 1201, "slug": "kampung-sambal-belacan-200g" } ]
  }
}
```

The room is readable in any status (not only while live); `is_live` says which. 404 when the live feature is off or the slug is unknown. `platform`, `embed_url`, `external_url` may be `null` if the video link is not recognised.

---

### 6.3 Catalog

> These five endpoints answer **without** the `ok` key on success (section 1).

#### GET /products

Auth: public · Limiter: `api` · 24 per page

Query: `category`, `store`, `sort`, `min_sen`, `max_sen`, `certifier[]`, `assure[]`, `page` (section 5.2). Only live products are listed.

Success **200** (resource pagination, section 5.1 B):

```json
{ "data": [ { "id": 1201, "slug": "kampung-sambal-belacan-200g", "name": "Kampung Sambal Belacan 200g", "min_price_sen": 1290, "store_live": false } ], "links": { "first": "…?page=1", "last": "…?page=5", "prev": null, "next": "…?page=2" }, "meta": { "current_page": 1, "from": 1, "last_page": 5, "per_page": 24, "to": 24, "total": 112, "path": "https://halalbizs.com/api/v1/products", "links": [ ] } }
```

(Each item is a full product card, section 6.0; shortened here.) Errors: 404 for an unknown `category` slug; 422 for an invalid `sort`, a non-integer or negative price, or an unknown `certifier`/`assure` value.

#### GET /products/{product}

Auth: public · Path `product` = product **slug**.

Success **200** `{"data": { …product detail… }}` (section 6.0). Errors: 404 when the slug is unknown or the product is not live (draft, delisted, banned).

#### GET /categories

Auth: public. Active categories in menu order, cached per locale. Flat list; build the tree from `parent_id`.

```json
{ "data": [ { "id": 5, "slug": "sauces-pastes", "name": "Sauces & Pastes", "parent_id": null }, { "id": 17, "slug": "sambal", "name": "Sambal", "parent_id": 5 } ] }
```

#### GET /search

Auth: public · Limiter: `api` · 24 per page

Query: `q` (string, max 100) plus the same filters as `/products`; `sort` also accepts `relevance` (default). Relevance order covers the best 500 hits. Response is the same shape as `GET /products`. An empty `q` returns an empty list.

#### GET /products/{product}/reviews

Auth: public · Path `product` = slug · Query `filter` (`photos`, `1`..`5`), `page` · 10 per page, newest first.

```json
{
  "ok": true,
  "data": [ { "id": 3301, "rating": 5, "body": "Pedas dan sedap.", "buyer_name": "Nurul A.", "photos": ["https://halalbizs.com/storage/media/3301/thumb.jpg"], "created_at": "2026-12-01T10:00:00+00:00", "seller_reply": { "body": "Terima kasih!", "at": "2026-12-01T12:00:00+00:00" } } ],
  "meta": { "page": 1, "per_page": 10, "total": 1, "last_page": 1 }
}
```

`seller_reply` is `null` when there is no reply. Only visible (not hidden) reviews appear. Errors: 404 for an unknown or non-live product.

#### GET /products/{product}/questions

Auth: public · Path `product` = slug · 10 per page, newest first.

```json
{ "ok": true, "data": [ { "id": 66, "question": "Is this suitable for vegetarians?", "asker_name": "Faiz R.", "created_at": "2026-12-02T08:00:00+00:00", "answer": "It contains shrimp paste.", "answered_at": "2026-12-02T09:30:00+00:00" } ], "meta": { "page": 1, "per_page": 10, "total": 1, "last_page": 1 } }
```

`answer` and `answered_at` are `null` until the seller answers.

#### POST /products/{product}/questions

Auth: signed in · Limiter: `api`, plus the manual 3-per-minute question limit · Path `product` = slug.

Body: `question` (required string, 10 to 500 characters).

Success **201**: `{"ok": true, "data": { "id": 67, "question": "…", "asker_name": "Aina R.", "created_at": "…", "answer": null, "answered_at": null }}`. The seller is notified.

Errors: 404 (unknown or non-live product); 422 (`fields.question`); 429 `too_many_attempts`.

#### GET /products/{product}/related

Auth: public · Path `product` = slug. Related products, as on the website's related strip.

Success **200** `{"data": [ …product cards… ]}`. 404 for an unknown or non-live product.

#### GET /recommended

Auth: optional token · Query `viewed[]` (array of product ids, up to 20 used).

"Recommended for you" (home strip, 12 items). With a token the buyer's own signals are used; as a guest send `viewed[]` (the ids the app remembers locally).

Success **200** `{"data": [ …product cards… ]}`.

---

### 6.4 Stores and certificates

#### GET /stores/{store}

Auth: public (optional token) · Path `store` = store **slug**. Approved stores only.

```json
{
  "ok": true,
  "data": {
    "store_live": false,
    "live_slug": null,
    "id": 77,
    "slug": "dapur-mak-ngah",
    "name": "Dapur Mak Ngah",
    "description": "Small-batch Malay pantry staples.",
    "logo": "https://halalbizs.com/storage/media/77/thumb.jpg",
    "banner": null,
    "rating_avg": 4.8,
    "review_count": 210,
    "product_count": 24,
    "followers_count": 1530,
    "is_following": false,
    "joined_at": "2025-06-14T03:00:00+00:00"
  }
}
```

`is_following` is true only for a signed-in follower; guests always get `false`. Errors: 404 for an unknown or non-approved store.

#### GET /stores/{store}/products

Auth: public · Path `store` = slug · Query `sort` (`latest`, `top`, `price_asc`, `price_desc`), `page` · 24 per page. Envelope with product cards and `meta`. 404 when the store is not approved.

#### POST /stores/{store}/follow

Auth: signed in · Limiter: `api` and `throttle:30,1,follow` · Idempotent.

```json
{ "ok": true, "data": { "is_following": true, "followers_count": 1531 } }
```

Errors: 403 `own_store` ("You cannot follow your own shop."); 404 for a non-approved store.

#### DELETE /stores/{store}/follow

Auth: signed in · Limiter: as above · Idempotent. Success **200** `{"ok": true, "data": {"is_following": false, "followers_count": 1530}}`.

#### GET /me/followed-stores

Auth: signed in · 20 per page, newest follow first.

```json
{ "ok": true, "data": [ { "id": 77, "slug": "dapur-mak-ngah", "name": "Dapur Mak Ngah", "logo": null, "followers_count": 1530 } ], "meta": { "page": 1, "per_page": 20, "total": 1, "last_page": 1 } }
```

#### GET /certificates/{number}

Auth: public · Path `number` = halal certificate number (spaces and case are ignored). Only approved certificates are visible.

```json
{
  "ok": true,
  "data": {
    "number": "MY-JKM-0000-0000",
    "valid": true,
    "days_remaining": 446,
    "issuing_body": "JAKIM",
    "issuing_body_name": "Department of Islamic Development Malaysia",
    "holder_name": "Dapur Mak Ngah Sdn Bhd",
    "holder_state": "Selangor",
    "scheme": "Food and beverage",
    "scope_note": "Sauces and pastes",
    "valid_from": "2025-03-01",
    "valid_to": "2027-02-28",
    "facility": "Shah Alam kitchen",
    "products_count": 6,
    "dedicated_facility": true,
    "export_paperwork": false,
    "store_slug": "dapur-mak-ngah",
    "events": [ { "occurred_on": "2025-03-01", "summary": "Certificate issued" } ]
  }
}
```

Errors: 404 for an unknown or unapproved number.

---

### 6.5 Account (me, addresses, devices)

#### GET /me

Auth: signed in. Returns the current user (section 6.0). Success **200** `{"ok": true, "data": { …User… }}`.

#### PATCH /me

Auth: signed in. Send any subset of:

| Field | Type | Rules |
|---|---|---|
| `name` | string | max 255; cannot be blank when sent |
| `phone` | string or null | max 30; an empty string clears it. A different number resets the phone's verified state |
| `preferred_locale` | string | must be an enabled locale (`GET /config` → `locales`) |

Success **200** with the updated User. Errors: 422.

#### PUT /me/password

Auth: signed in · Limiter: `api` and `throttle:5,1,sensitive`

| Field | Type | Required | Rules |
|---|---|---|---|
| `current_password` | string | yes | must match the current password |
| `password` | string | yes | password rules (section 2.4) |
| `password_confirmation` | string | yes | equals `password` |

Success **200** `{"ok": true, "data": {"token": "<new-token>"}}`. **All other tokens and all push device tokens are deleted; so is the token you sent.** Replace your stored token with the new one and call `POST /devices` again. Errors: 422 (`fields.current_password`, `fields.password`); 429.

#### DELETE /me

Auth: signed in · Limiter: `api` and `throttle:5,1,sensitive`

Deletes the account (anonymises personal data, revokes all tokens and device tokens; order history is kept without personal identifiers). Body: `password` (required, must match the current password).

Success **200** `{"ok": true, "data": null}`.

Errors: 422 (`fields.password`); **409 `account_deletion_blocked`** with an explanatory `message`, for example: the last superadmin; a seller whose shop still has open orders (including completed ones still inside the return window); a seller with a non-zero ledger balance; a buyer with orders still in progress.

```json
{ "ok": false, "error": { "code": "account_deletion_blocked", "message": "You still have orders in progress — wait for them to complete (or cancel them) first." } }
```

#### POST /me/web-sign-in-link

Auth: signed in · Limiter: `api` and `throttle:5,1,sensitive`

Creates a **5-minute, single-use** signed URL that signs the user into the website and opens a given page (used for web-only tasks such as applying to sell).

| Field | Type | Required | Rules |
|---|---|---|---|
| `to` | string | yes | `seller-apply`, `seller-certificates`, `seller-vouchers`, `support`, `invoice` |
| `id` | integer | when `to` = `invoice` | the buyer's own sub-order id |

Success **200**: `{"ok": true, "data": {"url": "https://halalbizs.com/app/sign-in?…signature…", "expires_at": "2026-12-09T08:35:00+00:00"}}`. Open `url` in a browser. Opening it only shows a "Continue as <name>" page; the user must confirm to sign in.

Errors: 403 `forbidden` (admin and superadmin accounts never sign in this way); 404 (invoice for a sub-order that is not the caller's); 422; 429.

#### GET /addresses

Auth: signed in. The address book, default first. Success **200** `{"ok": true, "data": [ …Address… ]}`.

#### POST /addresses

Auth: signed in. Body:

| Field | Type | Required | Rules |
|---|---|---|---|
| `label` | string | no | max 50 |
| `recipient_name` | string | yes | max 255 |
| `phone` | string | yes | max 30 |
| `line1` | string | yes | max 255 |
| `line2` | string | no | max 255 |
| `postcode` | string | yes | exactly 5 digits |
| `city` | string | yes | max 120 |
| `state` | string | yes | one of `states` from `GET /config` |
| `is_default` | boolean | no | the first address becomes the default automatically |

`country` is always set to `MY` (Malaysia only). Success **201** with the Address. Errors: 422 (`fields.postcode` "Postcode must be exactly 5 digits, like 50450.").

#### PUT /addresses/{address} (also PATCH)

Auth: signed in · Path `address` = the address id (integer, the caller's own). Same fields and rules as create; **all required fields are required again** on update. Setting `is_default` to `false` is ignored (flag another address as default instead). Success **200** with the updated Address. Errors: 404 (not the caller's); 422.

#### DELETE /addresses/{address}

Auth: signed in · Path `address` = integer id. Success **200** `{"ok": true, "data": null}`. Errors: 404; **409 `address_is_default`** when it is the default and other addresses exist.

#### POST /devices

Auth: signed in. Registers a push (FCM) token. One row per token: registering the same token again, even from another account, moves it to the caller. At most **10** tokens are kept per account (newest kept).

| Field | Type | Required | Rules |
|---|---|---|---|
| `token` | string | yes | max 255 |
| `platform` | string | yes | `ios` or `android` |

Success **201** `{"ok": true, "data": {"id": 55, "platform": "android"}}`.

#### DELETE /devices/{token}

Auth: signed in · Path `token` = the FCM token (URL-encode it). Removes it from the caller's account. Success **200** `{"ok": true, "data": null}` (also when it was not registered).

---

### 6.6 Cart

The API cart is the signed-in buyer's database cart. There is no guest cart in the API. A cart line is identified by the **variant id**, not by a line id.

**Cart payload** (returned by every cart endpoint):

```json
{
  "ok": true,
  "data": {
    "groups": [
      {
        "store": { "id": 77, "slug": "dapur-mak-ngah", "name": "Dapur Mak Ngah", "logo": null },
        "lines": [
          {
            "variant_id": 5501,
            "product": { "id": 1201, "slug": "kampung-sambal-belacan-200g", "name": "Kampung Sambal Belacan 200g", "thumb": "https://halalbizs.com/storage/media/1201/thumb.jpg", "halal_cert_number": "MY-JKM-0000-0000" },
            "variant_label": "200 g",
            "qty": 2,
            "unit_price_sen": 1290,
            "list_price_sen": 1290,
            "stock": 85,
            "selected": true,
            "available": true,
            "cod_enabled": true
          }
        ],
        "subtotal_sen": 2580
      }
    ],
    "item_count": 2,
    "selected_count": 2,
    "selected_subtotal_sen": 2580,
    "purchasing_enabled": true
  }
}
```

`groups` is one entry per shop. `halal_cert_number` is non-null only when the product's halal verdict is `verified`. `available` is false when the product is no longer live or the variant is out of stock; such lines are not counted in the totals and checkout refuses them. `subtotal_sen` and `selected_*` cover only selected, available lines.

#### GET /cart

Auth: signed in. Success **200** with the cart payload.

#### POST /cart/items

Auth: signed in. Adds a variant. Adding a variant already in the cart increases its quantity (capped at stock).

| Field | Type | Required | Rules |
|---|---|---|---|
| `variant_id` | integer | yes | a variant of a live product |
| `qty` | integer | no | at least 1; default 1 |

Success **201** with the cart payload.

Errors: 404 (unknown variant, or its product is not live); 422 `fields.qty` ("Only 3 left in stock.") when `qty` exceeds stock; 422 without fields when the product is unavailable, the shop is on holiday, or the item sold out; 409 `purchasing_disabled` when buying is switched off.

#### PATCH /cart/items/{variant}

Auth: signed in · Path `variant` = variant id (integer).

| Field | Type | Rules |
|---|---|---|
| `qty` | integer | 0 or more; **0 removes the line**; more than stock is 422 |
| `selected` | boolean | whether the line takes part in checkout |

Send either or both. Success **200** with the cart payload. Errors: 404 when the variant is not in the caller's cart; 422 `fields.qty`.

#### DELETE /cart/items/{variant}

Auth: signed in · Path `variant` = variant id. Success **200** with the cart payload (also when the line was already gone). Errors: 404 when the variant id does not exist at all.

#### POST /cart/select-all

Auth: signed in. Body: `selected` (required boolean), `store_id` (optional integer: limit to one shop's lines). Success **200** with the cart payload.

---

### 6.7 Checkout

Checkout works on the cart's **selected** lines. `quote` previews and `place` creates the order with the same code, so a quote is what you will be charged unless stock or prices change in between.

Both endpoints need a verified email (403 `email_unverified`).

#### POST /checkout/quote

Auth: signed in + verified email · Limiter: `api`

Body (all optional, so you can quote before an address exists):

| Field | Type | Rules |
|---|---|---|
| `address_id` | integer | one of the caller's own addresses (404 otherwise); without it the shipping fee is `null` |
| `payment_method` | string | `ipay88` or `cod`; an unavailable pick falls back to an available method |
| `shipping_code` | string | max 64; a free-shipping voucher code |
| `platform_code` | string | max 64; a platform voucher code |
| `shop_code` | string | max 64; a shop voucher code |
| `coins` | integer | 0 or more; loyalty coins to spend (capped by balance, per-order ceiling and so that at least 1 sen stays payable) |
| `seller_notes` | object | accepted, ignored by the quote |

Success **200**:

```json
{
  "ok": true,
  "data": {
    "purchasing_enabled": true,
    "groups": [
      {
        "store": { "id": 77, "slug": "dapur-mak-ngah", "name": "Dapur Mak Ngah" },
        "items_subtotal_sen": 2580,
        "shipping_fee_sen": 800,
        "shipping_subsidy_sen": 0,
        "tax_sen": 0,
        "lines": [ { "variant_id": 5501, "product_id": 1201, "name": "Kampung Sambal Belacan 200g", "variant_label": "200 g", "qty": 2, "unit_price_sen": 1290, "list_price_sen": 1290, "line_total_sen": 2580, "tax_sen": 0, "cod_enabled": true, "halal_cert_number": "MY-JKM-0000-0000" } ]
      }
    ],
    "subtotal_sen": 2580,
    "shipping_total_sen": 800,
    "shipping_subsidy_sen": 0,
    "tax_total_sen": 0,
    "platform_discount_sen": 0,
    "shop_discount_sen": 0,
    "coin_redemption_sen": 0,
    "grand_total_sen": 3380,
    "vouchers": { "platform": null, "shop": null, "shipping": null },
    "voucher_errors": { "platform": "That voucher has expired." },
    "voucher_options": {
      "platform": [ { "id": 9, "code": "RAYA10", "label": "RM10 off", "store_name": null, "min_spend_sen": 5000, "min_spend_met": false, "short_by_sen": 2420, "discount_sen": 0, "free_shipping": false } ],
      "shop": [ ],
      "best_platform_voucher_id": null
    },
    "coins": { "enabled": true, "balance": 120, "redeemed": 0, "redemption_sen": 0 },
    "payment_methods": [
      { "method": "ipay88", "available": true, "reason": null },
      { "method": "cod", "available": false, "reason": "Cash on delivery is limited to orders up to RM500.00." }
    ],
    "payment_method": "ipay88",
    "payment_method_available": true,
    "block_reason": null
  }
}
```

- An applied voucher object (`vouchers.platform|shop|shipping`) is `{"id", "code", "type" (fixed|percent|free_shipping), "discount_sen", "free_shipping_store_ids": [..]}`. A code that no longer validates comes back as `null` with the reason in `voucher_errors.<slot>` (a bad voucher does not fail the quote).
- `block_reason` is non-null when `place` would refuse the cart outright (nothing selected, total not above zero, and so on). Show it and disable the button.
- `payment_methods[].reason` is a localised explanation when unavailable. The app must only offer methods with `available: true`.
- `shipping_fee_sen` per group is `null` when no `address_id` was sent.

Errors: 403 `email_unverified`; 404 (unknown `address_id`); 422 (field validation).

#### POST /checkout/place

Auth: signed in + verified email · Limiter: `api` and `api-checkout` (5 per hour per user)

Places the order from the selected cart lines. **One order per shop is created** (a "sub-order" per shop) under one parent order.

Header (strongly recommended): `Idempotency-Key: <8 to 64 characters of letters, digits, - or _>`. Generate **one key per checkout attempt and reuse it on every retry** of that attempt. A request with a key that already placed an order for this user replays that order (same 201 body shape) instead of placing a second one, however late the retry. An invalid key is 422 with `fields.idempotency_key`.

Body:

| Field | Type | Required | Rules |
|---|---|---|---|
| `address_id` | integer | yes | one of the caller's addresses |
| `payment_method` | string | yes | `ipay88` (online payment: FPX, card, e-wallet) or `cod` (cash on delivery) |
| `shipping_code` | string | no | max 64; free-shipping voucher code |
| `platform_code` | string | no | max 64; platform voucher code |
| `shop_code` | string | no | max 64; shop voucher code |
| `coins` | integer | no | 0 or more; coins to spend |
| `seller_notes` | object | no | keys are **store ids**, values are notes (max 500 characters): `{"77": "Please pack separately"}` |

Success **201**:

```json
{
  "ok": true,
  "data": {
    "order_id": 5401,
    "order_no": "ORD-0000-0000",
    "payment_method": "ipay88",
    "total_sen": 3380,
    "sub_orders": [ { "id": 9101, "sub_order_no": "SO-0000-0000-A", "store": { "id": 77, "name": "Dapur Mak Ngah" }, "status": "pending_payment" } ],
    "payment_url": "https://halalbizs.com/app/pay/ORD-0000-0000?expires=1796805300&signature=…",
    "expires_at": "2026-12-09T09:30:00+00:00"
  }
}
```

- For `ipay88`: `payment_url` is a **signed hand-off URL valid for 15 minutes**; open it in a browser/web view to pay (section 7). `expires_at` is when the unpaid order lapses (placement time plus the admin's unpaid-expiry setting, seeded as 60 minutes). Sub-orders start `pending_payment`.
- For `cod`: `payment_url` and `expires_at` are `null`; sub-orders start `confirmed`.

Errors:

- 403 `email_unverified`.
- 404: `address_id` is not the caller's.
- 409 `checkout_failed`: refused. With no `fields` for a general refusal (store not accepting orders, stock gone while placing, COD above the limit, three open COD orders already, voucher or coin problem, total not above zero). When selected lines are already unbuyable the answer carries `fields` keyed by variant id:
  ```json
  { "ok": false, "error": { "code": "checkout_failed", "message": "Some selected items can no longer be bought.", "fields": { "5501": ["An item in your cart is no longer available."] } } }
  ```
- 409 `purchasing_disabled`: buying is off.
- 422: field validation, or an invalid `Idempotency-Key`.
- 429: more than 5 placements per hour.

---

### 6.8 Orders, returns and reviews

All order endpoints are scoped to the caller's own orders. Another buyer's sub-order is a 404. The unit is the **sub-order** (one shop's part of an order); the `{subOrder}` path parameter is the sub-order's numeric `id`.

#### GET /orders

Auth: signed in · 10 per page, newest first. Query: `bucket` (optional: `to-pay`, `to-ship`, `to-receive`, `completed`, `cancelled`, `return-refund`), `page`.

Success **200**: list of sub-orders (list form, section 6.0) with `meta` = `{"page", "per_page", "total", "last_page", "bucket"}` (`bucket` echoes the filter or `null`). Errors: 422 for an unknown bucket.

#### GET /orders/buckets

Auth: signed in. Tab headers with counts.

```json
{ "ok": true, "data": [ { "key": "to-pay", "label": "To Pay", "count": 1 }, { "key": "to-ship", "label": "To Ship", "count": 2 }, { "key": "to-receive", "label": "To Receive", "count": 0 }, { "key": "completed", "label": "Completed", "count": 14 }, { "key": "cancelled", "label": "Cancelled", "count": 1 }, { "key": "return-refund", "label": "Return/Refund", "count": 0 } ] }
```

`label` is localised. Bucket meaning is in section 8.

#### GET /orders/quick-status

Auth: signed in. The four account-dashboard shortcuts.

```json
{ "ok": true, "data": [ { "key": "to-pay", "label": "To Pay", "count": 1 }, { "key": "to-ship", "label": "To Ship", "count": 2 }, { "key": "to-receive", "label": "To Receive", "count": 0 }, { "key": "completed", "label": "Completed", "count": 14 } ] }
```

Note this counts by sub-order **status**, so `to-pay` here counts every `pending_payment` sub-order, while `GET /orders/buckets` `to-pay` counts only those still payable (section 8).

#### GET /orders/{subOrder}

Auth: signed in · Path `subOrder` = sub-order id (digits only; a non-numeric value does not match any route). Success **200**: the sub-order in **detail form** (section 6.0). Errors: 404.

#### GET /orders/{orderNo}/payment

Auth: signed in · Path `orderNo` = the parent order number (string) from checkout, **not** a sub-order id. See section 7 for how to use it.

```json
{
  "ok": true,
  "data": {
    "order_no": "ORD-0000-0000",
    "method": "ipay88",
    "status": "pending",
    "paid": false,
    "attempt_status": "failed",
    "expires_at": "2026-12-09T09:30:00+00:00",
    "retry_url": "https://halalbizs.com/app/pay/ORD-0000-0000?expires=1796806200&signature=…",
    "total_sen": 3380,
    "sub_orders": [ { "id": 9101, "sub_order_no": "SO-0000-0000-A", "store": { "id": 77, "name": "Dapur Mak Ngah" }, "status": "pending_payment" } ]
  }
}
```

- `status` is the order's payment status: `pending`, `paid`, `failed`, `expired`, `refunded`, `cancelled`.
- `paid` is `status == "paid"`.
- `attempt_status` is the latest gateway attempt: `pending`, `success`, `failed`, `expired`, or `null` when no attempt exists (COD, or never opened). A failed attempt leaves the order payable, so `status` alone cannot tell the buyer their try failed.
- `retry_url` is a fresh 15-minute signed hand-off URL **only while the order can still be paid online** (online method, `status` is `pending`, not past `expires_at`); otherwise `null`.

Errors: 404 (unknown order number, or not the caller's).

#### POST /orders/{subOrder}/cancel

Auth: signed in · Path `subOrder` = id.

| Field | Type | Rules |
|---|---|---|
| `reason` | string | optional, max 255 |

Behaviour depends on the state:

- **Unpaid online order** (sub-order `pending_payment` and the order still payable): cancels **every** `pending_payment` sub-order of that order at once (there is no partial cancel before payment). The order's payment status becomes `cancelled`; stock and coins are returned.
- **Paid and `confirmed`** (not yet packed): cancels that sub-order; if it was paid, a refund is started automatically.
- Any other status: refused.

Success **200** with the sub-order in detail form. Errors: **409 `invalid_transition`** ("This order can no longer be changed that way."); 404; 422.

#### POST /orders/{subOrder}/confirm-received

Auth: signed in · Path `subOrder` = id. No body. Moves a `delivered` sub-order to `completed` (the buyer confirms receipt).

Success **200** with the sub-order in detail form. Errors: **409 `invalid_transition`** ("Only a delivered order with no open return can be marked received."); 404. A second tap on an already completed order is refused with the same 409.

#### GET /return-reasons

Auth: signed in. Active return reasons, for the return form.

```json
{ "ok": true, "data": [ { "id": 1, "label": "Item damaged" }, { "id": 2, "label": "Wrong item received" } ] }
```

#### POST /orders/{subOrder}/return

Auth: signed in · Path `subOrder` = id · **multipart/form-data** (photos).

| Field | Type | Required | Rules |
|---|---|---|---|
| `reason_id` | integer | yes | an active reason from `GET /return-reasons` |
| `note` | string | no | max 1000 |
| `photos[]` | image files | no | up to 5 files, each an image up to 2 MB |

A return can be requested only when the sub-order is `delivered` or `completed`, still inside the return window (set at delivery; the `can.return` flag says so), and no request exists yet (one per sub-order). The sub-order moves to `return_requested` and the seller is notified.

Success **201**:

```json
{ "ok": true, "data": { "id": 88, "status": "requested", "reason": "Item damaged", "created_at": "2026-12-09T08:00:00+00:00" } }
```

Errors: **409 `return_not_allowed`** ("This order is no longer eligible for a return."); 404; 422 (`fields.reason_id`, `fields.photos`, `fields.photos.0`).

#### POST /orders/{subOrder}/review

Auth: signed in · Limiter: `api` and `api-review` (3 per minute per user) · Path `subOrder` = id · JSON or multipart.

Rate the items of a **completed** sub-order, and optionally the seller.

| Field | Type | Required | Rules |
|---|---|---|---|
| `items` | array | yes | at least one |
| `items[i].order_item_id` | integer | yes | an item of this sub-order (`items[].id` in the sub-order) |
| `items[i].rating` | integer | yes | 1 to 5 |
| `items[i].body` | string | no | 10 to 2000 characters when sent |
| `items[i].photos[]` | image files | no | up to 5, each an image up to 4 MB (multipart) |
| `seller_rating` | integer | no | 1 to 5 |
| `seller_comment` | string | no | max 500 |

Success **201** with the sub-order in detail form (`items[].reviewed` is now true).

Errors: 422 `validation_failed` (for example "You can rate this order once it is completed.", "You already reviewed this item."; field errors under `fields.items.0.rating` and so on); 404; 429.

---

### 6.9 Wishlist

#### GET /wishlist

Auth: signed in. Saved products, newest saved first, as product cards. **Not paginated.** `{"ok": true, "data": [ …product cards… ]}`.

#### POST /wishlist/{product}

Auth: signed in · Path `product` = the product's numeric **id** (not the slug). Toggles: saves if not saved, removes if saved.

Success **200** `{"ok": true, "data": {"wishlisted": true}}`. Errors: 404 when the product is not live **and** not already in the wishlist (a saved product that went offline can still be removed).

---

### 6.10 Notifications

#### GET /notifications

Auth: signed in · 20 per page, newest first.

```json
{
  "ok": true,
  "data": [ { "id": "9f2b7c1e-0000-4000-8000-000000000001", "type": "OrderShipped", "message": "Your order has shipped", "detail": "SO-0000-0000-A", "url": "https://halalbizs.com/account/orders/9101", "app_url": "/orders/9101", "read_at": null, "created_at": "2026-12-09T07:00:00+00:00" } ],
  "meta": { "page": 1, "per_page": 20, "total": 1, "last_page": 1, "unread": 1 }
}
```

`id` is a UUID string. `type` is the notification class name (not a stable contract; use it only for icons). `app_url` is the in-app route for the web `url`, or `null`. `meta.unread` is the total unread count.

#### POST /notifications/{id}/read

Auth: signed in · Path `id` = notification UUID. Success **200** `{"ok": true, "data": null}`. Errors: 404.

#### POST /notifications/read-all

Auth: signed in. Success **200** `{"ok": true, "data": null}`.

---

### 6.11 Chat

Buyer and seller messaging over conversations. The caller is the `buyer` on conversations they opened and the `seller` on conversations with their own approved store. Anyone else gets 404.

**Conversation summary** (used below):

```json
{
  "id": 612,
  "side": "buyer",
  "store": { "id": 77, "slug": "dapur-mak-ngah", "name": "Dapur Mak Ngah", "logo": null },
  "buyer": { "name": "Aina Rahman" },
  "last_message": { "body": "Is it still available?", "at": "2026-12-09T06:30:00+00:00", "side": "buyer" },
  "unread_count": 0,
  "product": null
}
```

`side` is the caller's side. `product` is a chip `{"id", "slug", "name", "thumb"}` for the product the last message was about, or `null`.

#### GET /conversations

Auth: signed in. All of the caller's conversations (buyer side, plus seller side when they own an approved store), most recent activity first. **Not paginated.** `{"ok": true, "data": [ …summary… ]}`.

#### POST /conversations

Auth: signed in. Opens (or returns the existing) conversation with a shop.

| Field | Type | Required | Rules |
|---|---|---|---|
| `store_id` | integer | yes | an approved store |
| `product_id` | integer | no | a live product of that store; an unmatched id is silently ignored |

Success **201** `{"ok": true, "data": { …summary…, "product": {…} or null }}`. The status is 201 even when the conversation already existed. Errors: 404 (store not approved); 422 `fields.conversation` ("You can't chat with your own shop.").

#### GET /conversations/{conversation}

Auth: signed in · Path `conversation` = id. The thread, **newest message first** (page 1 is the latest), 30 per page. Reading it marks the caller's side as read.

```json
{
  "ok": true,
  "data": [ { "id": 9001, "side": "seller", "body": "Yes, in stock.", "product": null, "created_at": "2026-12-09T06:35:00+00:00" } ],
  "meta": { "page": 1, "per_page": 30, "total": 2, "last_page": 1, "conversation": { …summary… } }
}
```

Errors: 404.

#### POST /conversations/{conversation}/messages

Auth: signed in · Limiter: `api` and `api-chat` (30 per minute per user) · Path `conversation` = id.

| Field | Type | Required | Rules |
|---|---|---|---|
| `body` | string | yes | up to 2000 characters |
| `product_id` | integer | no | context chip: only a live product of this conversation's store is attached, otherwise ignored |

Success **201** `{"ok": true, "data": {"id": 9002, "side": "buyer", "body": "Thanks!", "product": null, "created_at": "…"}}`. Errors: 404; 422 (`fields.body`); 429.

There is no push of new messages through the API itself: poll `GET /conversations` (watch `unread_count` and `last_message`) or rely on push notifications to the registered device.

---

### 6.12 Coins

Loyalty coins are a count, not money.

#### GET /coins

Auth: signed in · 20 ledger rows per page. 404 when the coins feature is switched off.

```json
{
  "ok": true,
  "data": {
    "balance": 120,
    "lifetime_earned": 340,
    "streak": 3,
    "can_check_in": false,
    "expiring_at": "2027-03-01T00:00:00+00:00",
    "ledger": [ { "id": 8801, "type": "checkin", "type_label": "Daily check-in", "amount": 5, "note": "Daily check-in — day 3", "created_at": "2026-12-09T01:00:00+00:00" } ]
  },
  "meta": { "page": 1, "per_page": 20, "total": 14, "last_page": 1 }
}
```

`ledger[].type` is one of `earn` (order completion), `checkin`, `spin`, `refund`, `adjustment`, `redeem` (spent at checkout), `expire`. `amount` is positive for credits and negative for debits. `expiring_at` is when the soonest-expiring coins lapse, or `null`.

#### POST /coins/check-in

Auth: signed in. One check-in per Malaysia calendar day; the reward follows a 7-day cycle. 404 when coins are off.

Success **200** `{"ok": true, "data": {"coins": 5, "streak": 4, "day": 4}}` (`coins` = reward credited, `day` = position in the 7-day cycle).

Errors: **409 `already_checked_in`** ("You have already checked in today.").

---

### 6.13 Seller centre

Every route in this section needs: signed in, verified email, the `seller` role and an approved store (403 `email_unverified`, `store_suspended` or `seller_required` otherwise; section 2.5). The store is taken from the token's user. Every record lookup goes through the store, so another shop's id is a plain 404. Status-changing actions go through the same services as the website; a refused state change is **409 `invalid_transition`** carrying the service's own message.

**Seller order** (`SellerOrderResource`)

```json
{
  "id": 9101,
  "sub_order_no": "SO-0000-0000-A",
  "order_no": "ORD-0000-0000",
  "status": "processing",
  "status_label": "Processing",
  "placed_at": "2026-12-08T04:10:00+00:00",
  "buyer": { "name": "Aina Rahman", "phone": "+60123456789" },
  "address": { "recipient_name": "Aina Rahman", "phone": "+60123456789", "line1": "12 Jalan Contoh 3/4", "line2": null, "postcode": "50450", "city": "Kuala Lumpur", "state": "Kuala Lumpur", "country": "MY" },
  "buyer_note": "Please pack separately",
  "items": [ { "id": 15001, "product_id": 1201, "name": "Kampung Sambal Belacan 200g", "variant_name": "200 g", "qty": 2, "unit_price_sen": 1290, "line_total_sen": 2580, "product_image": null } ],
  "subtotal_sen": 2580,
  "shipping_sen": 800,
  "discount_sen": 0,
  "tax_sen": 0,
  "total_sen": 3380,
  "commission_rate": "5.00",
  "commission_sen": 129,
  "commission_settled": false,
  "payment": { "method": "ipay88", "status": "paid" },
  "tracking": { "courier": null, "no": null, "url": null, "status": null },
  "return_request": null,
  "history": [ { "status": "confirmed", "from": "pending_payment", "at": "2026-12-08T04:12:00+00:00", "actor": "system", "note": null } ],
  "shipped_at": null,
  "delivered_at": null,
  "completed_at": null,
  "cancelled_at": null
}
```

Notes: `items` and `address` are purchase-time snapshots. `commission_sen` before completion is the amount the ledger will book, and `commission_settled` is false until it is stamped. `history` appears only on the detail endpoints and action responses, not in the list. `return_request`, when present: `{"id", "status" (requested|accepted|disputed|escalated|refunded|rejected), "status_label", "reason", "description", "respond_by"}` (`respond_by` = the seller's deadline).

#### GET /seller/dashboard

Auth: seller.

```json
{
  "ok": true,
  "data": {
    "today_sales_sen": 12900,
    "today_orders": 4,
    "orders_by_status": { "pending_payment": 0, "confirmed": 3, "processing": 1, "shipped": 2, "delivered": 0, "completed": 40, "cancelled": 2, "return_requested": 0, "returned": 0, "refunded": 0 },
    "to_ship": 4,
    "live_products": 24,
    "low_stock": 2,
    "available_sen": 154300,
    "held_sen": 3380,
    "pending_sen": 8700,
    "recent_orders": [ { "id": 9101, "sub_order_no": "SO-0000-0000-A", "status": "processing" } ]
  }
}
```

`recent_orders` items are seller orders (shortened above). `today_*` use the Malaysia calendar day. `to_ship` = `confirmed` + `processing`.

#### GET /seller/couriers

Auth: seller. The couriers accepted by `ship`: `{"ok": true, "data": ["J&T Express", "Pos Laju", "DHL eCommerce", "Ninja Van", "City-Link", "GDEX"]}`. Any other courier is sent as `courier: "other"` with `courier_other`.

#### GET /seller/orders

Auth: seller · 15 per page, newest first · Query `status` (a sub-order status value; 422 if unknown), `page`. Success **200** list of seller orders with `meta`.

#### GET /seller/orders/{subOrder}

Auth: seller · Path `subOrder` = integer id of the store's sub-order. Success **200** seller order with `history`. 404 when not the store's.

#### POST /seller/orders/{subOrder}/pack

Auth: seller. No body. `confirmed` to `processing`. Success **200** with the seller order. Errors: 409 `invalid_transition`; 404.

#### POST /seller/orders/{subOrder}/ship

Auth: seller. `processing` to `shipped`; records tracking (and triggers courier and tracking-service hooks).

| Field | Type | Required | Rules |
|---|---|---|---|
| `courier` | string | yes | one of `GET /seller/couriers`, or `other` |
| `courier_other` | string | when `courier` = `other` | max 60 |
| `tracking_no` | string | yes | 6 to 64 characters |

Success **200** with the seller order. Errors: 409 `invalid_transition` (not in `processing`); 404; 422.

#### POST /seller/orders/{subOrder}/delivered

Auth: seller. No body. `shipped` to `delivered`. For cash-on-delivery orders the payment is settled at this step. Success **200** with the seller order. Errors: 409 `invalid_transition`; 404.

#### POST /seller/orders/{subOrder}/return/accept

Auth: seller. No body. Accepts the buyer's open return request. Success **200** with the seller order. Errors: 409 `invalid_transition` ("This return request cannot be updated from its current state." and similar); 404.

#### POST /seller/orders/{subOrder}/return/dispute

Auth: seller. Body: `reason` (required string, 10 to 1000 characters). Disputes the return. Success **200** with the seller order. Errors: 409 `invalid_transition`; 404; 422.

#### POST /seller/orders/{subOrder}/return/received

Auth: seller. No body. Marks the returned goods as received by the seller (return flow continues to a refund). Success **200** with the seller order. Errors: 409 `invalid_transition`; 404.

**Seller product** (`SellerProductResource`, list form; the detail form adds the rest)

```json
{
  "id": 1201,
  "slug": "kampung-sambal-belacan-200g",
  "name": "Kampung Sambal Belacan 200g",
  "name_translations": { "en": "Kampung Sambal Belacan 200g", "ms": "Sambal Belacan Kampung 200g" },
  "status": "live",
  "status_label": "Live",
  "category": { "id": 17, "name": "Sambal" },
  "thumb": "https://halalbizs.com/storage/media/1201/thumb.jpg",
  "price_sen": 1290,
  "sale_price_sen": null,
  "min_price_sen": 1290,
  "stock_total": 85,
  "variants_count": 1,
  "cod_enabled": true,
  "updated_at": "2026-12-08T04:00:00+00:00"
}
```

Detail form adds: `description`, `description_translations`, `condition` (`new`/`used`), `variants[]` (`id`, `options_label`, `sku`, `price_sen`, `sale_price_sen`, `stock`, `is_default`, `image`), `images[]` (`id`, `url`, `thumb`), `weight_grams`, `length_mm`, `width_mm`, `height_mm`, `sale_starts_at`, `sale_ends_at`, `published_at`, `blocked_reason` (why the halal publish policy would refuse going live now, or `null`). Product `status` values: `draft`, `pending_review`, `live`, `delisted`, `banned`.

#### GET /seller/products

Auth: seller · 20 per page, most recently updated first · Query `status` (a product status), `q` (name or SKU, max 100), `page`. Success **200** list of seller products with `meta`.

#### POST /seller/products

Auth: seller. Creates a **draft** product with one default variant. Body (JSON):

| Field | Type | Required | Rules |
|---|---|---|---|
| `name` | object | yes | `{"en": "…", "ms": "…", "vi": "…"}` |
| `name.en` | string | yes | max 255 |
| `name.ms`, `name.vi` | string | no | max 255 |
| `description` | object | no | same keys; each max 65 000 characters |
| `category_id` | integer | yes | an active **leaf** category (no active sub-categories) |
| `price_sen` | integer | yes | at least 1 |
| `sale_price_sen` | integer | no | at least 1 |
| `stock` | integer | yes | 0 or more |
| `sku` | string | no | max 64 |
| `weight_grams`, `length_mm`, `width_mm`, `height_mm` | integer | no | 0 or more |
| `cod_enabled` | boolean | no | |
| `variants` | | | **not allowed on create** |

Success **201** with the seller product (detail form). Add images, then publish. Errors: 422 (`fields.category_id` "Choose a category." / "Pick the most specific category — this one has sub-categories.").

#### GET /seller/products/{product}

Auth: seller · Path `product` = integer id. Success **200** seller product, detail form. 404 when not the store's.

#### PATCH /seller/products/{product}

Auth: seller · Path `product` = id. Any subset of the create fields (`name` needs `name.en` when sent), plus:

| Field | Type | Rules |
|---|---|---|
| `variants` | array | each element: `id` (required integer, an existing variant), and any of `price_sen` (min 1), `sale_price_sen` (min 1 or null), `stock` (min 0), `sku` (max 64) |

Success **200** with the detail form. Errors: 409 `invalid_transition` (the service's message) or `halal_blocked`; 404; 422.

#### POST /seller/products/{product}/images

Auth: seller · **multipart/form-data** · Path `product` = id.

| Field | Type | Required | Rules |
|---|---|---|---|
| `images[]` | image files | yes | each an image up to 4 MB; total images on the product at most 9 (including existing) |

Success **200** with the detail form. Errors: 422 (`fields.images` "A product can have up to 9 images — remove 2."); 404.

#### DELETE /seller/products/{product}/images/{media}

Auth: seller · Path `product` = id, `media` = the image `id` from the detail's `images[]`. Success **200** `{"ok": true, "data": null}`. 404 when not found.

#### POST /seller/products/{product}/publish

Auth: seller. No body. Makes the product live (or `pending_review` when the platform requires approval for new listings). Needs at least one image, a leaf category and a price above zero for every variant. Success **200** with the detail form (check `status`). Errors: 409 `invalid_transition` ("A banned product cannot be published."); 409 **`halal_blocked`** (the publish policy's reason); 422 (`fields.images`, `fields.price_sen`, `fields.category_id`).

#### POST /seller/products/{product}/delist

Auth: seller. No body. `live` to `delisted`. Success **200** with the detail form. Errors: 409 `invalid_transition` ("Only a live product can be delisted.").

#### POST /seller/products/{product}/relist

Auth: seller. No body. `delisted` back to `live` (or `pending_review`), through the same halal gate as publish. Success **200** with the detail form. Errors: 409 `invalid_transition` ("Only a delisted product can be relisted."), `halal_blocked`.

#### GET /seller/earnings

Auth: seller · 20 ledger entries per page (`meta` paginates the ledger).

```json
{
  "ok": true,
  "data": {
    "available_sen": 154300,
    "held_sen": 3380,
    "pending_sen": 8700,
    "paid_out_sen": 500000,
    "payout_min_sen": 5000,
    "open_payout": { "id": 31, "payout_no": "PO-0000-0000", "amount_sen": 100000, "status": "requested", "status_label": "Requested", "requested_at": "2026-12-08T02:00:00+00:00", "paid_at": null },
    "ledger": [ { "id": 7001, "type": "sale", "type_label": "Sale", "amount_sen": 3251, "reference": "SO-0000-0000-A", "sub_order_id": 9101, "status": "pending", "available_at": "2026-12-16T00:00:00+00:00", "created_at": "2026-12-09T03:00:00+00:00" } ],
    "payouts": [ { "id": 31, "payout_no": "PO-0000-0000", "amount_sen": 100000, "status": "requested", "status_label": "Requested", "requested_at": "2026-12-08T02:00:00+00:00", "paid_at": null } ]
  },
  "meta": { "page": 1, "per_page": 20, "total": 87, "last_page": 5 }
}
```

`open_payout` is the one payout in `requested` or `approved` status, else `null`. `payouts` is the latest 20 (not paged). Ledger `type`: `sale`, `commission`, `shipping`, `adjustment`, `payout`, `payout_reversal`, `cod_offset`, `boost`, `settlement`. Ledger `status`: `pending`, `available`, `paid_out`. Payout `status`: `requested`, `approved`, `paid`, `rejected`.

#### POST /seller/payouts

Auth: seller. Body: `amount_sen` (required integer, at least 1). Requests a payout of that amount.

Success **201** with the payout object (as in `open_payout`). Errors: **409 `payout_rejected`** ("Minimum payout is RM50.00.", "Only RM1,543.00 is available for payout.", "You already have a payout in progress."); 422.

#### GET /seller/store

Auth: seller. The seller's own store. The bank account number is masked to its last four digits; the full number never leaves the server.

```json
{
  "ok": true,
  "data": {
    "id": 77,
    "slug": "dapur-mak-ngah",
    "name": "Dapur Mak Ngah",
    "description": "Small-batch Malay pantry staples.",
    "state": "Selangor",
    "status": "approved",
    "status_label": "Approved",
    "holiday_mode": false,
    "logo": "https://halalbizs.com/storage/media/77/thumb.jpg",
    "banner": null,
    "shipping": { "mode": "flat", "flat_fee_sen": 800, "free_above_sen": 8000, "matrix": null },
    "bank": { "bank_name": "Maybank", "account_name": "Dapur Mak Ngah Sdn Bhd", "account_no": "********6789" },
    "seller_details": { "business_name": null, "registration_no": null, "business_address": null, "contact_phone": null, "contact_email": null },
    "created_at": "2025-06-10T03:00:00+00:00"
  }
}
```

`bank` is `null` when none is saved. `shipping.matrix` is an object of state name to fee in sen when `mode` is `matrix`.

#### PATCH /seller/store

Auth: seller. Any subset of (the shop **name** cannot be changed):

| Field | Type | Rules |
|---|---|---|
| `description` | string | max 2000, not blank |
| `state` | string | one of `states` from `GET /config` |
| `holiday_mode` | boolean | pauses new orders |
| `shipping_mode` | string | `flat` or `matrix` |
| `shipping_flat_fee_sen` | integer | 0 or more; **required when `shipping_mode` is `flat`** |
| `shipping_matrix` | object | **required when `shipping_mode` is `matrix`**: a fee in sen (0 or more) for **every** state in the `states` list |
| `free_shipping_over_sen` | integer or null | 0 or more |
| `bank` | object | `bank_name` (exactly one of: Maybank, CIMB, Public Bank, RHB, Bank Islam, Hong Leong, AmBank), `account_name` (max 120), `account_number` (8 to 17 digits, no spaces or dashes), all required together |
| `current_password` | string | **required when the bank details actually change**; must match the current password |
| `business_name` | string | max 120, optional |
| `registration_no` | string | max 40; can be set only while empty (later changes need support) |
| `business_address` | string | max 300 |
| `contact_phone` | string | 7 to 20 characters, digits, spaces, dashes, optional leading `+` |
| `contact_email` | string | valid email, max 120 |

Success **200** with the store. A bank change sends the owner a security notification. Errors: 422 (`fields.shipping_matrix` "Enter a fee for Sabah."; `fields.current_password`; `fields.registration_no`; and so on).

#### POST /seller/store/logo

Auth: seller · **multipart/form-data** · Field `logo` (required image, up to 2 MB). Replaces the previous logo. Success **200** with the store. Errors: 422.

#### POST /seller/store/banner

Auth: seller · **multipart/form-data** · Field `banner` (required image, up to 4 MB). Replaces the previous banner. Success **200** with the store.

#### GET /seller/reviews

Auth: seller · 10 per page, newest first. The shop's review inbox.

```json
{
  "ok": true,
  "data": [ { "id": 3301, "rating": 5, "body": "Pedas dan sedap.", "buyer_name": "Nurul A.", "product": { "id": 1201, "name": "Kampung Sambal Belacan 200g", "thumb": null }, "photos": [], "is_hidden": false, "created_at": "2026-12-01T10:00:00+00:00", "reply": null, "can_reply": true } ],
  "meta": { "page": 1, "per_page": 10, "total": 1, "last_page": 1 }
}
```

`reply`, when present: `{"body", "at"}`. `can_reply` is false once the 24-hour reply window has passed.

#### POST /seller/reviews/{review}/reply

Auth: seller · Path `review` = review id of the store's own review. Body: `body` (required string, 5 to 1000 characters). One reply per review; it can be edited for 24 hours after the first reply (edits do not extend the window).

Success **200** with the review (as above, `reply` filled). Errors: **409 `reply_locked`** ("Replies lock 24 hours after posting."); 404; 422.

---

## 7. Payment flow for apps

HalalBizs takes online payment through the **iPay88** gateway (FPX, card, e-wallet) and also supports cash on delivery. The app never talks to the gateway and never holds gateway keys. It opens a URL that the API hands out, then asks the API what happened.

### 7.1 The flow, step by step

1. **Quote (optional).** `POST /checkout/quote` with the address and `payment_method`. Offer only methods whose `payment_methods[].available` is true.
2. **Place.** `POST /checkout/place` with an `Idempotency-Key`. The response has `order_no`, `sub_orders[]`, and for `ipay88` a `payment_url` and `expires_at`. Sub-orders are `pending_payment`; the order's payment status is `pending`.
3. **Hand off.** Open `payment_url` in an in-app browser or the system browser. The URL is **signed and valid for 15 minutes** (`/app/pay/{order_no}?…signature…`); the signature is the only authentication, there is no session. Opening it creates (or reuses) a payment attempt with reference `<order_no>-<n>` and forwards the buyer to the gateway's page (or to a built-in simulator on a test environment that has no gateway configured).
4. **Return.** After paying (or cancelling) the buyer lands on the app's return page (`/app/pay/{order_no}/return`, a signed URL good for 24 hours; the gateway may reach it by GET or POST). It shows "Payment submitted" and immediately redirects to the deep link **`halalbizs://pay/<order_no>`**, which brings the app forward and closes the browser sheet. For an order that is no longer payable (already paid, cancelled or expired) the same page says so and still offers the deep link. Register that URL scheme if you build your own client.
5. **Ask the API.** On the deep link (or when the browser is closed, or the app returns to the foreground) call `GET /orders/{order_no}/payment` and **poll** it every few seconds until `paid` is `true`, or `status` leaves `pending`, or `expires_at` passes. Payment confirmation reaches the server through a separate **server-to-server callback from iPay88**, which the server re-checks with a requery before marking the order paid. The return page only displays text; it changes nothing. Allow for a delay of seconds, occasionally longer.
6. **Done.** When `paid` is true the sub-orders move from `pending_payment` to `confirmed` (fetch them with `GET /orders` or `GET /orders/{subOrder}`).

### 7.2 Payment status values

`GET /orders/{orderNo}/payment` returns the order's payment `status`:

| `status` | Meaning |
|---|---|
| `pending` | Waiting for payment (online), within the window, or cash on delivery before delivery. |
| `paid` | Payment confirmed by the gateway callback (online) or settled at delivery (COD). |
| `failed` | A payment failure recorded on the order. **UNVERIFIED:** which code path sets the order-level `failed`; gateway failures seen in the code mark the *attempt* failed and leave the order `pending`. |
| `expired` | The payment window closed unpaid. The system cancelled the unpaid sub-orders ("Payment window closed"), restocked, and notified the buyer. |
| `cancelled` | The buyer (or the system) cancelled the order before paying (`POST /orders/{subOrder}/cancel`). All its unpaid sub-orders are cancelled. |
| `refunded` | Refunded. |

`attempt_status` describes only the latest gateway attempt (`pending`, `success`, `failed`, `expired`, or `null`).

### 7.3 Retry, expiry, cancel

- **Failed or abandoned attempt.** The order stays payable until `expires_at`. `retry_url` is a new 15-minute signed URL; opening it starts a new attempt (`<order_no>-2`, and so on). While `retry_url` is `null` the order cannot be paid online any more.
- **Expiry.** `expires_at` = placement time plus the unpaid-expiry setting (seeded as 60 minutes). A job runs every minute; shortly after `expires_at` it cancels the unpaid sub-orders and sets payment `status` to `expired`. Between `expires_at` and that sweep the order is not payable (`retry_url` is `null`), and the sub-order's `status_label` reads "Payment expired" while `status` is still `pending_payment`.
- **Buyer cancel.** `POST /orders/{subOrder}/cancel` on an unpaid online order cancels all its `pending_payment` sub-orders, sets payment `status` to `cancelled`, restocks, and returns any redeemed coins. If a payment success then arrives late from the gateway for a cancelled order, the server does **not** mark it paid; the code treats it as needing a manual refund through the gateway portal.
- **COD.** No `payment_url`, no `expires_at`; sub-orders start `confirmed`; payment stays `pending` until the seller marks the sub-order delivered, which settles it. A buyer may hold at most 3 open COD orders at once, and COD is refused above `cod.max_order_sen` from `GET /config`.

### 7.4 What the client must NOT assume

- **Do not treat the return page, the deep link, or the browser closing as "paid".** Only `GET /orders/{orderNo}/payment` with `paid: true` (or a sub-order `payment.status` of `paid`) means paid.
- **Do not assume the order is `confirmed` immediately.** Poll; expect a delay.
- **Do not reuse a `payment_url`.** It lives 15 minutes. Always read a fresh `retry_url` from the payment endpoint.
- **Do not guess a retry is possible.** Use `retry_url` being non-null, not the status text.
- **Do not branch on `status_label` or any `*_label`.** They are localised display strings; use `status` and the `can` flags.
- **`status` alone does not say the last try failed.** A failed attempt leaves the order `pending`. Read `attempt_status`.
- **Do not place twice.** If the response to `POST /checkout/place` is lost, retry with the **same** `Idempotency-Key`. The server replays the first order. Placement is also limited to 5 per hour.
- **Do not call the gateway callback URLs** (`/payments/ipay88/response`, `/payments/ipay88/backend`). They exist for iPay88 only and are signature-checked. They are internal, not for integrators.
- **Amounts are MYR sen.** Never convert or apply your own rounding.

---

## 8. Order and sub-order statuses

An **order** is one checkout; it has one payment method and payment status, and holds one **sub-order** per shop. Fulfilment status lives on the sub-order.

### 8.1 Sub-order `status`

| Value | Meaning | Next states the platform allows |
|---|---|---|
| `pending_payment` | Online order placed, not yet paid. | `confirmed`, `cancelled` |
| `confirmed` | Paid (online), or placed (COD). Waiting for the seller. | `processing`, `cancelled` |
| `processing` | Seller is packing. | `shipped`, `cancelled` |
| `shipped` | Handed to a courier (tracking set). | `delivered`, `refunded` |
| `delivered` | Delivered; the buyer may confirm, return, or wait for auto-completion. | `completed`, `return_requested` |
| `completed` | Done (buyer confirmed, or completed automatically). Still returnable inside the return window. | `return_requested` |
| `cancelled` | Cancelled. Terminal. | none |
| `return_requested` | The buyer opened a return. | `returned`, `refunded`, `delivered`, `completed` |
| `returned` | The returned goods were received by the seller. | `refunded` |
| `refunded` | Refunded. Terminal. | none |

(The "next states" column is the platform's transition table in `SubOrderStatusService`; most of these moves are made by the seller, admin or system, not the buyer.)

### 8.2 What a buyer client can trigger

| Action | Endpoint | Allowed when | Result |
|---|---|---|---|
| Cancel (unpaid) | `POST /orders/{subOrder}/cancel` | `pending_payment` and the order is still payable online | **every** unpaid sub-order of the order becomes `cancelled`; payment `cancelled` |
| Cancel (paid, not packed) | `POST /orders/{subOrder}/cancel` | `confirmed` only (once packing starts the buyer can no longer cancel) | sub-order `cancelled`; refunded if it was paid |
| Confirm received | `POST /orders/{subOrder}/confirm-received` | `delivered` and no open return | `completed` |
| Request a return | `POST /orders/{subOrder}/return` | `delivered` or `completed`, inside the return window, no existing request | `return_requested` |
| Review | `POST /orders/{subOrder}/review` | `completed` | review stored (status unchanged) |

The `can` object on each sub-order (`cancel`, `confirm_received`, `return`, `review`) is computed by the server with these rules. Use it.

Sellers drive `confirmed` to `processing` (`pack`), `processing` to `shipped` (`ship`), `shipped` to `delivered` (`delivered`), and answer returns (`return/accept`, `return/dispute`, `return/received`). Payment confirmation and expiry are system actions. The return window length is an admin setting; the platform stamps the window end at delivery. The platform also stamps an auto-completion date at delivery. **UNVERIFIED:** the scheduled job that performs the auto-completion was not read for this guide.

### 8.3 Return request `status`

`requested` (buyer opened it), `accepted` (seller accepted), `disputed` (seller disputed), `escalated` (sent to the platform), `refunded`, `rejected`.

### 8.4 Order buckets (`GET /orders?bucket=`)

| `bucket` | Contains |
|---|---|
| `to-pay` | `pending_payment` sub-orders of **online** orders whose payment is `pending` and not past `expires_at` |
| `to-ship` | `confirmed`, `processing` |
| `to-receive` | `shipped`, `delivered` |
| `completed` | `completed` |
| `cancelled` | `cancelled` |
| `return-refund` | `return_requested`, `returned`, `refunded` |

A lapsed-but-unswept unpaid sub-order is in no bucket (it appears only in the unfiltered list). `GET /orders/quick-status` instead counts every `pending_payment` sub-order under `to-pay`.

### 8.5 Order payment method and status

`payment.method`: `ipay88` (online payment) or `cod` (cash on delivery). `payment.status`: see 7.2.

---

## 9. Outbound webhooks

**Registered integrators cannot create these through the API.** The platform does send signed outbound webhooks (code: `WebhookDispatcher`, `SendWebhookJob`, `DispatchOrderWebhooks`), but `routes/api.php` has no route to create or manage a subscription, and no web screen for it was found in `routes`, `app/Livewire` or `resources`. **UNVERIFIED:** how a subscription is registered today (it appears to be a database row set up by the operator). Ask the HalalBizs operator to register your endpoint. Everything below is the delivery contract once a subscription exists.

**Subscriptions.** A subscription has an HTTPS `url`, a signing `secret`, a list of `events`, an active flag, and an optional store. A subscription with **no store** is platform-wide; one with a store only hears that store's sub-order events.

**Events.**

| Event | When | Delivered to |
|---|---|---|
| `order.paid` | An order's payment is confirmed | platform-wide subscriptions only |
| `sub_order.<status>` (for example `sub_order.shipped`, `sub_order.delivered`, `sub_order.cancelled`) | A sub-order moves to that status; `<status>` is any sub-order status value (section 8.1) | platform-wide subscriptions, and the subscriptions of the sub-order's store |

**Request.** `POST <url>` with `Content-Type: application/json`, no redirects followed, 10-second timeout.

Headers:

| Header | Value |
|---|---|
| `X-Webhook-Event` | the event name, for example `order.paid` |
| `X-Webhook-Signature` | lowercase hex HMAC-SHA256 of the **raw request body** using the subscription secret |
| `X-Webhook-Id` | a stable id for the logical event (the dedupe key below, for example `order.paid:ORD-0000-0000`); identical on every retry |

Body: `{"event": "<name>", "data": { … }}`.

`order.paid` data:

```json
{ "event": "order.paid", "data": { "order_no": "ORD-0000-0000", "user_id": 4821, "grand_total_sen": 3380, "payment_method": "ipay88", "paid_at": "2026-12-09T08:40:00+00:00" } }
```

`sub_order.<status>` data:

```json
{ "event": "sub_order.shipped", "data": { "sub_order_no": "SO-0000-0000-A", "order_no": "ORD-0000-0000", "status": "shipped", "total_sen": 3380, "tracking_no": "JT0000000000" } }
```

(`tracking_no` is null before shipping.)

**Verifying the signature.** Compute `hex(HMAC_SHA256(secret, raw_body))` on the exact bytes received, before any JSON parsing, and compare with `X-Webhook-Signature` using a constant-time comparison. The signature does not include a timestamp, so also deduplicate on `X-Webhook-Id` to ignore replays.

**Delivery and retries.**

- Any non-2xx answer (or timeout) is retried. Up to **5 attempts** in total, with waits of 10 s, 30 s, 2 min and 10 min between them. After the last failure the delivery is logged as lost and is not retried automatically.
- A **redirect** answer (3xx) is never followed and counts as a permanent failure (no retries).
- The URL must be `https` in production, must not be `localhost`, and must resolve only to public addresses (private, loopback, link-local and metadata ranges are refused, re-checked at send time). A refused URL is a permanent failure.
- Delivery is **at most once per subscription per logical event once it has succeeded**: the platform records a success key (`order.paid:<order_no>`, `sub_order.<status>:<sub_order_no>`) and skips a repeat of the same event for that subscription. A delivery that fails every attempt records nothing, so a later re-fire of the same event can deliver again.
- Order of delivery across events is not guaranteed. Make handlers idempotent.

---

## 10. Quick start

Placeholders: `<your-token>` is the `token` from login or register; `<idempotency-key>` is any new 8 to 64 character value you generate per checkout attempt.

```bash
BASE=https://halalbizs.com/api/v1

# 1. Register (or log in) and keep the token
curl -s -X POST "$BASE/auth/register" \
  -H "Accept: application/json" -H "Content-Type: application/json" \
  -d '{"name":"Aina Rahman","email":"user@example.com","password":"<a-strong-password>","password_confirmation":"<a-strong-password>","device_name":"curl on my laptop","terms":true}'

curl -s -X POST "$BASE/auth/login" \
  -H "Accept: application/json" -H "Content-Type: application/json" \
  -d '{"email":"user@example.com","password":"<a-strong-password>","device_name":"curl on my laptop"}'
# 200 -> data.token.  202 -> data.two_factor.challenge: POST /auth/two-factor with {"challenge","code","device_name"}.
# New accounts must open the verification email link before checkout works.

# 2. Browse products (no token needed). Note: no "ok" key on this endpoint.
curl -s "$BASE/products?sort=top&page=1" -H "Accept: application/json" -H "Accept-Language: ms"
curl -s "$BASE/products/kampung-sambal-belacan-200g" -H "Accept: application/json"
curl -s "$BASE/search?q=sambal&certifier[]=JAKIM" -H "Accept: application/json"

# 3. Add a variant to the cart (variant id from the product's variants[].id)
curl -s -X POST "$BASE/cart/items" \
  -H "Accept: application/json" -H "Content-Type: application/json" \
  -H "Authorization: Bearer <your-token>" \
  -d '{"variant_id":5501,"qty":2}'

# 4. Add an address (once)
curl -s -X POST "$BASE/addresses" \
  -H "Accept: application/json" -H "Content-Type: application/json" \
  -H "Authorization: Bearer <your-token>" \
  -d '{"recipient_name":"Aina Rahman","phone":"+60123456789","line1":"12 Jalan Contoh 3/4","postcode":"50450","city":"Kuala Lumpur","state":"Kuala Lumpur"}'

# 5. Quote, then place (verified email needed)
curl -s -X POST "$BASE/checkout/quote" \
  -H "Accept: application/json" -H "Content-Type: application/json" \
  -H "Authorization: Bearer <your-token>" \
  -d '{"address_id":301,"payment_method":"ipay88"}'

curl -s -X POST "$BASE/checkout/place" \
  -H "Accept: application/json" -H "Content-Type: application/json" \
  -H "Authorization: Bearer <your-token>" \
  -H "Idempotency-Key: <idempotency-key>" \
  -d '{"address_id":301,"payment_method":"ipay88"}'
# 201 -> data.payment_url: open it in a browser to pay (section 7).

# 6. After the buyer returns, poll until "paid": true
curl -s "$BASE/orders/ORD-0000-0000/payment" \
  -H "Accept: application/json" -H "Authorization: Bearer <your-token>"

# 7. Follow the order
curl -s "$BASE/orders?bucket=to-ship" \
  -H "Accept: application/json" -H "Authorization: Bearer <your-token>"
```

Sign out: `curl -s -X POST "$BASE/auth/logout" -H "Accept: application/json" -H "Authorization: Bearer <your-token>"`.

---

## 11. Route index

Every route registered under `/api` (from `php artisan route:list --path=api`, 95 routes), with the section that documents it. `PUT|PATCH` is one route.

| Method | Path | Auth | Section |
|---|---|---|---|
| POST | `/auth/forgot-password` | Public | 6.1 |
| POST | `/auth/login` | Public | 6.1 |
| POST | `/auth/logout` | Signed in | 6.1 |
| POST | `/auth/register` | Public | 6.1 |
| POST | `/auth/two-factor` | Public | 6.1 |
| POST | `/auth/verification/resend` | Signed in | 6.1 |
| GET | `/notifications` | Signed in | 6.10 |
| POST | `/notifications/read-all` | Signed in | 6.10 |
| POST | `/notifications/{id}/read` | Signed in | 6.10 |
| GET | `/conversations` | Signed in | 6.11 |
| POST | `/conversations` | Signed in | 6.11 |
| GET | `/conversations/{conversation}` | Signed in | 6.11 |
| POST | `/conversations/{conversation}/messages` | Signed in | 6.11 |
| GET | `/coins` | Signed in | 6.12 |
| POST | `/coins/check-in` | Signed in | 6.12 |
| GET | `/seller/couriers` | Seller | 6.13 |
| GET | `/seller/dashboard` | Seller | 6.13 |
| GET | `/seller/earnings` | Seller | 6.13 |
| GET | `/seller/orders` | Seller | 6.13 |
| GET | `/seller/orders/{subOrder}` | Seller | 6.13 |
| POST | `/seller/orders/{subOrder}/delivered` | Seller | 6.13 |
| POST | `/seller/orders/{subOrder}/pack` | Seller | 6.13 |
| POST | `/seller/orders/{subOrder}/return/accept` | Seller | 6.13 |
| POST | `/seller/orders/{subOrder}/return/dispute` | Seller | 6.13 |
| POST | `/seller/orders/{subOrder}/return/received` | Seller | 6.13 |
| POST | `/seller/orders/{subOrder}/ship` | Seller | 6.13 |
| POST | `/seller/payouts` | Seller | 6.13 |
| GET | `/seller/products` | Seller | 6.13 |
| POST | `/seller/products` | Seller | 6.13 |
| GET | `/seller/products/{product}` | Seller | 6.13 |
| PATCH | `/seller/products/{product}` | Seller | 6.13 |
| POST | `/seller/products/{product}/delist` | Seller | 6.13 |
| POST | `/seller/products/{product}/images` | Seller | 6.13 |
| DELETE | `/seller/products/{product}/images/{media}` | Seller | 6.13 |
| POST | `/seller/products/{product}/publish` | Seller | 6.13 |
| POST | `/seller/products/{product}/relist` | Seller | 6.13 |
| GET | `/seller/reviews` | Seller | 6.13 |
| POST | `/seller/reviews/{review}/reply` | Seller | 6.13 |
| GET | `/seller/store` | Seller | 6.13 |
| PATCH | `/seller/store` | Seller | 6.13 |
| POST | `/seller/store/banner` | Seller | 6.13 |
| POST | `/seller/store/logo` | Seller | 6.13 |
| GET | `/config` | Public | 6.2 |
| GET | `/help` | Public | 6.2 |
| GET | `/help/{article}` | Public | 6.2 |
| GET | `/home` | Public | 6.2 |
| GET | `/live` | Public | 6.2 |
| GET | `/live/{session}` | Public | 6.2 |
| GET | `/pages` | Public | 6.2 |
| GET | `/pages/{slug}` | Public | 6.2 |
| GET | `/categories` | Public | 6.3 |
| GET | `/products` | Public | 6.3 |
| GET | `/products/{product}` | Public | 6.3 |
| GET | `/products/{product}/questions` | Public | 6.3 |
| POST | `/products/{product}/questions` | Signed in | 6.3 |
| GET | `/products/{product}/related` | Public | 6.3 |
| GET | `/products/{product}/reviews` | Public | 6.3 |
| GET | `/recommended` | Public (optional token) | 6.3 |
| GET | `/search` | Public | 6.3 |
| GET | `/certificates/{number}` | Public | 6.4 |
| GET | `/me/followed-stores` | Signed in | 6.4 |
| GET | `/stores/{store}` | Public (optional token) | 6.4 |
| DELETE | `/stores/{store}/follow` | Signed in | 6.4 |
| POST | `/stores/{store}/follow` | Signed in | 6.4 |
| GET | `/stores/{store}/products` | Public | 6.4 |
| GET | `/addresses` | Signed in | 6.5 |
| POST | `/addresses` | Signed in | 6.5 |
| DELETE | `/addresses/{address}` | Signed in | 6.5 |
| PUT|PATCH | `/addresses/{address}` | Signed in | 6.5 |
| POST | `/devices` | Signed in | 6.5 |
| DELETE | `/devices/{token}` | Signed in | 6.5 |
| DELETE | `/me` | Signed in | 6.5 |
| GET | `/me` | Signed in | 6.5 |
| PATCH | `/me` | Signed in | 6.5 |
| PUT | `/me/password` | Signed in | 6.5 |
| POST | `/me/web-sign-in-link` | Signed in | 6.5 |
| GET | `/cart` | Signed in | 6.6 |
| POST | `/cart/items` | Signed in | 6.6 |
| DELETE | `/cart/items/{variant}` | Signed in | 6.6 |
| PATCH | `/cart/items/{variant}` | Signed in | 6.6 |
| POST | `/cart/select-all` | Signed in | 6.6 |
| POST | `/checkout/place` | Signed in + verified email | 6.7 |
| POST | `/checkout/quote` | Signed in + verified email | 6.7 |
| GET | `/orders` | Signed in | 6.8 |
| GET | `/orders/buckets` | Signed in | 6.8 |
| GET | `/orders/quick-status` | Signed in | 6.8 |
| GET | `/orders/{orderNo}/payment` | Signed in | 6.8 |
| GET | `/orders/{subOrder}` | Signed in | 6.8 |
| POST | `/orders/{subOrder}/cancel` | Signed in | 6.8 |
| POST | `/orders/{subOrder}/confirm-received` | Signed in | 6.8 |
| POST | `/orders/{subOrder}/return` | Signed in | 6.8 |
| POST | `/orders/{subOrder}/review` | Signed in | 6.8 |
| GET | `/return-reasons` | Signed in | 6.8 |
| GET | `/wishlist` | Signed in | 6.9 |
| POST | `/wishlist/{product}` | Signed in | 6.9 |

**Internal, not for integrators.** The routes outside `/api` that the app flow touches are described in section 7 only so a client can follow the payment hand-off (`/app/pay/{order_no}` and `/app/pay/{order_no}/return`, both signed URLs the API issues). The iPay88 callback URLs, courier tracking webhook receivers, the one-time web sign-in page (`/app/sign-in`) and the deploy hook are internal and are not part of this API. Apart from the server-to-server partner routes in section 12 (`/partner/hub/*`, shared key, not for apps), there are no internal or operations endpoints under `/api/v1`.

---

## 12. Partner: Muslim Hub

Server to server only. The Muslim Hub's API (`hub.weststar-globaltech.com`) links its signed-in users to HalalBizs accounts so a Hub user never types a HalalBizs password in the Hub, and the Hub app never calls `/auth/register` or `/auth/login`. Owner decision 2026-12-18 (Hub ruling L48-1). Code: `routes/api.php` (last group), `App\Http\Middleware\HubPartnerKey`, `App\Http\Controllers\Api\Partner\HubController`, `App\Services\HubPartnerLinker`.

**Auth.** `Authorization: Bearer <HUB_PARTNER_KEY>`. The key is the `.env` value `HUB_PARTNER_KEY` (read through `config('services.hub.partner_key')`), compared in constant time. A configured key that is empty or shorter than 32 characters refuses every call, so an unset `.env` keeps the routes closed. A wrong or missing key answers 401 `unauthenticated`. The same key is set on the Hub's API host.

**Rate limit.** `hub-partner`: 120 requests per minute per connection, checked before the key (a key guesser is slowed too). 429 as in section 3.

**Audit.** Every call writes one log line `hub-partner` with `hub_user_id`, `action` (`link`, `token`, `unlink`, or the route name on a refused key), `result` (`created`, `existing`, `issued`, `revoked`, `nothing_linked`, an error code, or `unauthorized`) and `halalbizs_user_id` when known. Never the key, a token or an email.

**Token.** Name `muslim-hub`, abilities `["buyer"]` (buyer-only, see 2.1), normal Sanctum lifetime (`SANCTUM_EXPIRATION`). One live `muslim-hub` token per account: every issue revokes the earlier `muslim-hub` tokens. Tokens the user created by signing in elsewhere are never touched.

**Account markers.** `users.hub_user_id` (the Hub user's public id, unique, cleared on unlink) and `users.source` (`muslim_hub` on accounts the Hub created, NULL otherwise). Migration `2026_12_18_090000_add_hub_link_to_users` (reversible).

### POST `/partner/hub/users/link`

Body:

| Field | Rules |
|---|---|
| `email` | required, email, max 255. Matched case-insensitively. |
| `name` | required, max 255. Used only when an account is created. |
| `hub_user_id` | required, 1 to 64 of `A-Z a-z 0-9 _ -`. |
| `email_verified_at` | required, date. The Hub has verified the address; a created account is marked verified with this time and no verification mail is sent. |
| `phone` | optional, max 30. Used only when an account is created. |

- No account with that email: one is created (role `buyer`, a random password nobody knows, `password_set_at` NULL so the bank form points to Forgot password, `source` `muslim_hub`). **201** `{"halalbizs_user_id", "token", "created": true}`.
- An account exists: it is linked as it is (password, roles, verification state unchanged). Admins and sellers may link; their token is still buyer-only. **200** with `"created": false`.
- **409** `account_suspended` (suspended account), `account_deleted` (deleted account), `hub_link_conflict` (that account is linked to another Hub user, or this Hub user to another account). No token.
- **422** `validation_failed` with `fields`.

```json
{ "ok": true, "data": { "halalbizs_user_id": 4821, "token": "<id>|<secret>", "created": true } }
```

### POST `/partner/hub/users/{hub_user_id}/token`

Re-issues the `muslim-hub` token (the Hub calls it after a HalalBizs 401), revoking the previous one. **200** `{"halalbizs_user_id", "token"}`; **404** `not_linked`; **409** `account_suspended` or `account_deleted`.

### DELETE `/partner/hub/users/{hub_user_id}/link`

Revokes the `muslim-hub` tokens and clears `hub_user_id`. Never deletes the HalalBizs account. Idempotent: **200** `{"revoked": <count>}` (0 when nothing is linked).

### Security note

HalalBizs trusts the Hub's email verification: a Hub user whose verified email matches an existing HalalBizs account gets a buyer token for that account without its password. The owner accepted this on 2026-12-18 by ordering background linking. Mitigations: a strong shared key (32+ characters, constant-time compare, refused when unset), buyer-only abilities (no seller centre, staff preview or seller web session), an audit line per call, revocation on unlink, and the `hub-partner` rate limit. An existing account's password and verification state are never changed by a link.

### Rollout (operator)

1. Merge the PR and deploy as usual.
2. Set `HUB_PARTNER_KEY` in the live `.env` (generate with `openssl rand -hex 32`; the same value goes to the Hub's API host).
3. `php artisan migrate --force` (adds `users.hub_user_id`, `users.source`).
4. `php artisan config:cache` and `php artisan route:cache`.

