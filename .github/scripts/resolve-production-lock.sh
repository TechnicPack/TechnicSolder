#!/usr/bin/env bash
set -euo pipefail

# Run in the release checkout. Only a refresh has a deployed lock to repair.
update=(--no-install --no-scripts --no-interaction --no-progress)
case "$1" in
    refresh)
        cp "$RUNNER_TEMP/deployed-composer.lock" composer.lock
        composer validate --strict
        # CI installs the entire lock, so dev advisories also need targeted repair.
        report=$(composer audit --locked --format=json) || {
            status=$?
            printf '%s\n' "$report" >&2
            [[ $status == 1 ]] || exit "$status"
            names=$(jq -er '.advisories | objects | select(length > 0) | keys[]' <<< "$report")
            mapfile -t affected <<< "$names"
            update+=(--minimal-changes --with-all-dependencies -- "${affected[@]}")
        }
        ;;
    deploy)
        composer validate --strict
        ;;
    *) exit 2 ;;
esac

composer update "${update[@]}"
composer audit --locked
