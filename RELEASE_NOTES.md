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
