# LaraOwl v1.4.0

## Release insights and issue diagnostics

- Compare deployments in **Insights → Releases**. Review new and recurring issues, see when they first appeared and configure regression alerts.
- Inspect stack frames and available source excerpts in **Issues**. Copy the error and trace context as Markdown. Open issue counts now follow the same filters as the list.
- See PHP, Go or Rust versions alongside Laravel in request details. Inspect response sizes, server names, memory usage and related event counts when the SDK supplies them.
- Send gzip-compressed batches with bounded decompression. Existing uncompressed clients continue to work.
- Copy a new ingestion key on the first click. This release also updates Carbon to 3.17.0.

## Upgrade from v1.3.1

1. Back up the database, storage and configuration. Pause ingestion, workers and scheduled tasks.
2. Deploy v1.4.0, run `php artisan migrate --force` to create release tracking tables, and refresh cached configuration.
3. Restart workers, the scheduler and Reverb. Resume ingestion and check the first incoming requests.
4. Review capture settings in each monitored application. Source code capture is off by default. Older events cannot display diagnostics that were never collected.

See the [upgrade guide](https://github.com/laraowl/docs/blob/main/updating.mdx).
