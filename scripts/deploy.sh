#!/bin/sh
# Pulls the repo and brings the running stack up to date. Dumps the database BEFORE migrating,
# rebuilds images only when Docker files changed, then composer, npm, build, migrate, caches,
# and restarts the scheduler (schedule:work keeps old code loaded).
# Ends with a /up health check through nginx and exits non-zero if the app is down.
#
# Usage: scripts/deploy.sh [--no-pull] [--rebuild]
#
# To deploy an exact tag or commit instead of the tip of main (what the CI deploy job does, via
# deploy-app on the server), set DEPLOY_REF. That leaves the checkout on a detached HEAD:
#   DEPLOY_REF=v1.2.0 scripts/deploy.sh
# DEPLOY_REF wins over --no-pull: with it set, the script never pulls.
#
# Everything runs inside main() so the shell parses the whole file up front: the checkout below
# can rewrite this very script mid-run, and sh otherwise reads scripts lazily line by line.
set -eu

cd "$(dirname "$0")/.."

# Exit code for "refused before changing anything" (lock busy, hand-edited tree). CI skips its
# rollback step on this code, since there is nothing to roll back.
REFUSED=3

# Two deploys at once would race on git, compose and migrations. A second one waits up to
# 10 minutes for the lock, then gives up.
exec 9>"${TMPDIR:-/tmp}/finance-tracker-deploy.lock"
if ! flock -w 600 9; then
    echo "another deploy is still running" >&2
    exit "$REFUSED"
fi

main() {

pull=1
force_build=0
for arg in "$@"; do
    case "$arg" in
        --no-pull) pull=0 ;;
        --rebuild) force_build=1 ;;
        *) echo "Usage: $0 [--no-pull] [--rebuild]" >&2; exit 2 ;;
    esac
done

if [ ! -f .env ]; then
    echo "No .env found in $(pwd)." >&2
    exit 1
fi

app_env=$(grep -m1 '^APP_ENV=' .env | cut -d= -f2- | tr -d '"' || true)

# The /up health check at the end sends APP_URL's host (trustHosts() rejects others). Check it
# now: failing only after migrations would make CI roll back a deploy that was fine.
app_host=$(grep -m1 '^APP_URL=' .env | cut -d= -f2- | tr -d '"' | sed -E 's#^[a-z]+://##; s#[/:].*$##' || true)
if [ -z "$app_host" ]; then
    echo "APP_URL is missing or empty in .env; the health check needs its host." >&2
    exit "$REFUSED"
fi

# Paths whose change means the images or service definitions need rebuilding.
BUILD_PATHS="docker docker-compose.yml"

# Last commit that touched BUILD_PATHS, and the one the running image was last built from.
# Diffing across this run's pull isn't enough: if the code was pulled by hand first, before and
# after are equal and a stale image (e.g. an entrypoint without the .ready marker) goes unnoticed.
# Kept inside .git so it is never tracked.
BUILD_REV_FILE=".git/deploy-build-rev"
# shellcheck disable=SC2086
build_rev() { git log -1 --format=%H -- $BUILD_PATHS; }

# Refuse to deploy over hand-edits to tracked files; a checkout would fail halfway or silently
# keep a stale hotfix. Untracked files (.env, db_data, node_modules) are fine.
if [ -n "$(git status --porcelain --untracked-files=no)" ]; then
    echo "tracked files were edited on this server; commit or discard them first:" >&2
    git status --short --untracked-files=no >&2
    exit "$REFUSED"
fi

ref="${DEPLOY_REF:-}"
before=$(git rev-parse HEAD)
if [ -n "$ref" ]; then
    echo "==> checkout $ref"
    git fetch --quiet --force --tags origin
    git checkout --quiet --detach "$ref"
elif [ "$pull" = 1 ]; then
    # A previous DEPLOY_REF deploy leaves a detached HEAD, which git pull refuses.
    if ! git symbolic-ref -q HEAD >/dev/null; then
        echo "==> detached HEAD; switching back to main"
        git checkout --quiet main
    fi
    echo "==> git pull"
    git pull --ff-only
fi
after=$(git rev-parse HEAD)
echo "==> $(git rev-parse --short "$before") -> $(git rev-parse --short "$after")"

