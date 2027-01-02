# LaraOwl v1.5.1

This release adds Live Requests and fixes three dashboard failures.

## Live Requests

Open **Requests → Live** to follow individual requests. Thanks to [@iamoracle](https://github.com/iamoracle) for the original feed in [#62](https://github.com/laraowl/laraowl/pull/62).

- Filter by user ID, status, method or search text. Select a request to inspect its timeline in a side panel.
- Slow rows use the route threshold in milliseconds. Routes without a setting use one second. Disabled thresholds stay off.
- Pause freezes updates. Clear hides existing rows locally until you reload or change filters. Hidden tabs stop live reads and catch up on return.

## Login and proxy settings

Thanks to Anthony Bär for [#63](https://github.com/laraowl/laraowl/pull/63). Fortify now groups login attempts by account and IP when it resolves an existing user. Laravel reads `LARAOWL_TRUSTED_PROXY` through configuration so the setting survives configuration caching. Only the forwarded scheme is trusted.

## Retention and cache events

Thanks to S M Rishad for the pruning and cache fixes from [#61](https://github.com/laraowl/laraowl/pull/61).

- Record pruning uses a fixed cutoff and processes up to 64 projects per batch. Records that expire during cleanup wait until the next run. A retention setting of zero keeps records.
- LaraOwl ignores identifiable Laravel `Cache::flexible()` timestamp keys before counting or storing new events. Existing totals stay unchanged. The server cannot distinguish these keys if the SDK has already masked them.

## Dashboard fixes

- [#67](https://github.com/laraowl/laraowl/issues/67) — MySQL can now calculate totals for both the selected and previous time windows. LaraOwl quotes the reserved SQL alias using the database driver.
- [#68](https://github.com/laraowl/laraowl/issues/68) — Relative charts include the current minute on PHP 8.5. Date calculations retain immutable Carbon results when advancing minutes and days.
- [#69](https://github.com/laraowl/laraowl/issues/69) — Cached dashboards preserve the active users, impacted users and recent issues lists. Invalid snapshots are rebuilt on demand. Thanks to [@SanzarRehman](https://github.com/SanzarRehman) for the JSON cache fix and regression test in [#70](https://github.com/laraowl/laraowl/pull/70).

## Upgrade from v1.5.0

Update the Community server, rebuild frontend assets and refresh the configuration cache if enabled. Restart long-running processes. Docker users can follow the [Docker upgrade steps](docker/README.md#upgrade-docker). This patch adds no migrations, SDK changes or environment variables. Old dashboard snapshots expire under their previous key. No Redis flush is required.

Open a project dashboard twice within the cache lifetime and check the user lists, recent issues and previous period. Try both a relative window and a custom date range. Verify login and HTTPS behind your proxy, then open **Requests → Live**. Check retention counts with `php artisan model:prune --model='App\Models\Record' --pretend` on the server before the next scheduled run. To roll back this patch, restore the v1.5.0 application and restart the workers.

## Upgrade from v1.4.0

Follow the full checklist below when skipping v1.5.0. See the [v1.5.0 feature notes](https://github.com/laraowl/laraowl/blob/v1.5.0/RELEASE_NOTES.md) for the original changes.

### 1. Prepare the server

Back up the database, storage, environment, application key and queue state. Keep the previous build available. Drain or pause old workers during the switch. Preserve the existing database engine, volumes and `APP_KEY`.

The migrations add security context and correlation windows, release totals and alert ownership, request reports, daily and partial summaries, failure links, a PostgreSQL request-user index, dependency monitoring, lifecycle tables, a team alert threshold and a default vulnerability rule for existing projects. PostgreSQL installations need permission to create functions, triggers and indexes. Allow time and disk space for the concurrent index build. Run the migrations outside an enclosing transaction.

**Docker Compose** — From the updated checkout, use the same Compose files as the existing installation. The app runs migrations on startup.

```sh
docker compose build app caddy
docker compose up -d --wait
docker compose exec app php artisan migrate:status
docker compose exec schedule-worker php artisan schedule:list
```

**Other installations** — Build in the new release directory with the existing environment. The scheduler needs PHP ZIP for OSV archives, DOM for upstream support tables and a writable temporary directory.

```sh
composer install --no-dev --optimize-autoloader
npm ci
npm run build
php artisan migrate --force
php artisan config:cache
php artisan migrate:status
php artisan schedule:list
```

Switch the web process, Horizon or queue workers, Reverb and the scheduler to the same build. Run one scheduler using `schedule:work` or the existing minute cron. It maintains request summaries and prunes security windows and failure links. Existing records are not reprocessed into failure issues.

### 2. Configure the server

| Server variable | Default | Purpose |
| --- | --- | --- |
| `LARAOWL_DEPENDENCY_MONITORING` | `true` | Accept inventories and schedule dependency checks |
| `LARAOWL_ADVISORY_SYNC` | `true` | Schedule outbound advisory and lifecycle refreshes |
| `LARAOWL_INVENTORY_TTL_HOURS` | `48` | Treat older instances as stale, with a minimum of 24 hours |
| `LARAOWL_MEDIUM_DEPENDENCY_ISSUES` | `false` | Include medium findings in the default Issue threshold |
| `LARAOWL_DEPENDENCY_ALERT_LEVEL` | `high` | Minimum vulnerability severity for alerts. Choose `critical`, `high`, `medium`, `low` or `none`. Project overrides team, then server. |
| `LARAOWL_REQUESTS_CACHE_SECONDS` | `5` | Reuse long-range Requests results. Set to `0` to disable this cache |

The scheduler refreshes OSV and Packagist hourly and lifecycle data daily, with hourly retries for failed sources. Packagist runs at minute 23. It downloads the full index on first use and once a week to reconcile removals. Other runs request only changes since the last successful sync with a five-minute overlap. Run `php artisan dependencies:packagist --full` on the server to rebuild the index manually. It reviews changed inventories every minute and schedules a full review daily. For restricted networks, review outbound HTTPS access to storage.googleapis.com, packagist.org, www.php.net, laravel.com, go.dev, static.rust-lang.org, endoflife.date and raw.githubusercontent.com. Project inventories stay on your server during these lookups.

To populate the feeds immediately, run these commands once on the server. With Compose, prefix each command with `docker compose exec schedule-worker`. Manual sync commands initiate outbound requests even if scheduled sync is disabled.

```sh
php artisan dependencies:sync
php artisan dependencies:packagist
php artisan dependencies:lifecycle
```

### 3. Update clients and verify

1. Upgrade one monitored service first. Check its SDK release notes for profile defaults, package selection and scheduler setup. On an older receiver, set both `LARAOWL_CAPTURE_SECURITY_EVENTS=false` and `LARAOWL_DEPENDENCY_MONITORING=false` in the monitored application before upgrading.
2. Send a normal request. Verify its trace, identity settings and live refresh. Let the application's hourly inventory task run, then run `php artisan dependencies:review --all` on the server or wait for the next scheduled review.
3. In **Insights → Dependencies**, check the expected service, environment, instance, versions, coverage and last refresh. An empty or stale report cannot establish that a service is free of vulnerabilities.
4. Review alert rules and any application retries before updating the other services. To preview eligible historical file-inclusion false positives for project 42, run `php artisan laraowl:review-security 42`. Add `--apply` only after reviewing the matches. Request history remains available.

### Failure reporting for custom senders

Mark intermediate attempts with `will_retry: true` or `final: false`. Preserve event IDs on retries. Supply the same trace, service, environment and execution identifiers for the failure and its exception. Without a trace, use a shared execution ID.

Set `expected_failure: true` on known outcomes or add an exact project rule. These examples add and remove a rule for project 42.

```sh
php artisan laraowl:expected-failure 42 request orders.create@503
php artisan laraowl:expected-failure 42 request orders.create@503 --remove
```

Use the route name and status for `request`, the class for `exception`, and the recorded name for `job-attempt`, `scheduled-task` or `command`. Avoid URLs, command arguments and secrets. Rules cover future matching events across the project's environments, retain telemetry and leave existing issues open. An unexpected exception on an excluded route can still open an issue.

### Rollback

Disable the two new client features or restore the previous SDKs before reverting the receiver. Drain outstanding deliveries and stop the new workers. Restore a compatible server build and database together, then restart the corresponding processes. Reversing migrations drops correlation history, report summaries and dependency data. Reconcile writes received since the backup before restoring it.
