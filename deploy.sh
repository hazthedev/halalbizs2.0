#!/bin/bash
#
# HalalBizs 2.0 — cPanel deploy script.
#
# Usage:
#   bash deploy.sh                 # interactive (cPanel Terminal)
#   curl -H 'X-Deploy-Token: ...' https://<host>/deploy.php   # HTTPS webhook (LiteSpeed web user; header only, M-5)
#       runs this script detached; read it back with deploy.php?status=latest (HB-DEP1)
#
# Performs: load guard, sync to origin/main, dep sync, migrations, reference
# seeds, cache rebuild. Safe to re-run (idempotent).
#
# Result line (OPS-24/OPS-20/HOST-08, 2026-11-20) — the LAST line tells a caller
# what happened; the Mac ship script greps it and compares the sha:
#   DEPLOYED <sha>           every step succeeded, the code at <sha> is live
#   DEPLOY STOPPED at <sha>  a step failed (a failed migrate included); see above
#   DEPLOY HELD: load <n>    1-min load above 17, nothing was touched
#                            (override from a terminal: DEPLOY_IGNORE_LOAD=1)
#   DEPLOY BUSY: ...         another deploy holds storage/deploy.lock, nothing touched
# Way back to a previous sha: README.md, "Rollback".
# A change to THIS file needs the webhook triggered TWICE: bash runs the old
# in-memory copy on the first pass.
#
# NOTE: when triggered by the deploy.php webhook this runs as the LiteSpeed
# web user with a minimal PATH — git is found but composer/php may not be, so
# we add the usual cPanel locations and resolve php/composer explicitly, and
# make composer optional (it's a no-op when no dependency changed).
#
# Frontend assets (Vite/Tailwind) are committed under public/build/ and built
# locally: run `npm run build` + commit on any FE change.
#
# NOT because the host lacks Node — it was claimed here for months that it does,
# and that was wrong. Measured 2026-08-18 from inside this script: the box
# carries CloudLinux alt-nodejs at
#   /opt/alt/alt-nodejs18/root/usr/bin/node   v18.20.8
#   /opt/alt/alt-nodejs20/root/usr/bin/node   v20.19.4
#   /opt/alt/alt-nodejs24/root/usr/bin/node   v24.6.0
# None of them is on the PATH this script sets, `node`/`npm` do not resolve, and
# $HOME is empty in the webhook context — so a build step here would need an
# explicit absolute path, not a `command -v node`.
#
# Committing the bundle stays the deliberate choice for now (an `npm ci` on a
# shared host is slow and memory-bound), but it is a CHOICE, not a limitation.
# Whoever revisits it: the binaries above are the starting point.
#
set -e

# OPS-20: the shared host also serves other sites; a deploy (composer, migrate,
# four cache builds) on an overloaded box is what tips it over. Halal sites
# limit = 17 (Haze 2026-11-18). Checked before anything is touched. A box
# without /proc/loadavg (not Linux) skips the guard and says so.
LOAD1="$(cut -d' ' -f1 /proc/loadavg 2>/dev/null || true)"
if [ -z "$LOAD1" ]; then
    echo "  ! load guard skipped: /proc/loadavg unreadable"
elif [ "${DEPLOY_IGNORE_LOAD:-0}" != "1" ] && awk -v l="$LOAD1" 'BEGIN { exit !(l > 17) }'; then
    echo "DEPLOY HELD: load $LOAD1"
    exit 1
fi

cd "$(dirname "$0")"

# HB-DEP1 (port of ATP OPS-2985): one deploy at a time. mkdir is atomic; the
# EXIT trap frees the lock on any exit, a stopped deploy included. A lock
# older than DEPLOY_LOCK_STALE_SECONDS (default 900, the same age
# public/deploy.php reads as "running") is from a killed run and is taken
# over. A second deploy prints DEPLOY BUSY and exits 1, touching nothing.
# Before the ERR trap below, so a busy run never prints DEPLOY STOPPED.
# ponytail: age-only staleness; add a pid check if a killed run blocking the
# next 15 min starts to hurt.
DEPLOY_LOCK=storage/deploy.lock
mkdir -p storage
deploy_busy() {
    echo "DEPLOY BUSY: another deploy is running (lock ${1}s old); nothing touched"
    exit 1
}
if ! mkdir "$DEPLOY_LOCK" 2>/dev/null; then
    LOCK_AGE=$(( $(date +%s) - $(stat -c %Y "$DEPLOY_LOCK" 2>/dev/null || stat -f %m "$DEPLOY_LOCK" 2>/dev/null || echo 0) ))
    [ "$LOCK_AGE" -ge "${DEPLOY_LOCK_STALE_SECONDS:-900}" ] || deploy_busy "$LOCK_AGE"
    echo "→ stale deploy lock (${LOCK_AGE}s old) taken over"
    rm -rf "$DEPLOY_LOCK"
    mkdir "$DEPLOY_LOCK" 2>/dev/null || deploy_busy 0
