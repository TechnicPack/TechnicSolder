# Bare-Metal Installation

!!! tip "Docker is the recommended approach"
    The fastest way to get Solder running is with Docker. See the [Docker setup guide](docker.md) for a streamlined installation that handles dependencies, migrations, and initial setup automatically.

This guide walks through installing Technic Solder directly on a Linux server.

!!! warning
    Solder must be installed on a server that is always running and online. If your Solder instance is not reachable, your modpack will not be available in the Technic Launcher.

!!! note
    Running Solder on Windows is not supported and no help will be provided.

## Requirements

- **Git**
- **PHP 8.5** recommended (8.4 minimum)
- **Composer** ([getcomposer.org](https://getcomposer.org/))
- **Node.js 26 LTS** and **npm** ([nodejs.org](https://nodejs.org/))
- **unzip**
- **A MariaDB, MySQL, or PostgreSQL database**

### Required PHP Extensions

BCMath, cURL, ctype, fileinfo, mbstring, OpenSSL, PDO, Tokenizer, XML, ZIP

Install the PHP Redis extension only if you use Redis or Valkey for caching, sessions, or queues. The default file cache, file sessions, and synchronous queue do not need it.

### Example: Ubuntu LTS

These commands target Ubuntu 26.04 LTS and use the [Sury PHP repository](https://packages.sury.org/php/README.txt).

```bash
# Install prerequisites and the repository signing key
sudo apt update
sudo apt install lsb-release ca-certificates curl
curl -fsSLo /tmp/debsuryorg-archive-keyring.deb \
    https://packages.sury.org/debsuryorg-archive-keyring.deb
sudo dpkg -i /tmp/debsuryorg-archive-keyring.deb

# Add the PHP repository for your Ubuntu release
echo "deb [signed-by=/usr/share/keyrings/debsuryorg-archive-keyring.gpg] https://packages.sury.org/php/ $(lsb_release -sc) main" | \
    sudo tee /etc/apt/sources.list.d/php.list
sudo apt update

# If you're using PostgreSQL, replace php8.5-mysql with php8.5-pgsql
sudo apt install git unzip php8.5 php8.5-bcmath php8.5-cli php8.5-curl \
    php8.5-fpm php8.5-mbstring php8.5-mysql php8.5-xml php8.5-zip

# Only if using Redis or Valkey
sudo apt install php8.5-redis
```

## Installing Node.js

Install **Node.js 26 LTS** and its bundled npm using the [official Node.js installation guide](https://nodejs.org/en/download). Select the 26 LTS release rather than Current.

Verify the installed versions before building Solder:

```bash
node --version # Expected: v26.x.x
npm --version
```

## Installing Composer

Solder uses Composer to manage PHP dependencies. Install it using [the official guide](https://getcomposer.org/doc/00-intro.md#installation-linux-unix-macos). Installing Composer globally is recommended.

If you already have Composer installed, make sure it is up to date:

```bash
# Globally installed
sudo composer self-update

# Locally installed
php composer.phar self-update
```

The rest of this guide assumes a global Composer installation. Adjust commands accordingly if you installed it locally.

## Installing Solder

Clone the repository and install dependencies:

```bash
git clone https://github.com/TechnicPack/TechnicSolder.git
cd TechnicSolder
composer install --no-dev --no-interaction
npm ci
npm run build
```

!!! note
    If you want to help develop Solder, omit `--no-dev` to include development dependencies.

## Configuring Solder

Solder is configured through a `.env` file. Create one from the example:

```bash
cp .env.example .env
```

Open `.env` in your text editor and update the variables listed below. Leave any variables not in this table at their default values.

| Variable | Description |
|----------|-------------|
| `APP_URL` | The URL where Solder will be accessible (e.g. `https://solder.example.com`). |
| `DB_CONNECTION` | Database type: `mariadb`, `mysql`, or `pgsql`. |
| `DB_HOST` | Database server IP. Use `127.0.0.1` if running on the same server. |
| `DB_PORT` | Database port. `3306` for MySQL/MariaDB, `5432` for PostgreSQL. |
| `DB_DATABASE` | Name of your database. |
| `DB_USERNAME` | Database username. |
| `DB_PASSWORD` | Database password. |
| `CACHE_STORE` | Cache backend. Use `file` for local storage or `redis` (recommended) if you have a Redis server. |
| `SESSION_DRIVER` | Session backend. Same options as `CACHE_STORE`. |
| `REDIS_HOST` | Redis server IP (if using Redis). |
| `REDIS_PASSWORD` | Redis password, if one is set. |
| `REDIS_PORT` | Redis server port (default `6379`). |
| `SOLDER_REPO_LOCATION` | Path or URL to your mod repository (see below). |
| `SOLDER_MIRROR_URL` | Web-accessible URL to your mod repository (see below). |
| `SOLDER_MD5_CONNECT_TIMEOUT` | Seconds to wait before giving up on a remote MD5 checksum calculation. |

### Repository location and mirror URL

- **`SOLDER_REPO_LOCATION`** points to where your mod files are stored. If Solder is on the same server as your mod repository, use the absolute filesystem path (e.g. `/var/www/mods/`). This is faster because MD5 checksums are calculated locally. If your mods are hosted elsewhere, use the web-accessible URL instead. A trailing slash is recommended but will be added automatically if omitted.

- **`SOLDER_MIRROR_URL`** is the web-accessible URL that players' launchers will use to download mods (e.g. `https://mods.example.com/`). If you used a URL for the repo location, you can use the same value here. A trailing slash is recommended but will be added automatically if omitted.

## Generate Application Key

Solder requires an encryption key to function. Generate one automatically:

```bash
php artisan key:generate
```

This sets the `APP_KEY` value in your `.env` file.

## Database Setup

Create a database for Solder. The default `DB_DATABASE` in `.env.example` is `laravel` — you'll likely want to change this to something like `solder`. Use any name as long as it matches `DB_DATABASE` in your `.env`.

Instructions for creating the database vary by database server and are not covered here.

Once your database is ready, run the migration to create all required tables:

```bash
php artisan migrate --force
```

!!! note
    The `--force` flag is needed because Solder runs in production mode by default. It is safe to use here.

## Initial Setup

After migrating, run the setup command to create the initial admin user:

```bash
php artisan solder:setup
```

This will interactively prompt for an email and password.

In non-interactive mode (e.g. Docker, CI scripts), a random password is generated and printed to the console. You can provide credentials via environment variables instead:

```bash
SOLDER_INITIAL_ADMIN_EMAIL=admin@example.com
SOLDER_INITIAL_ADMIN_PASSWORD=your-secure-password
```

!!! warning
    Change these credentials immediately after your first login.

## Web Server Configuration

Your web server (nginx or Apache) needs to be configured to serve Solder's `public/` directory and pass PHP requests to PHP-FPM.

See [Example Web Server Configs](../guides/web-server-configs.md) for complete nginx and Apache configuration examples.

### File permissions

Your web server user needs:

- **Read** access to the entire Solder directory
- **Read and write** access to `storage/` and `bootstrap/cache/`

```bash
# Example: set ownership to the www-data user
sudo chown -R www-data:www-data /path/to/TechnicSolder/storage
sudo chown -R www-data:www-data /path/to/TechnicSolder/bootstrap/cache
```

### HTTPS

If you use HTTPS (recommended), make sure `APP_URL` in your `.env` starts with `https://`.

!!! warning
    If Solder is behind a load balancer or reverse proxy that terminates TLS (e.g. Cloudflare), you may need to configure your PHP-FPM pool with the `HTTPS` environment variable. See the [web server configs guide](../guides/web-server-configs.md) for details.

## Optimize

Cache Solder's configuration, routes, and views for better performance:

```bash
php artisan optimize
```

## Keeping Solder Updated

Solder's dependencies are frequently updated. Set up a cron job (or similar) to keep them current:

```bash
cd /path/to/TechnicSolder && composer update --no-dev --no-interaction && npm ci && npm run build && php artisan optimize
```

!!! tip
    You can also pull the latest Solder code at the same time by adding `git pull` before `composer update`.
