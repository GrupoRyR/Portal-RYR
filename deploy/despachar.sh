#!/usr/bin/env bash
#
# Forced-command dispatcher for the Portal RYR deploy key. It runs ON THE SERVER and is the
# only entry point of that key: its line in ~/.ssh/authorized_keys looks like
#
#   restrict,command="bash ~/portal-ryr/deploy/despachar.sh" ssh-ed25519 AAAA... portal-ryr-deploy
#
# so sshd ignores whatever the client asks to run and starts this script instead, with the
# client's request in $SSH_ORIGINAL_COMMAND. Only this closed list of orders is accepted:
#
#   ping                   prints "ok"
#   previsualizar <sha>    fetches origin main, then lists and counts the migrations <sha> adds
#                          compared with HEAD (renames count as added); never migrates
#   desplegar <sha>        fast-forwards to <sha>, which must already be on origin/main, with
#                          deploy/deploy.sh (DEPLOY_REF=<sha>); then prints the recorded
#                          previous release, the one `revertir` accepts
#   estado [desde]         HEAD, maintenance mode, the release files, whether a deploy is
#                          running ("deploy running: yes (pid N)" or "no", read from the lock
#                          without touching it) and the log's errors of today, or since <desde>
#                          (YYYYMMDDHHMMSS, Bogota time): only timestamp, level and exception class
#   revertir <sha>         back to the previous release <sha>, only when the running one added,
#                          renamed, changed or deleted no migration, with deploy/deploy.sh in
#                          DEPLOY_MODE=revert
#
# Release files in storage/app/deploy, written atomically by deploy/deploy.sh when this script
# calls it: `previous` (the old HEAD, written just before HEAD moves; a revert deletes it) and
# `deployed` (the new HEAD once the deploy finished). A plain `bash deploy/deploy.sh` run by hand
# writes neither, so after one, revertir refuses until the next desplegar.
#
# previsualizar, desplegar and revertir share one lock, storage/despachar.lock, a directory
# holding the owner's pid. A lock is taken over only when that pid is no longer alive, or when
# it has no pid and is older than five minutes (its owner died between mkdir and writing it).
#
# desplegar and revertir survive a client that hangs up: they ignore SIGPIPE and SIGHUP, and
# deploy/deploy.sh writes only to storage/logs/deploy.log, never to the SSH channel. Its output
# is printed from that log once it finishes.
#
# sshd may start this with a minimal environment (CageFS, no pty): when PATH lacks /usr/bin,
# /usr/local/bin:/usr/bin:/bin is appended, also for deploy.sh.
#
# The request is never evaluated: it must match a strict character set, then it is split
# into words and matched word by word. This script never reads, prints or sources .env, and
# no order sets secrets.
#
# Exit codes: 64 order not allowed, 65 commit refused (also a revertir whose conditions do not
# hold, with the reason), 70 HEAD did not land on <sha>, 75 try again later (lock held, or lost
# the race for a stale one). Any other code comes from a failed step (git, deploy/deploy.sh).
#
# Overrides, for tests only: PORTAL_RYR_APP_DIR (default: the folder above this script),
# PHP (default php, passed on to deploy.sh) and DEPLOY_SCRIPT (default deploy/deploy.sh,
# relative to the app).

set -euo pipefail

case ":${PATH:-}:" in
    *:/usr/bin:*) ;;
    *) export PATH="${PATH:+$PATH:}/usr/local/bin:/usr/bin:/bin" ;;
esac

APP_DIR="${PORTAL_RYR_APP_DIR:-$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)}"
DEPLOY_SCRIPT="${DEPLOY_SCRIPT:-deploy/deploy.sh}"
DEPLOY_LOG=storage/logs/deploy.log
LOCK_DIR="$APP_DIR/storage/despachar.lock"

# Prints one line, even when the client is gone (SIGPIPE is ignored while deploying).
say() {
    printf '%s\n' "$1" || true
}

refuse() { # <exit code> <message>
    printf '%s\n' "$2" >&2 || true
    exit "$1"
}

not_allowed() { # [detail]
    refuse 64 "order not allowed${1:+: $1}"
}

require_sha() {
    [[ "$1" =~ ^[0-9a-f]{40}$ ]] || not_allowed "invalid sha"
}

# A release file in storage/app/deploy (see deploy/deploy.sh): its sha, or nothing.
release_file() { # <name>
    local sha=""
    sha="$(head -n 1 "storage/app/deploy/$1" 2>/dev/null || true)"
    if [[ "$sha" =~ ^[0-9a-f]{40}$ ]]; then
        printf '%s\n' "$sha"
    fi
}