rebuild=$force_build
# shellcheck disable=SC2086
if [ "$before" != "$after" ] && ! git diff --quiet "$before" "$after" -- $BUILD_PATHS; then
    echo "==> Docker files changed since $(git rev-parse --short "$before")"
    rebuild=1
fi
current_build_rev=$(build_rev)
if [ "$rebuild" = 0 ] && [ "$(cat "$BUILD_REV_FILE" 2>/dev/null || true)" != "$current_build_rev" ]; then
    echo "==> image not built from the current Docker files (or never recorded); rebuilding"
    rebuild=1
fi

# Footer version comes from the latest git tag. Persisted in .env (gitignored) so a later manual
# `docker compose up` keeps it; compose passes it to the containers as APP_VERSION.
version=$(git describe --tags --abbrev=0 2>/dev/null | sed 's/^v//' || true)
if [ -n "$version" ]; then
    echo "==> version $version"
    if grep -q '^APP_VERSION=' .env; then
        sed -i "s/^APP_VERSION=.*/APP_VERSION=$version/" .env
    else
        printf '\nAPP_VERSION=%s\n' "$version" >> .env
    fi
fi

# Safety net before any migration runs. Skipped on a first deploy when the db isn't up yet.
running_services=$(docker compose ps --status running --services)
if printf '%s\n' "$running_services" | grep -qx db; then
    echo "==> pre-deploy database dump"
    scripts/db-backup.sh
fi

if [ "$rebuild" = 1 ]; then
    echo "==> docker compose up -d --build"
    docker compose up -d --build
    printf '%s\n' "$current_build_rev" > "$BUILD_REV_FILE"
else
    echo "==> docker compose up -d"
    docker compose up -d
fi

# The app entrypoint touches this when it has finished its own composer/migrate/optimize pass.
echo "==> waiting for app entrypoint"
tries=0
until docker compose exec -T app test -f storage/framework/cache/.ready; do
    tries=$((tries + 1))
    if [ "$tries" -gt 100 ]; then
        echo "app did not become ready; check: docker compose logs app" >&2
        echo "If the container predates the current entrypoint it never writes the .ready marker;" >&2
        echo "re-run with: scripts/deploy.sh --no-pull --rebuild" >&2
        exit 1
    fi
    sleep 3
done

app() { docker compose exec -T app "$@"; }

echo "==> composer install"
if [ "$app_env" = "production" ]; then
    app composer install --no-dev --optimize-autoloader --no-interaction
else
    app composer install --optimize-autoloader --no-interaction
fi

# node_modules is a bind mount; one installed against another libc (musl vs glibc) lacks
# rolldown's native binding, so reinstall when it can't load.
echo "==> npm ci"
if ! app node -e "require('rolldown')" >/dev/null 2>&1; then
    echo "    rolldown binding missing or wrong platform; reinstalling node_modules"
fi
app npm ci --no-audit --no-fund

echo "==> npm run build"
app npm run build

echo "==> migrate"
app php artisan migrate --force

echo "==> optimize:clear"
app php artisan optimize:clear
if [ "$app_env" = "production" ]; then
    echo "==> optimize"
    app php artisan optimize
fi

# Keep php-fpm workers (www-data) able to write what the root-run steps created.
app sh -c 'chown -R www-data:www-data storage bootstrap/cache' || true

echo "==> restart scheduler"
docker compose restart scheduler

# Smoke test: Laravel's /up route through nginx. trustHosts() rejects unknown hosts, so send
# APP_URL's host rather than localhost.
nginx_port=$(docker compose port nginx 80 | sed 's/.*://')
url="http://localhost:$nginx_port/up"
echo "==> health check $url (Host: $app_host)"
tries=0
until curl -fsS -o /dev/null --max-time 15 -H "Host: $app_host" "$url"; do
    tries=$((tries + 1))
    if [ "$tries" -ge 5 ]; then
        echo "health check failed" >&2
        docker compose logs --tail 50 app >&2
        echo "To roll back:  DEPLOY_REF=$before scripts/deploy.sh" >&2
        echo "That restores code only. Migrations already ran; if they changed the schema, also" >&2
        echo "restore the pre-deploy dump from backups/." >&2
        exit 1
    fi
    sleep 3
done

echo "Deployed $(git rev-parse --short HEAD)."
}

main "$@"
# Exit before sh reads past main(): the checkout may have rewritten the rest of this file.
exit
