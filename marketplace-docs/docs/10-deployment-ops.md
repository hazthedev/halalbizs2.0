# 10 — Deployment & Operations

## Environments
**local** (Herd/Sail, Meilisearch + Redis via Docker, Mailpit, iPay88 sandbox) → **staging** (small VPS, sandbox iPay88, robots noindex, seeded demo data, basic-auth gate) → **production**.

## Production topology (start)
One VPS, 4 vCPU / 8 GB, Ubuntu 24.04 — Nginx, PHP-FPM 8.4 (opcache, `pm.max_children` tuned), MySQL 8 (dedicated 2–4 GB buffer pool), Redis, Meilisearch (systemd, master key). Provision + deploy via **Laravel Forge** (zero-downtime deploy script: composer install → migrate --force → config/route/view cache → scout sync check → horizon:terminate → restart fpm). Cloudflare in front: DNS, CDN on media domain, WAF, rate-limit rules on `/login`, `/register`, `/payments/*`. Scale path documented: split DB → add worker box → managed MySQL.

## cPanel deploy webhook (today)

Until the Forge setup above exists, production deploys through `public/deploy.php` → `deploy.sh` (steps and result lines: README "Deploy"). HB-DEP1: `curl -H 'X-Deploy-Token: <token>' https://<host>/deploy.php` answers 202 at once with the run log name (`storage/logs/deploy-<Ymd>-<His>-<hex>.log`, outside the web root) and runs `deploy.sh` detached (`nohup` in a subshell, same as the ATP box). Read it back with the same header on `?status=latest` or `?status=<log name>`: `running: yes|no`, `result:` (last `DEPLOYED` / `DEPLOY STOPPED` / `DEPLOY HELD` / `DEPLOY BUSY` line, or `none yet`) and the last 20 log lines. One deploy at a time: `storage/deploy.lock`; a call while it is younger than 900 s gets 409; a lock 900 s or older is from a killed run and the next deploy takes it over. The token travels in the header only; `?token=` is refused.

## Services & processes
- **Horizon** (supervisor): queues `default`, `mail`, `media`, `payments` (payments = dedicated worker, low concurrency, high priority — callbacks and requery jobs never wait behind image conversions), plus `webhooks` (outbound `SendWebhookJob`, M1.7), `einvoice` (`IssueEInvoiceOnOrderPaid`, M0.2), `search` (`EmbedProductJob`, M2.3), `coins` (`AwardCoinsOnCompletion`, M2.1) and `affiliate` (`RecordAffiliateCommissionOnCompletion`, M2.5). Backup/scheduled commands run on `default`.
- **Scheduler** — single source of truth, keep in sync with `routes/console.php`:

| Job | Cadence |
|---|---|
| `orders:expire-unpaid` (requery rescue → cancel + restock; no requery while the payment simulator is on, HB-G006) | everyMinute |
| `orders:auto-complete` (delivered + 7d → completed, ledger) | hourly |
| `orders:cancel-unshipped` (PAY-14: day 5 seller warning, day 7 not shipped → cancel + restock, paid online refunded) | hourly |
| `returns:auto-escalate` (seller response timeout) | hourly |
| `boosts:expire` (M-FE sponsored placements) | hourly |
| `carts:remind-abandoned` (M1.4 recovery nudge) | hourly |
| `seller:compute-health` (M1.4 scorecards) | daily 02:00 |
| `einvoice:consolidate` (M0.2 monthly B2C, prior month) | monthly 1st 04:00 |
| `coins:expire` (M2.1 lapsed Loyalty Coin lots) | daily 01:00 |
| `group-buy:expire` (M2.6 lapsed recruiting teams) | every 15 min |
| `subscriptions:process` (M2.8 due subscribe-and-save orders) | hourly |
| `tracking:register-open` (AfterShip registration rescue; inert when disabled) | every 15 min |
| `search:embed` (M2.3 embedding backfill — run on demand / after driver change) | manual |
| `rates:sync` (if API enabled, with margin) | daily 06:00 |
| `sitemap:generate` | daily 03:00 |
| `backup:run` (DB + .env reference, → R2) / `backup:clean` | daily 02:00 / 02:30 |
| `horizon:snapshot` | everyFiveMinutes |
| `activitylog:clean` (retain 12 months) | weekly |
| `search-logs:trim` (retain 90 days) | weekly |