# Atomic (tmp + mv), so a reader never sees half a sha.
write_release_file() { # <name> <sha>
    mkdir -p storage/app/deploy
    printf '%s\n' "$2" > "storage/app/deploy/$1.tmp"
    mv -f "storage/app/deploy/$1.tmp" "storage/app/deploy/$1"
}

# Without rename detection: a renamed (re-timestamped) migration is a new one for migrate.
added_migrations() { # <from> <to>
    git diff --no-renames --name-only --diff-filter=A "$1" "$2" -- 'database/migrations/*'
}

changed_migrations() { # <from> <to>
    git diff --no-renames --name-only --diff-filter=ACDMR "$1" "$2" -- 'database/migrations/*'
}

lock_owner() {
    { head -n 1 "$1/pid" 2>/dev/null || true; } | tr -cd '0-9'
}

# Read only, for estado: whether the lock belongs to a live run, judged like take_lock does.
# It never takes, moves or clears the lock.
lock_state() {
    local owner

    if [ ! -d "$LOCK_DIR" ]; then
        echo no
        return 0
    fi

    owner="$(lock_owner "$LOCK_DIR")"
    if [ -n "$owner" ]; then
        if kill -0 "$owner" 2>/dev/null; then
            echo "yes (pid $owner)"
        else
            echo "no (stale lock of pid $owner)"
        fi
    elif [ -z "$(find "$LOCK_DIR" -maxdepth 0 -type d -mmin +5 2>/dev/null)" ]; then
        echo "yes (pid not written yet)"
    else
        echo "no (stale lock without pid)"
    fi
}

release_lock() {
    rm -f "$LOCK_DIR/pid" "$LOCK_DIR/pid.tmp"
    rmdir "$LOCK_DIR" 2>/dev/null || true
}

# Moves a stale lock aside atomically, then checks it is still the one judged stale: if another
# run replaced it in between, it is put back and this run gives up.
take_over_stale_lock() { # <owner pid, or empty>
    local owner="$1" aside="$LOCK_DIR.stale.$$"

    mv -T "$LOCK_DIR" "$aside" 2>/dev/null \
        || refuse 75 "lost the race for a stale lock, try again later"

    if [ "$(lock_owner "$aside")" != "$owner" ]; then
        mv -T "$aside" "$LOCK_DIR" 2>/dev/null || true
        refuse 75 "lost the race for a stale lock, try again later"
    fi

    rm -f "$aside/pid" "$aside/pid.tmp"
    rmdir "$aside" 2>/dev/null || true
}

take_lock() {
    local owner

    mkdir -p "$(dirname "$LOCK_DIR")"

    # mkdir is atomic: only one run gets the lock.
    if ! mkdir "$LOCK_DIR" 2>/dev/null; then
        owner="$(lock_owner "$LOCK_DIR")"

        # A deploy may run longer than any timeout, so only a dead owner frees the lock.
        if [ -n "$owner" ] && kill -0 "$owner" 2>/dev/null; then
            refuse 75 "deploy already running (pid $owner, lock: storage/despachar.lock)"
        fi
        # No pid yet: its owner may be writing it right now.
        if [ -z "$owner" ] && [ -z "$(find "$LOCK_DIR" -maxdepth 0 -type d -mmin +5 2>/dev/null)" ]; then
            refuse 75 "deploy already running (lock: storage/despachar.lock)"
        fi

        # Nobody can remove a stale lock by hand: this key opens no shell.
        printf 'removing a stale lock (owner %s is gone)\n' "${owner:-unknown}" >&2 || true
        take_over_stale_lock "$owner"

        mkdir "$LOCK_DIR" 2>/dev/null \
            || refuse 75 "another run took the lock first, try again later"
    fi

    # The trap is set only once this run owns the lock.
    trap release_lock EXIT
    printf '%s\n' "$$" > "$LOCK_DIR/pid.tmp"
    mv -f "$LOCK_DIR/pid.tmp" "$LOCK_DIR/pid"
}