fi
trap 'rm -rf "$DEPLOY_LOCK"' EXIT

# Any command that stops the script under `set -e` prints the result line too,
# so a caller never has to guess from a missing "DEPLOYED".
trap 'echo "DEPLOY STOPPED at $(git rev-parse --short HEAD 2>/dev/null || echo unknown)"' ERR

export PATH="/usr/local/bin:/opt/cpanel/composer/bin:/usr/local/sbin:/usr/bin:/bin:$HOME/bin:$PATH"
# The webhook runs with no HOME; composer refuses to start without HOME or
# COMPOSER_HOME. Keep its home + cache under storage/ (not web-served).
export COMPOSER_HOME="${COMPOSER_HOME:-$(pwd)/storage/app/composer-home}"
mkdir -p "$COMPOSER_HOME"

PHP_BIN="$(command -v php || command -v ea-php84 || command -v ea-php83 || echo /usr/local/bin/php)"
echo "→ php: $PHP_BIN"

# Tolerate a repo owned by a different uid than the web user (git safety).
git config --global --add safe.directory "$(pwd)" 2>/dev/null || true

# Declared environment drives the prod-safety gates below. .env is server-managed
# (gitignored), so this is stable across deploys. Default to production when
# unreadable — the safe choice (skips demo data, enforces the debug guard).
# ponytail: grep the .env line directly; no need to boot the framework to read APP_ENV.
# Normalize the same way for both: strip surrounding quotes/whitespace, lowercase
# the booleans — so APP_DEBUG="True" / 'true' / true all read identically (a naive
# regex would miss the quoted/cased forms and let a debug-on prod deploy through).
# ⚠ \r is stripped too: a .env edited in a control-panel editor can be saved
# CRLF, which made SEED_DEMO_CATALOGUE read as "true\r" and silently never match
# — the deploy reported success while seeding nothing. Applies to every value
# read here, APP_ENV and APP_DEBUG included.
# M-28: tail -1, not head -1. phpdotenv takes the LAST occurrence of a
# duplicated key, so head -1 made this script and the application disagree
# about the same variable — including APP_DEBUG, whose fail-closed abort just
# below would then be reading the line Laravel ignores.
read_env() { grep -E "^[[:space:]]*$1=" .env 2>/dev/null | tail -1 | cut -d= -f2- | tr -d " \"'\r"; }
APP_ENV="$(read_env APP_ENV)";   APP_ENV="${APP_ENV:-production}"
APP_DEBUG="$(read_env APP_DEBUG | tr '[:upper:]' '[:lower:]')"
echo "→ environment: $APP_ENV (debug=${APP_DEBUG:-unset})"

# Fail-closed: a production deploy must never run with debug on — it renders the
# full Ignition page (SQL, stack trace, file paths, DB host) on any 500. Abort
# loudly rather than silently rewriting the operator's .env.
if [ "$APP_ENV" = "production" ] && [ "$APP_DEBUG" = "true" ]; then
    echo "✗ ABORT: APP_ENV=production but APP_DEBUG=true — refusing to deploy (would leak errors)."
    echo "  Set APP_DEBUG=false in the server .env, then re-run."
    echo "DEPLOY STOPPED at $(git rev-parse --short HEAD 2>/dev/null || echo unknown)"
    exit 1
fi

echo "→ sync to origin/main"
PREV_SHA="$(git rev-parse --short HEAD)"
git fetch origin
git reset --hard origin/main
echo "  now at $(git rev-parse --short HEAD) (was $PREV_SHA — the way back, README \"Rollback\")"

# M-26: clear the caches HERE, before migrate and the seeders — not after them.
# LoadEnvironmentVariables returns early when the config is cached, so every
# schema and data step below used to read the PREVIOUS deploy's environment.
# Rebuilding at the end (which still happens) never fixed the steps that had
# already run against a stale config.
echo "→ clear caches (before migrate: stale config must not reach the schema step)"
# HB-OPS3: every clear EXCEPT the route cache; it is rebuilt for the new code at
# once and swapped in by rename, so the file never disappears. route:clear (and
# plain route:cache, which clears first) deleted it under a running scheduler
# task: `require(.../routes-v7.php): Failed to open stream` = a false
# "orders:expire-unpaid failed" alert (2026-11-25). Keeping the OLD route cache
# until the end instead would point new code at old routes for minutes: a new
# route('name') in a layout = 500 on every page.
# ponytail: path fixed; follow APP_ROUTES_CACHE here if .env ever sets it.
cache_routes() {
    APP_ROUTES_CACHE=bootstrap/cache/routes-next.php "$PHP_BIN" artisan route:cache \
        && mv -f bootstrap/cache/routes-next.php bootstrap/cache/routes-v7.php || return 1
}
"$PHP_BIN" artisan optimize:clear --except=routes
# A failed build falls back to the old behaviour: no route cache, routes loaded live.
cache_routes || { echo "  ! route cache build failed — routes load uncached until the rebuild below"; rm -f bootstrap/cache/routes-v7.php; }