## Storage, media, mail
S3 driver → **Cloudflare R2** (public bucket behind CDN domain for product media; private bucket for store documents, invoices, PDPA exports — signed URLs only). Medialibrary conversions queued (`media` queue). Mail: SES or Brevo, queued, DKIM/SPF/DMARC set, separate `mail` queue.

## Observability
Sentry (PHP + JS) with release tagging · Laravel Pulse at `/admin/pulse` (admin-gated) · uptime checks on `/` and `/up` health route (checks DB, Redis, Meilisearch) · alert channels: Sentry → email/Telegram; Forge deploy notifications.

## Env checklist (beyond defaults)
`APP_LOCALE=en` `APP_FALLBACK_LOCALE=en` · DB/Redis creds · `SCOUT_DRIVER=meilisearch` + host/key · R2 keys + buckets + media CDN url · mail creds · `IPAY88_MERCHANT_CODE/KEY` + `IPAY88_SANDBOX` · Turnstile pair · Sentry DSN · `HORIZON_*` auth.

## Security hardening checklist
Forced HTTPS + HSTS · secure/same-site cookies · CSP (self + CDN + Turnstile + pixels per TrackingSettings) · rate limits: auth 5/min, search 60/min, checkout 10/min · iPay88 callbacks (`ipay88-callback` limiter): `/payments/ipay88/response` 60/min per client address; `/payments/ipay88/backend` 60/min per payment (RefNo) under a 600/min per-address cap, since every order's callback comes from iPay88's few servers (a payment delayed by a 429 is still settled by the expiry requery, up to `unpaid_expiry_minutes` later) and a 64 KB body cap (413; HB-G191) · iPay88 refund API call times out at 10 s like requery, a timeout is a failed refund left for the manual portal record (HB-G197) · admin 2FA enforced · `/payments/ipay88/*` CSRF-exempt but signature-gated (never exempt anything else) · uploads: mime+size validation, images re-encoded via conversion (strips payloads), documents bucket private · SQL/file perms standard Forge · dependabot/`composer audit` in CI.

## iPay88 go-live checklist
1. Production MerchantCode/Key received; staging proved on sandbox across FPX + 1 card + 1 wallet.
2. ResponseURL + BackendURL registered with iPay88 exactly as deployed (https, no redirects).
3. Signature unit tests pass against the official doc's worked example (record doc version in 06 §D).
4. Requery verified in production with a RM1 live test order → refund it via portal, confirm `refunded` handling.
5. Expiry job observed cancelling an abandoned live order + restock confirmed.
6. Reconciliation view (08 §E) matches iPay88 portal for the test set.
7. Alert wired: backend callback signature mismatch → Sentry fatal + admin notification.

## AfterShip tracking activation checklist
1. Keep `TRACKING_PROVIDER=none` until an AfterShip Tracking API key and webhook secret are available; manual courier tracking remains unchanged while disabled.
2. Set `TRACKING_PROVIDER=aftership`, `AFTERSHIP_API_KEY`, and `AFTERSHIP_WEBHOOK_SECRET`, then rebuild the configuration cache.
3. In AfterShip, register `https://<marketplace-domain>/shipping/aftership/tracking`, select the latest supported webhook version, and enable shipment-status updates.
4. Send AfterShip's test webhook and confirm a 2xx response; unsigned or incorrectly signed requests must return 401.
5. Run `php artisan tracking:register-open` once to queue parcels shipped before activation. The scheduler then rescues missed registrations every 15 minutes.
6. Test one real shipment through In Transit → Out for Delivery → Delivered and confirm the buyer journey, signed checkpoint ingestion, COD settlement, and idempotent duplicate delivery callback.

## Launch checklist
Legal pages live (T&C incl. tax-inclusive pricing stance, Privacy/PDPA, Refund policy — `docs/02` §3) · LHDN e-Invoice obligation re-verified for marketplaces (compliance checkpoint) · seeded categories real · admin accounts 2FA'd, default seeder admin removed · robots + sitemap submitted to Search Console · `migrate:fresh` banned on prod (confirm no destructive scripts in deploy) · backup restore **tested once** · load sanity: `wrk` on home/listing/PDP cached paths · Dusk full-regression green on staging · rollback plan: Forge previous release + DB backup point (cPanel today: `deploy.sh` takes `db-premigrate-<stamp>-<sha>.sql` before any pending migrate and stops if it fails; restore steps in README "Rollback" step 5).
