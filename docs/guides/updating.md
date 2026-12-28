# Updating Solder

!!! warning "Back up before every update"
    Always back up your database and mod repository before updating. If something goes wrong, you can restore from backup and try again.

## Standard Update (Bare-Metal)

Put Solder into maintenance mode, pull the latest code, update dependencies, run migrations, and bring it back up:

```bash
php artisan down
git pull
composer install --no-dev --no-interaction
npm ci
npm run build
php artisan migrate
php artisan optimize
php artisan up
```

!!! note
    If `git pull` fails because untracked files would be overwritten, you may need to reset before pulling:

    ```bash
    git reset --hard <version-tag>
    git pull
    ```

    Replace `<version-tag>` with the tag of the version you were on before the update.

## Docker Update

For Docker installations, pull the latest code and rebuild:

```bash
git pull
docker compose up -d --build
```

The container entrypoint handles migrations and optimization automatically on startup.

### PostgreSQL major upgrades in Docker

The standard `compose.yml` uses MariaDB. These steps are for the single Solder database in `compose.dev.yml` when the PostgreSQL major version changes (for example, 18 to 19 in Solder 1.5.7). A Laravel migration cannot upgrade PostgreSQL's on-disk format.

1. **Before updating**, stop Solder and all other writers, including SolderJS. Keep the old PostgreSQL service running. Use the same Compose project and database credentials throughout. From the repository root, save a private dump outside the checkout:

    ```bash
    docker compose -f compose.dev.yml stop nginx solder
    docker compose -f compose.dev.yml up -d --wait postgres
    (umask 077; set -C; docker compose -f compose.dev.yml exec -T postgres \
      sh -ec 'pg_dump -Fc -U "$POSTGRES_USER" -d "$POSTGRES_DB"' > "$HOME/solder-pg18.dump")
    ```

    Continue only if the dump succeeded. If you already updated, use the previous Compose file and matching PostgreSQL image with the original volume to make the dump. Do not run `down -v`.

2. Stop the old database, update Solder and restore into a **new** volume. Substitute your own dump path and an unused volume name for each upgrade.

    ```bash
    docker compose -f compose.dev.yml stop postgres
    git pull --ff-only
    bash docker/restore-postgres.sh "$HOME/solder-pg18.dump" technicsolder-dev_pg19
    ```

3. After the restore succeeds, set `SOLDER_POSTGRES_VOLUME=technicsolder-dev_pg19` in the project `.env` (replace any previous setting). Start the stack with `docker compose -f compose.dev.yml up -d --build`. Verify your modpacks and builds before resuming other writers. Keep the dump and original volume until you have verified the upgrade.

If the restore fails, use another unused volume name for the retry. To roll back, stop the stack, restore the previous checkout and volume setting (unset it for the original default), and start the old stack. Writes made on the new database will not be present on the old one.

## Catalog Integrity Migration

Before upgrading, put every Solder instance into maintenance mode and stop background jobs, integrations, and other processes that can write to its database. Keep them stopped until migrations finish. For Docker deployments, stop other application replicas before starting the updated container, which runs migrations automatically.

The catalog integrity migration checks for:

- Duplicate mod versions with the same mod and version label.
- Duplicate builds with the same modpack and version label.
- Duplicate links between a build and a mod version.
- Mod versions without a mod, builds without a modpack, or build membership links without an existing build or mod version.

If any check fails, this migration stops **before changing any schema or data**. The error identifies each affected relationship and an example record or duplicate key. It never deletes or merges records automatically.

Keep Solder offline, retain your backup, and review the reported records with your database administrator. Restore missing parents or correct links and version labels according to the intended catalog contents; remove records only after explicitly deciding that their data is unwanted. Rerun `php artisan migrate` after resolving the conflicts. Each run may identify further examples.

Once installed, the database rejects duplicate keys and broken references. A mod version referenced by a build cannot be deleted, nor can a mod with remaining versions or a modpack with remaining builds. Deleting a build removes its membership links, not its mod versions.

MySQL and MariaDB upgrades also align relationship columns with the existing unsigned integer IDs. Allow time for table alterations and index creation. Their schema changes are not transactional: if a database error occurs after the preflight succeeds, keep writers stopped and restore the backup or have your database administrator repair the partially applied migration before retrying. Rolling back removes the new constraints but keeps unsigned relationship columns, avoiding truncation of IDs created after the upgrade.

## Branch Rename

The `dev` branch has been renamed to `main`, and the `master` branch has been removed. If your local clone still tracks the old branch, update it with:

```bash
git branch -m dev main
git fetch origin
git branch -u origin/main main
git remote set-head origin -a
```

## Version-Specific Notes

### v1.0.0

**Use PHP 8.5 (8.4 minimum), Node.js 26 LTS, and npm.**

- Laravel upgraded from 12 to **13**
- Frontend rebuilt with **Vite 8**, Tailwind CSS v4, and Alpine.js — `npm ci && npm run build` is now a required deployment step
- Authentication replaced with **Laravel Fortify** (2FA support) and **Laravel Sanctum** (API tokens)
- New environment variables: `MAIL_ENABLED`, `SOLDER_CORS_ORIGINS`, `SOLDER_INITIAL_ADMIN_EMAIL`, `SOLDER_INITIAL_ADMIN_PASSWORD`
- Password policy now requires minimum 8 characters and checks against breached databases
- Docker: Redis image replaced by **Valkey**

Run `php artisan migrate` to create the new `personal_access_tokens`, `password_reset_tokens` tables and add 2FA columns to `users`.

### v0.8.0

**Requires PHP 8.2+.** Install PHP 8.2 or later and configure your web server to use it.

You must also update your `.env` file:

1. Rename `BROADCAST_DRIVER` to `BROADCAST_CONNECTION`:

    ```ini
    # Before
    BROADCAST_DRIVER=log
    # After
    BROADCAST_CONNECTION=log
    ```

2. Rename `CACHE_DRIVER` to `CACHE_STORE`:

    ```ini
    # Before
    CACHE_DRIVER=file
    # After
    CACHE_STORE=file
    ```

3. Add the following line (see `.env.example` for details):

    ```ini
    HASH_VERIFY=false
    ```

### v0.7.15

**Requires PHP 8.1+.** Install PHP 8.1 or later and configure your web server to use it.

### v0.7.8

**Requires PHP 8.0+.** Install PHP 8.0 or later and configure your web server to use it.

### Pre-v0.7

!!! danger "Full reinstall required"
    Updating from versions before v0.7 requires a complete reinstall. Back up your database and modpack resources (images), delete the Solder installation, and follow the [Getting Started](../getting-started/index.md) guide to install fresh.

After reinstalling, you will need to fix the Laravel migration table. The old table was named `laravel_migrations` with three columns (`bundle`, `name`, `batch`). The new table is named `migrations` with two columns (`migration`, `batch`).

To migrate the old table:

1. Delete the `bundle` column.
2. Rename the `name` column to `migration`.
3. Rename the table:

    ```sql
    ALTER TABLE laravel_migrations DROP COLUMN bundle;
    ALTER TABLE laravel_migrations CHANGE name migration VARCHAR(255);
    RENAME TABLE laravel_migrations TO migrations;
    ```

4. Run `php artisan migrate` to apply any remaining migrations.
