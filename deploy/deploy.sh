#!/usr/bin/env bash
#
# Routine deploy of Portal RYR. Runs ON THE SERVER over SSH:
#
#   cd /home/<user>/<app-path> && bash deploy/deploy.sh
#
# Safe to run repeatedly. Frontend assets arrive already built in
# public/build (there is no Node on the server). Contains no secrets:
# everything sensitive lives in the server's .env.
#
# Overrides (optional):
#   PHP=/opt/cpanel/ea-php83/root/usr/bin/php   PHP binary to use
#   COMPOSER_BIN="php ~/composer.phar"          Composer command
#   DEPLOY_REF=<sha>                            Fast-forward to exactly this commit, which must
#                                               be on origin/main, instead of `git pull`.
#                                               deploy/despachar.sh sets it.
#   DEPLOY_MODE=revert                          With DEPLOY_REF: `git reset --hard` back to it,
#                                               without fetching. Only the dispatcher's
#                                               `revertir` sets it, after checking that
#                                               DEPLOY_REF is the previous release and the
#                                               current one changed no migrations. Refused
#                                               (exit 65) while tracked files have local
#                                               changes, which the reset would drop.
#
# With DEPLOY_REF, the release files in storage/app/deploy (git-ignored) are written
# atomically for the dispatcher:
#   previous  the old HEAD, written just before HEAD moves: the release `revertir` may go
#             back to. A revert deletes it, so a second `revertir` cannot roll forward.
#   deployed  the new HEAD once the deploy finished.
# Without DEPLOY_REF (the manual run above) the script pulls and writes neither, as always.
#
# COMPOSER_BIN is used instead of COMPOSER because Composer itself reads the
# COMPOSER variable as the name of the composer.json file.

set -euo pipefail

cd "$(dirname "${BASH_SOURCE[0]}")/.."

PHP="${PHP:-php}"
COMPOSER_BIN="${COMPOSER_BIN:-composer}"
REF="${DEPLOY_REF:-}"
MODE="${DEPLOY_MODE:-}"

log() {
    printf '\n==> %s\n' "$1"
}

# Checked before maintenance mode, so a wrong call changes nothing.
if [ -n "$MODE" ] && [ "$MODE" != revert ]; then
    printf 'DEPLOY_MODE must be empty or revert, not %s\n' "$MODE" >&2
    exit 64
fi
if [ "$MODE" = revert ] && [ -z "$REF" ]; then
    printf 'DEPLOY_MODE=revert needs DEPLOY_REF\n' >&2
    exit 64
fi

# Writes a release file atomically, so a reader never sees half a sha.
write_release_file() { # <name> <sha>
    mkdir -p storage/app/deploy
    printf '%s\n' "$2" > "storage/app/deploy/$1.tmp"
    mv -f "storage/app/deploy/$1.tmp" "storage/app/deploy/$1"
}

# Runs from the EXIT trap too, so `up` goes first and nothing here may fail: with the SSH
# client gone, a log line to the closed output would otherwise end the trap before `up`.
# A failed `up` is reported, never worked around: storage/framework/down stays until someone
# runs `php artisan up` by hand.
UP_FAILED=0
bring_up() {
    if "$PHP" artisan up; then
        log "Application is back up" || true
    else
        UP_FAILED=1
        log "artisan up FAILED: the site is STILL in maintenance mode; run php artisan up by hand" || true
        printf 'artisan up failed: the site is STILL in maintenance mode\n' >&2 || true
    fi
}

# A revert runs `git reset --hard`, which would silently drop local edits to tracked files
# (for example a cPanel MultiPHP change to public/.htaccess). Checked before maintenance mode,
# so a refusal changes nothing; only the file names are printed.
if [ "$MODE" = revert ] && ! git diff --quiet HEAD --; then
    printf 'local changes to tracked files, which a revert would drop; nothing was changed:\n' >&2
    git diff --name-only HEAD -- >&2
    printf 'keep or undo them by hand, then revert again\n' >&2
    exit 65
fi

if [ -f vendor/autoload.php ]; then
    log "Entering maintenance mode"
    "$PHP" artisan down --retry=60
fi

# From here on, whatever happens, the site must not stay in maintenance mode.
trap bring_up EXIT

if [ -z "$REF" ]; then
    log "Pulling latest code"
    git pull --ff-only
else
    # A revert goes back to a commit that is already here, so it needs no network.
    if [ "$MODE" != revert ]; then
        log "Fetching origin"
        git fetch --quiet origin
    fi

    target="$(git rev-parse --verify "$REF^{commit}")"

    if [ "$MODE" != revert ] && ! git merge-base --is-ancestor "$target" origin/main; then
        printf 'commit is not on origin/main: %s\n' "$target" >&2
        exit 65
    fi

    current="$(git rev-parse HEAD)"
    if [ "$MODE" = revert ]; then
        rm -f storage/app/deploy/previous
        log "Resetting to $target"
        git reset --hard "$target"
    else
        # A retry on the commit already checked out (a deploy that died halfway) keeps the file.
        if [ "$current" != "$target" ]; then
            write_release_file previous "$current"
        fi
        log "Fast-forwarding to $target"
        git merge --ff-only "$target"
    fi
fi

log "Installing PHP dependencies"
# shellcheck disable=SC2086 # COMPOSER_BIN may intentionally hold "php composer.phar".
$COMPOSER_BIN install --no-dev --optimize-autoloader --no-interaction

log "Running database migrations"
"$PHP" artisan migrate --force

log "Caching config, routes, views and events"
"$PHP" artisan optimize

if [ ! -e public/storage ]; then
    log "Linking public/storage"
    "$PHP" artisan storage:link
fi

if [ -n "$REF" ]; then
    log "Recording the deployed commit"
    write_release_file deployed "$(git rev-parse HEAD)"
fi

trap - EXIT
bring_up

# The code is deployed, but a site left in maintenance mode is not a finished deploy.
if [ "$UP_FAILED" -ne 0 ]; then
    log "Deploy finished, but the site is STILL in maintenance mode" || true
    exit 1
fi

log "Deploy finished"
