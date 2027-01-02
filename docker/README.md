# LaraOwl deployment

LaraOwl's Docker stack runs **FrankenPHP Classic** on PHP 8.4. Laravel boots for each HTTP request. Horizon, the scheduler and Reverb run in separate containers. You can monitor applications that use Laravel Octane with the LaraOwl client.

## Start Docker

Use Docker Compose 2.24.4 or later. From a clean checkout, copy `.env.production.example` to `.env` once. Run `openssl rand -base64 32` and prefix the result with `base64:` for `APP_KEY`. Preserve this key across upgrades. Set a real hostname, HTTPS URL, unique Reverb credentials, database password and Redis password. Point the dashboard domain and its `ws.` subdomain to the host. Keep only Caddy publicly accessible on ports 80 and 443.

PostgreSQL uses the included defaults. For a fresh MySQL installation on Linux or macOS, set these values in the same file.

```dotenv
COMPOSE_FILE=docker-compose.yaml:docker-compose.mysql.yaml
DB_CONNECTION=mysql
DB_HOST=db
DB_PORT=3306
DB_DATABASE=laraowl
DB_USERNAME=laraowl
```

Use a non-root database user. Windows uses a semicolon between Compose file names. Changing database engines selects a separate volume. It does not migrate existing data. Back up the original database and plan an explicit data transfer before switching engines.

```bash
docker compose config --quiet
docker compose build app caddy
docker compose up -d --wait
docker compose ps
docker compose exec app php artisan horizon:status
curl -fsS https://your-production-domain.com/up
```

The app applies migrations before starting its web process. Caddy serves uploads from shared storage and routes WebSocket requests to Reverb. The image includes public assets, so rebuild both images when changing frontend variables. If startup fails, inspect `docker compose logs --tail 100 app caddy horizon db redis`.

## Upgrade Docker

For **v1.4.0 → v1.5.1**, review the [migration requirements and rollback plan](../RELEASE_NOTES.md#upgrade-from-v140) before rebuilding. Keep the SDKs on their current versions until the new server is healthy. Plan disk space for the PostgreSQL index and the first advisory download.

Back up your database, storage, key and configuration. Remove any old runtime selector and web worker settings from the server environment. Earlier Docker deployments used Bitnami Redis. Drain queued jobs and back up Redis before changing images. Check data format and volume ownership before starting the new Redis service. The new Debian app containers use UID 33 for www-data. Check write access on an existing storage volume from Alpine.

Rebuild and recreate the services after you update the checkout.

```bash
docker compose build app caddy
docker compose up -d --wait
```

Check the migration status, long-running services and schedule before upgrading clients.

```sh
docker compose ps
docker compose exec app php artisan migrate:status
docker compose exec schedule-worker php artisan schedule:list
```

Verify that `app`, `horizon`, `schedule-worker` and `reverb` are healthy. Follow the [feed setup and client checks](../RELEASE_NOTES.md#2-configure-the-server). Verify a test request and live updates. Keep your existing volumes and application key.

## Run without Docker

Install Laravel dependencies with `composer install --no-dev --optimize-autoloader`, set the application key and database settings, run `php artisan migrate --force`, then run `npm install` and `npm run build`. Start Horizon or a queue worker, Reverb and the scheduler under a process manager. Serve only the public directory and forward WebSocket traffic to Reverb.

### FrankenPHP Classic

Install FrankenPHP with the database and Redis extensions. Use a Caddyfile like this and run `frankenphp run --config Caddyfile` from your application root.

```caddyfile
{
    frankenphp
}
monitor.example.com {
    root * /srv/laraowl/public
    php_server
}
ws.monitor.example.com {
    reverse_proxy 127.0.0.1:8080
}
```
