# Maintainer Production Operations

This document applies only to the project-maintained production instance. It is
not part of the installation or contribution instructions for other Solder users.

## Release deployment

The `Production` GitHub Actions workflow deploys `vX.Y.Z` tags. It can also be
started manually with operation `deploy` and an existing release tag.

The tagged commit must belong to `main` and its application version must match
the tag. CI resolves Composer dependencies with a seven-day release cooldown,
runs the tests on PHP 8.5, and passes the tested lockfile to production. The
server checks out the exact tested commit and runs `composer install`, builds
frontend assets, applies migrations and optimizes caches.

## Daily dependency refresh

At **04:02 Europe/Lisbon** each day, including daylight-saving adjustments, the
workflow refreshes Composer dependencies for the **currently deployed commit**.
It can also be started manually with operation `refresh`; no tag is required.
GitHub scheduled jobs can be delayed by runner availability.

The workflow reads the deployed commit and its last healthy lock over SSH,
then checks out that commit in CI. It audits runtime dependencies in the lock
before choosing how to refresh them. It installs and tests the audited candidate
in CI before passing the exact lock to production. The refresh does not advance
application code, rebuild frontend assets, or run application migrations. If
production changed while CI was testing, the refresh fails rather than touching
a different release. An unchanged lockfile skips installation and maintenance mode.

When the deployed audit passes, the routine update keeps the seven-day cooldown
for new versions. Versions already in the deployed lock remain eligible, so a
recent security fix need not be downgraded or pinned.

When the audit identifies vulnerable runtime packages, Composer starts from the
deployed lock and updates those packages, changing their dependencies only as
needed. This targeted repair can install versions less than seven days old;
advisory blocking stays enabled. There is no full-update fallback or manual
exception list. If the repair cannot resolve, the candidate fails its audit,
or tests fail, nothing is deployed. The logs show the deployed advisories.

Release deployments and refreshes share a concurrency group and a server-side
lock. Neither cancels an active production operation.

After the origin health check passes, production atomically saves the installed
lockfile as `.git/github-deployed-composer.lock`. The workflow audits that
snapshot with `composer audit --locked --no-dev`, even when a later refresh
cannot resolve dependencies. An absent snapshot fails the audit rather than
substituting an unverified lockfile. See the `audit` job for package advisories.

## Environment configuration

Configure a GitHub environment named `production`, restricted to tags matching
`v*` and the `main` branch for manual and scheduled runs. Review who can push
those refs and approve deployments.

Every entry below is an **environment secret**, including server metadata.
Do not put target values in repository variables, workflow defaults, or docs.

| Secret | Purpose |
|---|---|
| `DEPLOY_SSH_KEY` | Dedicated deployment private key managed with technic-infra |
| `DEPLOY_KNOWN_HOSTS` | Host keys verified through technic-infra, not a blind network scan |
| `DEPLOY_HOST` | SSH hostname or address |
| `DEPLOY_PORT` | SSH port |
| `DEPLOY_USER` | SSH account |
| `DEPLOY_PATH` | Absolute path to the existing checkout |
| `DEPLOY_HEALTH_URL` | Server-local HTTP(S) version endpoint, reached through SSH |
| `DEPLOY_HEALTH_HOST` | HTTP Host header for the application's virtual host |
| `DISCORD_WEBHOOK_URL` | Production notification webhook |

The deployment account needs Git, Composer, PHP 8.5, Node.js 26, npm, curl, flock,
SFTP, and write access to the checkout. It does not need sudo or SSH forwarding.
Coordinate key rotation and retirement of old authorizations with technic-infra.

## Failure handling and verification

Operations refuse tracked local changes. Before installation, the application
enters maintenance mode. A failure during changes leaves maintenance mode
enabled: inspect the private `.git/github-deploy.log`, repair the failure, then
restore service with `php artisan up`. The log is mode 0600 and is not published
to Actions. Database migrations are not automatically rolled back; keep verified
backups before releases.

After restoring service, the workflow checks the nginx/PHP origin's release
version through SSH. This avoids CDN browser challenges without weakening WAF
rules. A failed readiness check reports failure; it does not undo the release or
replace monitoring of the public endpoint.

Discord distinguishes a failed deployment from a successful deployment with a
failed production dependency audit. Email uses GitHub Actions notifications:
enable email for failed workflow runs in GitHub
notification settings. No SMTP credential is required.