# Runs deploy/deploy.sh with the given variables, detached from the SSH channel: its output
# goes only to storage/logs/deploy.log (SIGPIPE and SIGHUP are already ignored), so a client
# that hangs up never interrupts composer or migrate. That output is printed afterwards.
run_deploy() { # <label> <VAR=value>...
    local label="$1" start=0 status=0
    shift

    mkdir -p "$(dirname "$DEPLOY_LOG")"
    if [ -f "$DEPLOY_LOG" ]; then
        start="$(wc -c < "$DEPLOY_LOG" | tr -d ' ')"
    fi

    printf '\n[%s] %s\n' "$(date '+%Y-%m-%d %H:%M:%S %z')" "$label" >> "$DEPLOY_LOG"
    env "$@" bash "$DEPLOY_SCRIPT" >> "$DEPLOY_LOG" 2>&1 < /dev/null || status=$?

    tail -c +"$((start + 1))" "$DEPLOY_LOG" 2>/dev/null || true

    return "$status"
}

previsualizar() {
    local sha="$1" files count=0
    require_sha "$sha"

    # Its fetch must not race the fetch of a running deploy.
    take_lock

    git fetch --quiet origin main
    git cat-file -e "$sha^{commit}" 2>/dev/null || refuse 65 "unknown commit: $sha"

    files="$(added_migrations HEAD "$sha")"
    if [ -n "$files" ]; then
        printf '%s\n' "$files"
        count="$(printf '%s\n' "$files" | wc -l | tr -d ' ')"
    fi

    printf 'migrations: %s\n' "$count"
}

desplegar() {
    local sha="$1" head recorded
    require_sha "$sha"

    trap '' PIPE HUP
    take_lock

    git fetch --quiet origin main

    # Only commits that are already on main are deployed, whoever holds the key.
    git merge-base --is-ancestor "$sha" origin/main 2>/dev/null \
        || refuse 65 "commit is not on origin/main: $sha"

    head="$(git rev-parse HEAD)"

    # deploy.sh moves HEAD before composer and migrate, and writes `deployed` only when it
    # finishes. HEAD on <sha> alone may be a deploy that failed halfway: then it runs again.
    if [ "$head" = "$sha" ] && [ "$(release_file deployed)" = "$sha" ]; then
        say "already deployed: $sha"
        exit 0
    fi

    git merge-base --is-ancestor "$head" "$sha" \
        || refuse 65 "commit is not a fast-forward of HEAD ($head): $sha"

    say "deploying: $sha (output also in $DEPLOY_LOG)"

    run_deploy "desplegar $sha" DEPLOY_REF="$sha" \
        || refuse "$?" "deploy/deploy.sh failed, see its output above or in $DEPLOY_LOG"

    head="$(git rev-parse HEAD)"
    [ "$head" = "$sha" ] || refuse 70 "HEAD is $head after the deploy, expected $sha"

    # The file, not the HEAD before this run: on a retry after a deploy that died once HEAD
    # had moved, deploy.sh keeps the real release before, the one revertir accepts.
    recorded="$(release_file previous)"

    say "previous: ${recorded:-none}"
    say "deployed: $sha"
    if [ -n "$recorded" ]; then
        say "to revert: revertir $recorded (no migration changes), or git revert $sha on main and desplegar the new main commit"
    else
        say "to revert: no previous release recorded; git revert $sha on main and desplegar the new main commit"
    fi
}

revertir() {
    local sha="$1" previous head
    require_sha "$sha"

    trap '' PIPE HUP
    # Under the lock, so no deploy can change HEAD or the release files while they are checked.
    take_lock

    # deploy.sh writes the old HEAD to storage/app/deploy/previous just before it moves HEAD,
    # so only the release that ran right before this one can come back.
    # A revert deletes it, so a second revertir cannot roll forward to the bad release.
    previous="$(release_file previous)"
    if [ -z "$previous" ] || [ "$sha" != "$previous" ]; then
        refuse 65 "not the previous release (storage/app/deploy/previous): $sha"
    fi

    head="$(git rev-parse HEAD)"
    [ "$head" = "$(release_file deployed)" ] \
        || refuse 65 "HEAD ($head) is not a finished deploy (storage/app/deploy/deployed): revert by hand"

    git cat-file -e "$sha^{commit}" 2>/dev/null || refuse 65 "unknown commit: $sha"

    # A migration that already ran stays in the database: going back would leave the code
    # older than the schema. A renamed, changed or deleted one is just as unsafe.
    [ -z "$(changed_migrations "$sha" HEAD)" ] || refuse 65 "migrations in the release: revert by hand"

    say "reverting: $head -> $sha (output also in $DEPLOY_LOG)"

    run_deploy "revertir $sha" DEPLOY_MODE=revert DEPLOY_REF="$sha" \
        || refuse "$?" "deploy/deploy.sh failed, see its output above or in $DEPLOY_LOG"

    head="$(git rev-parse HEAD)"
    [ "$head" = "$sha" ] || refuse 70 "HEAD is $head after the revert, expected $sha"

    write_release_file deployed "$sha"

    say "reverted: $sha"
}

