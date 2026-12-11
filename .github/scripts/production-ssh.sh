#!/usr/bin/env bash
set -euo pipefail

mode=${1:-}
[[ "$mode" == inspect || "$mode" == deployed-lock || "$mode" == deploy || "$mode" == refresh ]]
[[ "$DEPLOY_HOST" =~ ^[a-zA-Z0-9][a-zA-Z0-9.-]*$ ]]
[[ "$DEPLOY_USER" =~ ^[a-z_][a-z0-9_-]*$ ]]
[[ "$DEPLOY_PORT" =~ ^[0-9]{1,5}$ ]]
(( 10#$DEPLOY_PORT > 0 && 10#$DEPLOY_PORT <= 65535 ))
[[ -n "$SSH_PRIVATE_KEY" && -n "$SSH_KNOWN_HOSTS" && "$DEPLOY_PATH" == /* ]]
script_dir=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)
ssh_dir=$(mktemp -d)
remote_tmp=
target="$DEPLOY_USER@$DEPLOY_HOST"
ssh_options=(-F /dev/null -i "$ssh_dir/key" -o "Port=$DEPLOY_PORT" -o BatchMode=yes -o IdentitiesOnly=yes -o StrictHostKeyChecking=yes -o "UserKnownHostsFile=$ssh_dir/known_hosts" -o ConnectTimeout=15 -o ServerAliveInterval=15 -o ServerAliveCountMax=3)
cleanup() {
    status=$?
    if [[ -n "$remote_tmp" ]]; then
        printf 'rm -f %q; rmdir %q\n' "$remote_tmp/composer.lock" "$remote_tmp" |
            ssh "${ssh_options[@]}" "$target" bash >/dev/null 2>&1 || true
    fi
    rm -rf "$ssh_dir"
    exit "$status"
}
trap cleanup EXIT
printf '%s\n' "$SSH_PRIVATE_KEY" > "$ssh_dir/key"
printf '%s\n' "$SSH_KNOWN_HOSTS" > "$ssh_dir/known_hosts"
chmod 600 "$ssh_dir/key" "$ssh_dir/known_hosts"

if [[ "$mode" == inspect || "$mode" == deployed-lock ]]; then
    arguments=("$mode" "$DEPLOY_PATH")
else
    candidate=$(ssh "${ssh_options[@]}" "$target" 'mktemp -d /tmp/technic-solder.XXXXXXXXXX' 2> "$ssh_dir/error.log")
    [[ "$candidate" =~ ^/tmp/technic-solder\.[a-zA-Z0-9]+$ ]]
    remote_tmp=$candidate
    scp "${ssh_options[@]}" "$RUNNER_TEMP/production-lock/composer.lock" "$target:$remote_tmp/composer.lock" > "$ssh_dir/transfer.log" 2>&1
    arguments=("$mode" "$RELEASE_COMMIT" "$remote_tmp/composer.lock" "$DEPLOY_PATH" "$RELEASE_VERSION" "$HEALTH_URL" "$HEALTH_HOST")
fi

output="$ssh_dir/result.log"
if [[ "$mode" == deploy || "$mode" == refresh ]]; then
    output=/dev/stdout
fi
if ! {
    printf 'set --'
    printf ' %q' "${arguments[@]}"
    printf '\n'
    cat "$script_dir/deploy-production.sh"
} | ssh "${ssh_options[@]}" "$target" bash > "$output" 2> "$ssh_dir/error.log"; then
    echo 'Remote operation failed. Inspect the private server deployment log before restoring service.' >&2
    exit 1
fi
if [[ "$mode" == inspect ]]; then
    commit=$(cat "$ssh_dir/result.log")
    [[ "$commit" =~ ^[0-9a-f]{40}$ ]]
    printf '%s\n' "$commit"
elif [[ "$mode" == deployed-lock ]]; then
    cat "$ssh_dir/result.log"
fi
