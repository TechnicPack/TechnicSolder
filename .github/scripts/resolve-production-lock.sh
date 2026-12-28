#!/usr/bin/env bash
set -euo pipefail

# Run in the release checkout. Only a refresh has a deployed lock to repair.
update=(--no-install --no-scripts --no-interaction --no-progress)
export COMPOSER_POLICY_COOLDOWN_PERIOD='3 days'
allow_deployed_versions() {
    local rules
    rules=$(jq -ce 'INDEX(.packages[], .["packages-dev"][]; .name) | map_values({constraint: ("=" + .version)})' "$RUNNER_TEMP/deployed-composer.lock")
    composer config --global --json policy.cooldown.ignore "$rules"
}
case "$1" in
    refresh)
        cp "$RUNNER_TEMP/deployed-composer.lock" composer.lock
        composer validate --strict
        # CI installs the entire lock, so dev advisories also need targeted repair.
        if report=$(composer audit --locked --format=json); then
            # A full update would otherwise reject even an already deployed fix.
            allow_deployed_versions
        else
            status=$?
            printf '%s\n' "$report" >&2
            [[ $status == 1 ]] || exit "$status"
            # Non-advisory findings and audit errors must not trigger a bypass.
            names=$(jq -er '.advisories | objects | select(length > 0) | keys[]' <<< "$report")
            mapfile -t affected <<< "$names"
            update+=(--minimal-changes --with-all-dependencies --no-cooldown -- "${affected[@]}")
        fi
        ;;
    deploy)
        composer validate --strict
        allow_deployed_versions
        ;;
    *) exit 2 ;;
esac

composer update "${update[@]}"
composer audit --locked
