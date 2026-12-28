# Maintainer production operations

These controls apply only to the project-maintained instance, not self-hosted Solder installations.

## Release deployment

Push a `vX.Y.Z` tag to authorize deployment without another approval. GitHub restricts all tag creation, updates and deletion to release maintainers. Woodpecker checks that the tag resolves to the triggering commit, the commit is on `origin/main`, and the bootstrapped application version matches the tag. To deploy an existing release manually, select **Run pipeline**, branch `main`, and set `OPERATION=deploy` and `RELEASE_TAG=vX.Y.Z`.

CI resolves Composer dependencies with a three-day cooldown, installs them, runs the application tests on PHP 8.5, and passes the exact tested lock to the SSH step through the ephemeral workspace. There is no downloadable Composer artifact. The server checks out the tested commit, installs the lock, builds frontend assets, runs migrations and optimizes caches.

## Daily dependency refresh

The Woodpecker cron `production-refresh` runs on `main` at **04:02 UTC** (`2 4 * * *`). To run it manually, select `main` and set `OPERATION=refresh` without a release tag. `main` supplies the workflow, not the application version: the pipeline reads the deployed commit and last healthy lock over SSH and tests that commit. Refresh refuses a changed deployed commit, never rebuilds assets or runs migrations, and skips installation and maintenance mode if the lock is unchanged.

Refresh audits the entire saved lock, including the development dependencies installed only in CI. A clean audit selects a routine update with the three-day cooldown; versions already in the saved lock remain eligible. For vulnerable packages, the resolver updates the affected packages and only the dependencies needed for repair. That repair may use versions less than three days old; advisory blocking stays enabled. There is no full-update fallback. CI audits the entire candidate lock before installation. A failed audit or test prevents deployment.

Release and refresh operations share a serial workflow and a server-side lock; neither cancels an active operation. After a successful origin health check the server atomically saves the installed lock as `.git/github-deployed-composer.lock`. The independent `audit` step fetches that snapshot and runs `composer audit --locked --no-dev` even after failed tests or deployment. An absent snapshot fails the audit.

## Access and runner configuration

Keep Woodpecker registration closed and admit only deployment-trusted principals. For the project, disable **Sync visibility with forge**, select **Private**, disable pull requests and cancellation, and leave all trusted capabilities off. Review instance administrators, GitHub push access and tag bypass permissions before granting access: pipeline configuration can request credentials. Public GitHub statuses report the workflow result and link; the pipeline logs, dependency details and audit findings belong in private CI.

The workflow connects as `deploy`. Provision the following **project secrets** for **tag, cron and manual** events only; keep their values out of repository files and public statuses.

| Secret | Purpose |
|---|---|
| `DEPLOY_SSH_KEY` | Dedicated restricted deployment key; authorize only its public half through technic-infra |
| `DEPLOY_KNOWN_HOSTS` | Independently verified SSH host key(s) |
| `DEPLOY_HOST`, `DEPLOY_PORT` | SSH destination and port |
| `DEPLOY_PATH` | Absolute checkout path |
| `DEPLOY_HEALTH_URL`, `DEPLOY_HEALTH_HOST` | Server-local version endpoint and virtual host |
| `DISCORD_WEBHOOK_URL` | Private deployment notification destination |

When `docker/Dockerfile` changes, build its `ci` target from the reviewed checkout **outside pipeline jobs**, in the agent's rootless Docker store. Tag it `localhost/technicsolder-ci:<sha256 of docker/Dockerfile>` and update `.woodpecker/production.yaml` before using it. Do not mount the Docker socket in steps. The default `app` image still includes frontend assets.

## Failure handling

Check the private run's `test`, `deploy` and `audit` steps separately. Discord reports the three outcomes and links to the private run; notification delivery is best-effort. The remote operation refuses tracked changes and checks the origin directly rather than weakening CDN protections.

If installation fails in maintenance mode, **do not redeploy blindly**. Inspect the private server log `.git/github-deploy.log` (mode `0600`), repair the cause, then restore service with `php artisan up` and verify the origin version. A failed readiness check does not roll back migrations or replace public endpoint monitoring; retain verified backups.
