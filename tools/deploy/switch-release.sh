#!/usr/bin/env bash
# Sourced by a deployment script after all build/migration checks succeed.
# Requires base, release and a health_check function. Never modifies the DB.
switch_release() {
    [[ -d "$base/releases" && ! -L "$base/releases" ]] || return 2
    [[ "$(realpath "$release")" == "$base/releases/"* && -d "$release" ]] || return 2
    local previous candidate rollback
    previous="$(readlink "$base/current" || true)"
    if [[ -n "$previous" ]]; then
        [[ "$previous" == "$base/releases/"* && -d "$previous" ]] || return 2
        [[ "$(realpath "$previous")" == "$previous" ]] || return 2
    fi
    # A revision directory is immutable once activated. Never rsync/extract over it.
    [[ "$previous" != "$release" ]] || { echo 'Revision already active; refusing mutation'; return 2; }
    candidate="$base/current.next.$$"
    [[ ! -e "$candidate" && ! -L "$candidate" ]] || return 2
    ln -s "$release" "$candidate" || return
    mv -Tf "$candidate" "$base/current" || { unlink "$candidate"; return 1; }
    if health_check; then
        if [[ -n "$previous" ]]; then
            rollback="$base/previous.next.$$"
            [[ ! -e "$rollback" && ! -L "$rollback" ]] || return 2
            ln -s "$previous" "$rollback" && mv -Tf "$rollback" "$base/previous" || return 1
        fi
        return 0
    fi
    if [[ -n "$previous" ]]; then
        rollback="$base/current.rollback.$$"
        [[ ! -e "$rollback" && ! -L "$rollback" ]] || return 2
        ln -s "$previous" "$rollback" && mv -Tf "$rollback" "$base/current" || return 1
        echo 'Restored previous code; database migrations were not reversed.'
    else
        echo 'No prior release exists; manual recovery is required.' >&2
    fi
    return 1
}
