#!/usr/bin/env bash
set -euo pipefail

if [[ $# != 2 || ! -s $1 || ! $2 =~ ^[a-zA-Z0-9][a-zA-Z0-9_.-]+$ ]]; then
    echo "Usage: bash $0 <pg_dump -Fc archive> <new volume name>" >&2
    exit 1
fi

export SOLDER_POSTGRES_VOLUME=$2
volumes=$(docker volume ls --format '{{.Name}}')
if grep -Fxq -- "$2" <<< "$volumes"; then
    echo "Refusing to restore into existing volume: $2" >&2
    exit 1
fi

# A one-off container uses the new image and credentials without publishing ports.
container=$(docker compose -f compose.dev.yml run -d --no-deps postgres)
cleanup() {
    docker stop -t 60 "$container" >/dev/null
    docker rm "$container" >/dev/null
}
trap cleanup EXIT

# The temporary server used by initdb only listens on a Unix socket.
docker exec "$container" sh -ec '
    for i in $(seq 1 60); do
        if pg_isready -q -h 127.0.0.1 -U "$POSTGRES_USER" -d "$POSTGRES_DB"; then exit 0; fi
        sleep 1
    done
    echo "PostgreSQL did not become ready" >&2
    exit 1
'
docker exec -i "$container" sh -ec '
    pg_restore --single-transaction --no-owner --no-privileges -U "$POSTGRES_USER" -d "$POSTGRES_DB"
' < "$1"
echo "Restored Solder. Set SOLDER_POSTGRES_VOLUME=$2 in .env before starting Compose."