echo "→ composer install --no-dev --optimize-autoloader"
if command -v composer >/dev/null 2>&1; then
    composer install --no-dev --optimize-autoloader
elif [ -f composer.phar ]; then
    "$PHP_BIN" composer.phar install --no-dev --optimize-autoloader
else
    echo "  ! composer not found in PATH — skipping (vendor/ assumed current; no new deps this deploy)"
fi

# HB-MIG1 (S6, OPS-23): a database copy before any migrate that has work to do,
# so a bad migration on live has a way back (README "Rollback", step 5).
# migrate:status --pending=2 exits 2 when migrations are pending, 0 when none.
# Any other exit (table missing, database unreachable) = cannot tell = copy
# anyway: fail closed. backup:run reads the credentials from config and hands
# the password to mysqldump via MYSQL_PWD, never argv; it prints the path and
# size only, and keeps the last 3 pre-migrate copies.
PENDING=0
"$PHP_BIN" artisan migrate:status --pending=2 || PENDING=$?
if [ "$PENDING" != "0" ]; then
    echo "→ database copy before migrate"
    if ! "$PHP_BIN" artisan backup:run --pre-migrate="$(git rev-parse --short HEAD)"; then
        echo "DEPLOY STOPPED: database copy before migrate failed (see above) — migrate NOT run, caches rebuilt for the current code"
        "$PHP_BIN" artisan config:cache
        cache_routes
        "$PHP_BIN" artisan event:cache
        "$PHP_BIN" artisan view:cache
        echo "DEPLOY STOPPED at $(git rev-parse --short HEAD) (was $PREV_SHA)"
        exit 1
    fi
else
    echo "→ no pending migrations — no database copy needed"
fi

echo "→ php artisan migrate --force"
# M-27: seeder failures were swallowed — nine `|| echo … continuing` lines with
# nothing recording that they happened, so the deploy printed ✓ over them.
STEP_FAILED=0
# OPS-24 (2026-11-20): a failed migrate STOPS the deploy. It used to continue
# (#1, #104) so that a benign "table already exists" (out-of-sync migrations
# record) could not block the cache rebuild — but that also ran every seeder
# against a schema that may be part-way, and a real failure read as a finished
# deploy. The one real need behind it is kept: the cache clears above already
# dropped the caches (M-26), so they are rebuilt for the code now on disk
# before stopping; the site is never left running uncached. The seeders are
# NOT run: they assume the new schema. This script never uses maintenance
# mode (`artisan down`), so there is nothing to bring back `up`.
# The benign case now stops too: fix the migrations record by hand
# (`artisan migrate:status`), then re-run.
if ! "$PHP_BIN" artisan migrate --force; then
    echo "DEPLOY STOPPED: migrate failed (see above) — seeders skipped, caches rebuilt for the current code"
    "$PHP_BIN" artisan config:cache || echo "  ! config:cache failed"
    cache_routes || echo "  ! route:cache failed"
    "$PHP_BIN" artisan event:cache || echo "  ! event:cache failed"
    "$PHP_BIN" artisan view:cache || echo "  ! view:cache failed"
    echo "DEPLOY STOPPED at $(git rev-parse --short HEAD) (was $PREV_SHA)"
    exit 1
fi

echo "→ seed idempotent reference data"
# Only idempotent seeders belong here, safe to re-run every deploy. NOT the full
# DatabaseSeeder — that pulls in content/admin/demo seeders that aren't deploy-safe.
# RoleSeeder (roles + admin permissions via firstOrCreate) and CurrencySeeder
# (currencies via updateOrCreate) are both idempotent and required for the app
# to function. Add more reference seeders here only after confirming idempotency.
"$PHP_BIN" artisan db:seed --class=RoleSeeder --force || { STEP_FAILED=1; echo "  ! role seed reported errors — continuing"; }
"$PHP_BIN" artisan db:seed --class=CurrencySeeder --force || { STEP_FAILED=1; echo "  ! currency seed reported errors — continuing"; }
# PageSeeder: CREATE-ONLY (firstOrCreate) since 2026-08-10, so it publishes any
# new CMS page without touching one an admin has edited. It was excluded here
# while it used updateOrCreate — which meant a new page shipped in a PR simply
# never existed in production, silently, with every local test green.
"$PHP_BIN" artisan db:seed --class=PageSeeder --force || { STEP_FAILED=1; echo "  ! page seed reported errors — continuing"; }