# Prints, for every ERROR line of the given logs stamped at or after <since> (YYYYMMDDHHMMSS),
# only "[timestamp] level class". The message is never printed: it can carry personal data.
error_lines() { # <since> <log>...
    local since="$1"
    shift

    awk -v since="$since" '
        function unescape(s,    out, j) {
            # The context is JSON, so each backslash of the class name is written twice.
            out = ""
            while ((j = index(s, "\\\\")) > 0) {
                out = out substr(s, 1, j)
                s = substr(s, j + 2)
            }
            return out s
        }

        # Laravel line: [2026-11-27 10:00:00] production.ERROR: message {"exception":"[object] (Class(code: 0): ...
        /^\[[0-9][0-9][0-9][0-9]-[0-9][0-9]-[0-9][0-9] [0-9][0-9]:[0-9][0-9]:[0-9][0-9]\] [^ ]+\.ERROR:/ {
            stamp = substr($0, 2, 19)
            key = stamp
            gsub(/[^0-9]/, "", key)
            if (key < since) {
                next
            }

            level = $3
            sub(/:$/, "", level)

            # The context comes after the message, so the last match is the real one.
            class = "(no class)"
            marker = "\"exception\":\"[object] ("
            rest = $0
            while ((i = index(rest, marker)) > 0) {
                rest = substr(rest, i + length(marker))
                if (match(rest, /^[A-Za-z0-9_\\]+\(code:/)) {
                    class = unescape(substr(rest, 1, RLENGTH - 6))
                }
            }

            print "[" stamp "] " level " " class
        }
    ' "$@"
}

estado() {
    local since="${1:-}" label since_day file day matches="" count=0 previous deployed
    local logs=()

    # Laravel names and stamps its logs in app.timezone (Bogota); the server clock may not be.
    if [ -n "$since" ]; then
        [[ "$since" =~ ^[0-9]{14}$ ]] || not_allowed "invalid start moment, expected YYYYMMDDHHMMSS"
        label="errors since $since"
    else
        since="$(TZ=America/Bogota date +%Y%m%d)000000"
        label='errors today'
    fi

    printf 'head: %s\n' "$(git rev-parse HEAD)"

    if [ -e storage/framework/down ]; then
        echo 'maintenance: on'
    else
        echo 'maintenance: off'
    fi

    previous="$(release_file previous)"
    deployed="$(release_file deployed)"
    printf 'previous: %s\n' "${previous:-none}"
    printf 'deployed: %s\n' "${deployed:-none}"
    printf 'deploy running: %s\n' "$(lock_state)"

    # The daily channel writes laravel-<date>.log; the single channel, laravel.log.
    since_day="${since:0:4}-${since:4:2}-${since:6:2}"
    for file in storage/logs/laravel-*.log; do
        day="${file#storage/logs/laravel-}"
        day="${day%.log}"
        if [ -f "$file" ] && ! [[ "$day" < "$since_day" ]]; then
            logs+=("$file")
        fi
    done
    if [ -f storage/logs/laravel.log ]; then
        logs+=(storage/logs/laravel.log)
    fi

    if [ "${#logs[@]}" -gt 0 ]; then
        matches="$(error_lines "$since" "${logs[@]}")"
    fi
    if [ -n "$matches" ]; then
        count="$(printf '%s\n' "$matches" | wc -l | tr -d ' ')"
    fi

    printf '%s: %s\n' "$label" "$count"

    if [ "$count" -gt 0 ]; then
        printf '%s\n' "$matches" | tail -n 5 | cut -c1-200
    fi
}

order="${SSH_ORIGINAL_COMMAND:-}"

# Lowercase letters, digits and hyphens, single spaces between words: no shell metacharacter,
# quote, glob, path, tab or newline gets past this check.
[[ "$order" =~ ^[a-z0-9-]+( [a-z0-9-]+)*$ ]] || not_allowed

read -r -a words <<< "$order"

cd "$APP_DIR"

case "${words[0]} ${#words[@]}" in
    'ping 1') echo ok ;;
    'previsualizar 2') previsualizar "${words[1]}" ;;
    'desplegar 2') desplegar "${words[1]}" ;;
    'estado 1') estado ;;
    'estado 2') estado "${words[1]}" ;;
    'revertir 2') revertir "${words[1]}" ;;
    *) not_allowed ;;
esac
