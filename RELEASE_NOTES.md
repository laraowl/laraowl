# LaraOwl v1.3.1

## Alerts and issues

- Manage alert rules, email preferences, schedules and delivery history in **Project Settings → Alerts**. Configure destinations separately in **Integrations**.
- Open an alert from the inbox to go to its source. Related exceptions stay grouped when only the source line changes.
- Each project now numbers issues from 1. The migration assigns numbers to existing issues in creation ID order and updates pending notification links. Refresh saved issue links from the project's **Issues** page.
- Account and alert emails share a responsive layout. Supported mail apps can offer one-click unsubscribe for project alerts.
- Long user identifiers stay inside dashboard cards. This release also updates the dashboard dependency lock.

## Upgrade to v1.3.1

1. Back up the database, storage and configuration on the LaraOwl server. Pause ingestion, workers and scheduled tasks during the migration. Allow time for the alert history and issue numbering migrations.
2. Deploy v1.3.1 and run `php artisan migrate --force` before serving requests. Refresh cached configuration, restart workers, the scheduler and Reverb, then resume ingestion.
3. Configure SMTP on the server if you use email alerts. Review your project rules and verify delivery in **Delivery log**.
4. In monitored Laravel applications, update `laraowl/client` to v1.2.1 for delivery retries, per-project pauses after HTTP 403 and connection reuse. Restart long-running application workers.

See the [upgrade guide](https://github.com/laraowl/docs/blob/main/updating.mdx).