# DEMO DATA (non-production only) — populates the reviews feature with demo
# ratings on first run (idempotent: skips once any review exists; faker-free so
# it runs under the web user with no dev deps). Auto-skipped when APP_ENV=production
# so real prod never gets demo content — no manual edit needed at cutover.
if [ "$APP_ENV" != "production" ]; then
    "$PHP_BIN" artisan db:seed --class=DemoReviewsSeeder --force || { STEP_FAILED=1; echo "  ! demo reviews seed reported errors — continuing"; }

else
    echo "→ skip demo data (production)"
fi

# DEMO CATALOGUE — opt-in by its OWN flag, not by APP_ENV.
# The preview runs APP_ENV=production (correctly — it should behave like prod),
# so the demo branch above is skipped there and the catalogue never arrived.
# Rather than mislabel the environment to smuggle inventory in, this is gated on
# an explicit flag: absent means no demo inventory, which keeps real production
# safe by default and makes enabling it a deliberate act.
#
# Set SEED_DEMO_CATALOGUE=true in the server .env to populate 19 seller accounts,
# 166 SKUs with committed packshots, and the certificate records the register
# reads. Both seeders are idempotent (the catalogue keys on the slug the model
# generates for itself, certificates on the number), so re-running on every
# deploy is safe. Order matters: certificates are built FROM the seeded products.
SEED_DEMO_CATALOGUE="$(read_env SEED_DEMO_CATALOGUE | tr '[:upper:]' '[:lower:]')"
if [ "$SEED_DEMO_CATALOGUE" = "true" ] || [ "$SEED_DEMO_CATALOGUE" = "1" ]; then
    echo "→ seed demo catalogue (SEED_DEMO_CATALOGUE=true)"
    # CategorySeeder FIRST: the catalogue attaches every product to a leaf
    # category by name, so without the department tree it skips all 166 and
    # reports "19 stores, 0 products" — which is exactly what happened on the
    # first run. It also deactivates categories outside its tree, which is why
    # it lives behind this flag rather than with the reference seeders above:
    # real production must not have its own categories retired by a deploy.
    "$PHP_BIN" artisan db:seed --class=CategorySeeder --force || { STEP_FAILED=1; echo "  ! category seed reported errors — continuing"; }
    "$PHP_BIN" artisan db:seed --class=HalalCatalogueSeeder --force || { STEP_FAILED=1; echo "  ! catalogue seed reported errors — continuing"; }
    "$PHP_BIN" artisan db:seed --class=HalalCertificateSeeder --force || { STEP_FAILED=1; echo "  ! certificate seed reported errors — continuing"; }
    # Banner + category artwork. After CategorySeeder, which is what creates the
    # five top-level categories these images attach to.
    "$PHP_BIN" artisan db:seed --class=ArtworkSeeder --force || { STEP_FAILED=1; echo "  ! artwork seed reported errors — continuing"; }

    # Re-index after a bulk seed. Products seeded straight into the database do
    # not necessarily reach the search index — the preview browsed 94 products in
    # a department while /search?q=beras returned nothing, which is the signature
    # of a stale index rather than missing data. Harmless on the collection
    # driver (no external engine to update); rebuilds the index on Meilisearch.
    "$PHP_BIN" artisan scout:import "App\\Models\\Product" || { STEP_FAILED=1; echo "  ! product re-index reported errors — continuing"; }
else
    echo "→ skip demo catalogue (SEED_DEMO_CATALOGUE='${SEED_DEMO_CATALOGUE:-unset}' — set it to true to enable)"
fi

# Fill only missing Vietnamese catalogue/CMS translations. This deliberately
# runs after the optional catalogue/artwork seed and never overwrites content
# authored by an administrator.
"$PHP_BIN" artisan db:seed --class=VietnameseContentSeeder --force || { STEP_FAILED=1; echo "  ! Vietnamese content backfill reported errors — continuing"; }

echo "→ rebuild caches"
"$PHP_BIN" artisan config:cache
cache_routes
"$PHP_BIN" artisan event:cache
"$PHP_BIN" artisan view:cache

echo
if [ "$STEP_FAILED" = "1" ]; then
    echo "⚠ deploy finished WITH SEED/INDEX ERRORS — scroll up; the code is live but its data steps did not all succeed"
    echo "DEPLOY STOPPED at $(git rev-parse --short HEAD)"
    exit 1
fi
echo "✓ deploy done — hard-refresh your browser (Ctrl+F5) to bust old CSS / JS"
echo "DEPLOYED $(git rev-parse --short HEAD)"
