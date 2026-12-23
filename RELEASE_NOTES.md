# LaraOwl v1.3.0

## Flows, OpenTelemetry and reliable ingestion

- Follow fulfilment steps across services in Flows. Inspect attempts, deadlines and linked traces to distinguish a delayed order from missing telemetry.
- Receive OpenTelemetry traces over HTTP in Protobuf or JSON. Set `LARAOWL_OTLP_TRACES=true` to enable `POST /v1/traces`.
- Retry telemetry deliveries with stable batch or event IDs. The server stores receipts in SQL and supports recovery of interrupted deliveries.
- Rotate project ingestion keys, grant separate MCP read and triage permissions, and review project access by team role.
- Open global search and the alert inbox from the header. Use the compact sidebar to switch projects and navigate between views.

## Upgrade to v1.3.0

1. Back up the database, storage, application key and configuration. Allow time and disk space for new indexes and historical backfill.
2. Run migrations before switching traffic to the new code. For native installations, run `php artisan migrate --force`. Refresh cached configuration and restart long-running workers, the scheduler and Reverb.
3. Update monitored Laravel applications to `laraowl/client` v1.2.0. Enable queued retries only after every server node supports receipts. Existing project tokens remain valid until revoked.

See the [upgrade guide](https://github.com/laraowl/docs/blob/main/updating.mdx).

---

# LaraOwl v1.2.0

## Monitoring and performance

- Use Performance Insights to compare endpoint latency, error rates, releases and queue health. Investigate possible N+1 queries, slow queries, worker memory growth and latency changes.
- Follow an execution across services with the trace waterfall. The recent diagnostic sample covers up to 2,000 events. Request history uses hourly and minute aggregates for up to 30 days.
- Search across the current project's records and issues. Inspect custom events and compare retained JSON payload sizes by record type.
- Review alerts in a shared project inbox with individual read status. Project integrations are checked against the owning project.
- Ingestion batches writes and supports compressed queue jobs. Reverb refreshes live views.

## Upgrade

1. Back up your database, Redis, storage, application key and environment. Drain pending jobs before switching container images.
2. The server Docker stack now uses FrankenPHP Classic. Review the production example and the Docker guide, especially the Redis image change, storage permissions and Reverb settings. Use the MySQL override for MySQL installations.
3. Run migrations before restarting workers. Docker runs migrations when the app starts. For a native installation run `php artisan migrate --force` and restart the workers, scheduler and Reverb.
4. Update the monitored application's client separately for custom events, trace propagation and queue snapshots. Configure `LARAOWL_MONITOR_QUEUES` and run the client scheduler to collect queue depth. Enable `LARAOWL_SCAN_ANOMALIES` on the server and create a performance anomaly rule to receive alerts.

See the [upgrade guide](https://github.com/laraowl/docs/blob/main/updating.mdx) and [Performance Insights](https://github.com/laraowl/docs/blob/main/performance-insights.mdx).
