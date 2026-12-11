#!/usr/bin/env bash
set -euo pipefail

mode=${1:-}
if [[ "$mode" == inspect ]]; then
    [[ $# == 2 ]]
    cd "$2"
    git diff --exit-code --quiet
    git diff --cached --exit-code --quiet
    git rev-parse HEAD
    exit 0
fi
if [[ "$mode" == deployed-lock ]]; then
    [[ $# == 2 ]]
    cat -- "$2/.git/github-deployed-composer.lock"
    exit 0
fi

# All target metadata is supplied over SSH, never stored in the repository.
if [[ $# != 7 || ! $2 =~ ^[0-9a-f]{40}$ || ! -f $3 || ! -d $4 ]]; then
    echo 'Usage: deploy-production.sh MODE COMMIT LOCKFILE DEPLOY_PATH VERSION HEALTH_URL HEALTH_HOST' >&2
    exit 1
fi
[[ "$mode" == deploy || "$mode" == refresh ]]
commit=$2
lockfile=$(realpath "$3")
export RELEASE_VERSION=$5
health_url=$6
health_host=$7
[[ "$RELEASE_VERSION" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]]
[[ "$health_url" == http://* || "$health_url" == https://* ]]
[[ "$health_host" =~ ^[a-zA-Z0-9][a-zA-Z0-9.-]*$ ]]
cd "$4"

# Refuse to overwrite local changes or overlap another deployment.
exec 9>.git/github-deploy.lock
flock -n 9
git diff --exit-code --quiet
git diff --cached --exit-code --quiet
if [[ "$mode" == refresh && $(git rev-parse HEAD) != "$commit" ]]; then
    echo 'Production changed while dependency tests ran; refusing to refresh a different release.' >&2
    exit 1
fi

# Stream command output to private CI and retain a server-side recovery copy.
install -m 600 /dev/null .git/github-deploy.log
exec > >(tee -a .git/github-deploy.log) 2>&1
php -r 'exit(PHP_MAJOR_VERSION === 8 && PHP_MINOR_VERSION === 5 ? 0 : 1);'
[[ $(node --version) == v26.* ]]
composer --version >/dev/null
npm --version >/dev/null
curl --version >/dev/null

git fetch origin main --tags
git cat-file -e "${commit}^{commit}"
git merge-base --is-ancestor "$commit" FETCH_HEAD

# Resolve dependencies in CI, never independently on the production server.
# Once maintenance starts, a failed deployment deliberately stays offline:
# restoring code alone cannot safely undo a database migration.
printf 'Applying tested %s for commit %s\n' "$mode" "$commit"
if [[ "$mode" == deploy ]] || ! cmp -s "$lockfile" composer.lock; then
    php artisan down --retry=60
    trap 'echo "Deployment failed; maintenance mode is retained. Inspect the failure before restoring service." >&2' ERR
    if [[ "$mode" == deploy ]]; then
        git checkout --detach "$commit"
    fi
    cp "$lockfile" composer.lock
    composer install --no-dev --prefer-dist --no-interaction --no-progress --optimize-autoloader
    php artisan vendor:publish --tag=laravel-assets --force
    if [[ "$mode" == deploy ]]; then
        npm ci
        npm run build
        php artisan migrate --force
    fi
    php artisan optimize
    php artisan up
    trap - ERR
else
    echo 'Dependency lock unchanged; skipping installation.'
fi

# Probe the actual nginx/PHP origin through SSH. Public CDN challenges are not
# application health failures, and bypassing the CDN's security policy is not
# required for this server-local readiness check.
for _ in 1 2 3 4 5; do
    # shellcheck disable=SC2016
    if curl --noproxy '*' --fail --silent --max-time 10 --header "Host: $health_host" "$health_url" |
        php -r '$response = json_decode(stream_get_contents(STDIN), true); exit(is_array($response) && ($response["api"] ?? null) === "TechnicSolder" && ($response["version"] ?? null) === getenv("RELEASE_VERSION") ? 0 : 1);'; then
        install -m 600 composer.lock .git/github-deployed-composer.lock.new
        mv -f .git/github-deployed-composer.lock{.new,}
        echo 'Origin health passed; installed lock saved.'
        exit 0
    fi
    sleep 2
done
echo 'Origin did not report the expected release version.' >&2
exit 1
