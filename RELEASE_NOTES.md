# LaraOwl v1.5.0

Community now connects failed requests, security events and dependency advisories to Issues. Start in the dashboard, follow a finding to its evidence and compare the affected release with the previous one.

**Upgrade the server first.** This release includes eleven migrations. Keep the existing SDKs running until the new server, workers and scheduler are ready. The companion releases are PHP v1.4.0, Go v0.2.0 and Rust v0.2.0.

## What changed

### Issues and alerts

- Issues opens on **Open** across all dates, independently of the dashboard time range. Explicit status filters still work. Select multiple issues to resolve, ignore or reopen them.
- The first HTTP 5xx response, failed job attempt, failed scheduled task or nonzero integer command exit code can open an issue even without an exception. Ordinary 4xx responses and error logs alone do not trigger this rule. Notification thresholds still apply.
- Failure details show structured diagnostics, the related request and filterable trace events. A matching exception takes precedence in the same batch. If it arrives within 24 hours, it can enrich the original issue without adding another occurrence.
- Root cause hints connect related issues and shared call sites. Related exception notifications can be grouped while each issue retains its own history. Security alerts have separate routing rules.

### Security and privacy

- Review security findings in **Issues** and summaries in **Insights**. Older security links redirect to Issues. Attack activity shows targeted paths, earlier requests and the retained timeline with sensitive details masked.
- Detection correlates supported authentication, authorization and rate-limit outcomes with requests. Ordinary missing assets and requests for `/robots.txt` alone should stay quiet. Correlation separates unrelated accounts on shared networks, counts mirrored outcomes once and excludes delayed events from current bursts. Failed ingestion transactions roll back their observations.
- **Project Settings → Security** controls sensitivity, recovery and notifications. Shadow mode observes detections without opening security incidents or sending their alerts. Temporary false-positive rules can target an issue, route or field and preserve request history.
- Users can show names, emails and IDs together when the SDK supplies them. Additional filtering protects sensitive properties from older clients and preserves readable activity labels.

### Dependency health

- **Insights → Dependencies** shows the inventory by reporting instance, version changes, missing coverage, advisory references, available fixes and runtime support dates. The dashboard highlights unmuted high and critical findings for recently reporting services.
- The server matches reported versions against OSV and Packagist locally. It refreshes PHP, Laravel, Go and Rust support information from upstream sources and endoflife.date. If the API is unavailable, the sync can read the endoflife.date GitHub repository. Unknown dates stay unknown.
- Related CVE, GHSA and PKSA identifiers and affected version ranges appear together. An identifier added later can match the existing Issue and preserve its history.
- **Project settings → Dependencies** lets you pause monitoring or choose separate minimum severities for vulnerability Issues and alerts. By default, high and critical package findings open Issues and trigger the **Vulnerable dependency** inbox rule. Existing project, team and server choices still apply. Repeated checks of an unchanged finding do not generate duplicate alerts. Enabled rules can notify you when fresh reports confirm the fix. New and existing projects start with no additional external recipients. Review the rule to choose environments and delivery channels.
- The PHP SDK now includes Livewire by default and checks local Composer metadata. Go can recognize additional modules from its local checksum cache. The Rust inventory skips malformed entries and counts omissions. All three SDKs support `LARAOWL_EXCLUDE_PACKAGES`. For private mirrors or forks, consider `LARAOWL_DISCOVER_PACKAGES=false` on PHP and Go.
- Support warnings start within 90 days of a known deadline, become medium within 30 days and high after support ends. Managers can mute a finding for 1, 7 or 30 days with a reason.
- A fresh inventory can resolve an issue when the reporting instances confirm the fix. Missing packages, stale lifecycle data and lock-file hints alone do not prove remediation. Coverage depends on SDK settings and what each running service reports.

Thanks to [@sintoda](https://github.com/sintoda) for the production feedback in [#65](https://github.com/laraowl/laraowl/issues/65).

### Performance and diagnostics

- Explore the interactive **Timeline** on record details and in **Insights → Overview → Distributed trace**. Expand stages, filter events by type or search, pin a time and drag across the ruler to zoom. Select an event to inspect its timing and available source information. Use **Fullscreen** to focus on a long trace. The timeline loads linked records in batches and renders only the visible region and nearby rows.
- Inspect the **Slowest path** estimate, highlight possible **N+1** queries and check the **Time breakdown** for database, cache, external API and overlapping work. **Compare requests** shows differences in duration, captured call counts and stage timings against a request from the same project.
- The dashboard offers setup commands for PHP, Go and Rust, with a copy button for the selected SDK.
- Application Health scores HTTP 5xx responses, P95 latency and failed job attempts with weights of 50%, 35% and 15%. Each signal needs 20 samples. Available signals share the remaining weight. The dashboard compares compatible periods and prioritizes suggested investigations.
- Request waterfalls separate database, cache, outgoing and concurrent work. Overlapping time counts once. Repeated queries at the same call site can suggest an N+1 problem. User journeys connect retained activity leading up to a failure.
- Release comparisons include P50, P95 and P99 latency, mean and peak response times, errors, queries per request and mean peak memory where samples exist.
- Interactive charts support drag-to-zoom, reset, release markers and sparse or empty periods. **Custom → Display time** switches between UTC and local time across charts, tables and details, including local 12-hour formatting where applicable.
- Uptime uses the selected range and a compact check history. Search, filters, record navigation, loading states, notification details and tablet layouts have been improved. Alerts and live refresh share project channels.
- Long-range request reports reuse incremental day and partial-period summaries. New deliveries invalidate affected snapshots. Dashboard counts, percentile ordering, time boundaries and per-user rankings have been corrected. Insights can reuse stable route summaries and fall back when history is ambiguous.
- Updated locked PHP and JavaScript dependencies, including CommonMark, email-validator, nette/utils, minimatch, brace-expansion and nonrecursive-glob-match. Use the shipped lock files when rebuilding.
- Automated checks now cover report performance, chart ranges, overlapping spans, ingestion retries, access control, time windows and advisory matching.

### Optional Cloud trial

Team owners and admins can open Cloud registration directly from the dashboard and general project settings. Storage analytics also suggests managed hosting when the local application volume is at least 85% full. This reflects the filesystem containing Laravel’s storage directory, which can differ from the database volume.

Dismissing the dashboard or storage suggestion hides both for that account in the current browser. The Cloud card in General settings stays visible and has no dismiss button. Links include fixed campaign and placement labels, omit the referrer and send no project or account details. No request to Cloud is made by the promotion before a click. All Community features remain available.

## Upgrade from v1.4.0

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
