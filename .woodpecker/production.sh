#!/usr/bin/env bash
set -euo pipefail

# Each workflow gets a separate, ephemeral workspace. Never source state as shell code.
export RUNNER_TEMP="$PWD/.production"
ssh_script=.github/scripts/production-ssh.sh
semver='[0-9]+\.[0-9]+\.[0-9]+'
sha='^[0-9a-f]{40}$'
ref=${CI_COMMIT_REF:?}

case "$1" in
    route)
        case "$CI_PIPELINE_EVENT" in
            tag)
                operation=deploy
                tag=${CI_COMMIT_TAG:?}
                [[ $ref == "refs/tags/$tag" ]]
                ;;
            cron)
                # Woodpecker filters the cron name before starting the workflow.
                [[ $ref == refs/heads/main ]]
                operation=refresh
                tag=''
                ;;
            manual)
                [[ $ref == refs/heads/main ]]
                operation=${OPERATION:?Specify OPERATION=deploy or refresh}
                tag=${RELEASE_TAG:-}
                ;;
            *) exit 2 ;;
        esac
        case "$operation" in
            deploy) [[ $tag =~ ^v${semver}$ ]] ;;
            refresh) [[ -z $tag ]] ;;
            *) exit 2 ;;
        esac
        [[ $CI_COMMIT_SHA =~ $sha && $(git rev-parse HEAD) == "$CI_COMMIT_SHA" ]]
        mkdir -m 755 "$RUNNER_TEMP"
        printf '%s\n' "$tag" > "$RUNNER_TEMP/tag"
        printf '%s\n' "$operation" > "$RUNNER_TEMP/operation"
        printf 'Selected %s for %s%s\n' "$operation" "$CI_PIPELINE_EVENT" "${tag:+ ($tag)}"
        ;;
    inspect)
        if [[ $(<"$RUNNER_TEMP/operation") == refresh ]]; then
            "$ssh_script" inspect > "$RUNNER_TEMP/deployed-commit"
            printf 'Retrieved deployed commit %s.\n' "$(<"$RUNNER_TEMP/deployed-commit")"
            "$ssh_script" deployed-lock > "$RUNNER_TEMP/deployed-composer.lock"
            echo 'Retrieved last healthy production lock.'
        fi
        ;;
    test)
        echo failure > "$RUNNER_TEMP/test.result"
        # The clone plugin makes the workspace writable. Dependency/test code must
        # not be able to replace a script run later with production credentials.
        chmod go-w .. .
        chmod -R go-w .github .woodpecker "$RUNNER_TEMP"
        install -d -o www-data -g www-data source
        home=$(mktemp -d)
        chown www-data:www-data "$home"
        as_test=(setpriv --reuid www-data --regid www-data --init-groups --no-new-privs env HOME="$home")
        commit=$("${as_test[@]}" bash .woodpecker/production.sh checkout)
        [[ $commit =~ $sha ]]
        printf '%s\n' "$commit" > "$RUNNER_TEMP/commit"
        printf 'Testing commit %s\n' "$commit"
        "${as_test[@]}" bash .woodpecker/production.sh candidate 3> "$RUNNER_TEMP/version"
        version=$(<"$RUNNER_TEMP/version")
        [[ $version =~ ^${semver}$ ]]
        tag=$(<"$RUNNER_TEMP/tag")
        [[ -z $tag || $tag == "v$version" ]]
        mkdir "$RUNNER_TEMP/production-lock"
        "${as_test[@]}" cat source/composer.lock > "$RUNNER_TEMP/production-lock/composer.lock"
        echo success > "$RUNNER_TEMP/test.result"
        ;;
    checkout)
        operation=$(<"$RUNNER_TEMP/operation")
        cd source
        git init -q
        git remote add origin "$CI_REPO_CLONE_URL"
        refs=(refs/heads/main:refs/remotes/origin/main)
        if [[ $operation == deploy ]]; then
            tag=$(<"$RUNNER_TEMP/tag")
            target="refs/tags/$tag"
            refs+=("$target:$target")
        else
            target=$(<"$RUNNER_TEMP/deployed-commit")
            [[ $target =~ $sha ]]
        fi
        git fetch --no-tags origin "${refs[@]}"
        commit=$(git rev-parse --verify "$target^{commit}")
        if [[ $CI_PIPELINE_EVENT == tag ]]; then
            [[ $commit == "$CI_COMMIT_SHA" ]]
        fi
        git merge-base --is-ancestor "$commit" origin/main
        git checkout -q --detach "$commit"
        printf '%s\n' "$commit"
        ;;
    candidate)
        cd source
        cp .env.testing .env
        ../.github/scripts/resolve-production-lock.sh "$(<"$RUNNER_TEMP/operation")"
        lock=$(sha256sum composer.lock)
        composer install --prefer-dist --no-interaction --no-progress
        composer run-script post-update-cmd
        php artisan test
        php >&3 <<'PHP'
<?php
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
echo SOLDER_VERSION, PHP_EOL;
PHP
        [[ $(sha256sum composer.lock) == "$lock" ]]
        ;;
    deploy)
        echo failure > "$RUNNER_TEMP/deploy.result"
        [[ $(<"$RUNNER_TEMP/test.result") == success ]]
        operation=$(<"$RUNNER_TEMP/operation")
        RELEASE_COMMIT=$(<"$RUNNER_TEMP/commit")
        RELEASE_VERSION=$(<"$RUNNER_TEMP/version")
        [[ $operation == deploy || $operation == refresh ]]
        [[ $RELEASE_COMMIT =~ $sha && $RELEASE_VERSION =~ ^${semver}$ ]]
        export RELEASE_COMMIT RELEASE_VERSION
        "$ssh_script" "$operation"
        echo success > "$RUNNER_TEMP/deploy.result"
        ;;
    audit)
        # No remote access if the event itself was refused. Otherwise audit the
        # last healthy server snapshot, never the CI candidate, even after failure.
        [[ -f $RUNNER_TEMP/operation ]] || exit 0
        echo failure > "$RUNNER_TEMP/audit.result"
        dir=$(mktemp -d)
        "$ssh_script" deployed-lock > "$dir/composer.lock"
        printf '{}\n' > "$dir/composer.json"
        composer --working-dir="$dir" --no-plugins --no-scripts audit --locked --no-dev
        echo success > "$RUNNER_TEMP/audit.result"
        ;;
    *) exit 2 ;;
esac
