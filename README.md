<p align="center">
  <img src="art/banner.png" alt="LaraOwl Banner" width="100%">
</p>

<p align="center">
  <b>Self-hosted application monitoring for Laravel — track everything, own your data.</b>
</p>

<p align="center">
  <a href="https://docs.laraowl.com"><img src="https://img.shields.io/badge/Docs-laraowl-F59E0B?style=for-the-badge&logo=readthedocs&logoColor=white" alt="Documentation"></a>
</p>

<p align="center">
  <a href="https://docs.laraowl.com"><b>Documentation</b></a> •
  <a href="#features">Features</a> •
  <a href="#quick-start">Quick Start</a> •
  <a href="#client-integration">Client Integration</a> •
  <a href="#connect-an-ai-agent-mcp">AI Agents</a> •
  <a href="#architecture">Architecture</a> •
  <a href="#production-deployment">Production</a> •
  <a href="#license">License</a>
</p>

---

**Upgrading from v1.4.0?** Read the [v1.5.0 release notes and upgrade checklist](RELEASE_NOTES.md#upgrade-from-v140) before changing clients. Apply all eleven migrations and restart the server processes first.

## Why LaraOwl?

LaraOwl is an **open-source, self-hosted** monitoring platform for Laravel, Go and Rust applications. You control where telemetry is stored. Dependency checks download public advisory and release data and match it locally.

Drop in a single Composer package on any Laravel app, point it at your LaraOwl server, and instantly get real-time dashboards for requests, exceptions, queries, jobs, and more.


## Screenshots

Explore a sample Storefront project in LaraOwl v1.5.0. Select any screenshot to see it at full size.

[![Dashboard showing application health, request volume and latency over the last hour](art/screenshots/dashboard.png)](art/screenshots/dashboard.png)

| Triage open issues | Find slow operations in the Timeline |
| --- | --- |
| [![Open issues grouped by failure with counts and affected users](art/screenshots/issues.png)](art/screenshots/issues.png) | [![Request Timeline highlighting the slowest path and repeated queries](art/screenshots/timeline.jpg)](art/screenshots/timeline.jpg) |
| **Compare two releases** | **Check dependencies privately** |
| [![Changes in errors and latency between two Storefront releases](art/screenshots/releases.png)](art/screenshots/releases.png) | [![Dependencies report with the affected range, patched version and PHP and Laravel support dates](art/screenshots/security.png)](art/screenshots/security.png) |

---

## Features

### Full-Stack Observability

| Category | What's Tracked |
|---|---|
| **Requests** | Every HTTP request — method, path, status code, duration, middleware timing, response size |
| **Exceptions** | Automatic grouping, stack traces, occurrence count, first/last seen, resolution status |
| **Database Queries** | Slow query detection, N+1 identification, execution time, connection info |
| **Jobs & Queues** | Job processing status, duration, failures, retry tracking |
| **Commands** | Artisan command execution, exit codes, runtime duration |
| **Scheduled Tasks** | Cron health, execution history, failure alerts |
| **Cache Events** | Hit/miss ratios, key-level analytics |
| **Mail & Notifications** | Outbound mail tracking, notification channel analytics |
| **Outgoing Requests** | HTTP client calls to external APIs — host, status, latency |
| **Logs** | Centralized application log aggregation with search |

### Issues and Insights

- **Platform → Issues** links exceptions to the matching request, trace events and 14 days of occurrences. Expand application frames, copy a Markdown report or discuss the issue in Activity. When resolving an issue, optionally select a fix version.
- **Platform → Insights** groups releases by service and environment. Compare two versions or two time windows, then check Regressions for recurring issues and performance changes.
- Enable a performance anomaly alert to receive release warnings. Both releases need at least 20 requests. The latest version must have at least three 5xx errors and an increase of two percentage points, or a P95 increase of at least 30% and 50 ms.

Run `php artisan migrate` when upgrading. Releases are populated as new events arrive. Older records may have no version or source data.

### Real-Time Dashboard

- **Live updates** via WebSockets (Laravel Reverb) — no page refresh needed
- **Interactive charts** with time-series breakdowns (Recharts)
- **Flexible time filters** — 1h, 24h, 7d, 14d, 30d, or custom date ranges
- **Per-page pagination** that preserves active filters

### User Tracking

- Authenticated vs. guest request breakdown
- Per-user request volume, error rates, and last-seen timestamps
- User activity drill-down with full request history

### Uptime Monitoring

- Automatic health checks every 30 seconds
- Status code tracking with response time history
- Instant alerts when your site goes down

### Heartbeat Monitoring

- Cron job and scheduled task health verification
- Configurable check-in intervals
- Alerts when a heartbeat stops reporting

### Dependency health

Open **Insights → Dependencies** to inspect the packages and runtimes reported by each instance. Compare versions and review advisory references, available fixes, support deadlines and omitted packages. The dashboard links urgent findings to Issues. Managers can mute a finding temporarily with a reason.

Under **Project settings → Dependencies**, choose which vulnerabilities open Issues and which send alerts. By default, high and critical package vulnerabilities open Issues and trigger the **Vulnerable dependency** inbox rule. Lower and unrated findings stay in the report. The project alert threshold overrides the team default, which inherits the server setting. You can keep lower-rated findings visible without sending notifications. Pausing monitoring keeps existing reports and Issues.

The PHP SDK includes Livewire and can discover packages from local Composer metadata. Go can use a local checksum cache and Rust has an optional Cargo inventory helper. Review package visibility before rollout. Set `LARAOWL_EXCLUDE_PACKAGES` in a service to omit specific packages. On PHP and Go, set `LARAOWL_DISCOVER_PACKAGES=false` to restrict discovery to built-in and explicitly approved names.

Upgrade the server before PHP v1.4.0, Go v0.2.0 or Rust v0.2.0. Keep both schedulers running. The monitored service submits an inventory hourly and Community reviews changes every minute. The server checks OSV and Packagist hourly for public advisories without sending either provider your package list. It gets support dates from upstream projects and endoflife.date, with a fallback to the endoflife.date GitHub repository. See [server settings and initial sync](RELEASE_NOTES.md#2-configure-the-server).

### Security & Threat Detection

- Filter **Issues → Security** to review evidence, confidence and potential impact. **Insights** summarizes project activity.
- LaraOwl correlates request patterns with sign-in and permission events. A missing image or a request for `/robots.txt` on its own does not open an issue. Detection never blocks traffic automatically.
- In **Project Settings → Security**, start with **Balanced** or try **Shadow** to observe matches without opening issues or sending alerts. Use **Alert Rules** for notification routing.
- Mark a false positive on an issue to temporarily suppress matching findings for the issue, route or field. Request history stays available.

For self-hosted upgrades, deploy the server and run migrations before updating the SDKs. Workers use the same database for security event correlation. Run the scheduler to prune expired entries in `security_windows` every five minutes. Set `LARAOWL_CAPTURE_SECURITY_EVENTS=false` in the monitored application to disable SDK security events.

### Cloudflare Integration

- Direct Cloudflare API connection for WAF management
- Firewall rule CRUD from the dashboard
- Traffic analytics and audit log visualization
- One-click IP blocking

### Alerting & Integrations

Send alerts to the channels your team already uses:

| Channel | Supported |
|---|---|
| **Slack** | ✅ Rich block messages with action buttons |
| **Discord** | ✅ Embedded messages with fields |
| **Telegram** | ✅ Markdown-formatted bot messages |
| **Email** | ✅ Plain-text notifications |
| **Webhooks** | ✅ JSON payload to any endpoint |

**Alert triggers:**
- New exception detected
- High latency / slow performance
- Uptime down
- Heartbeat failure
- Error spike (configurable window & threshold)
- Throttle control to prevent alert fatigue

### Performance Thresholds

Set custom performance budgets per project:
- Route response time limits
- Job execution time limits
- Query execution time limits
- Command runtime limits
- Automatic issue creation when thresholds are exceeded

### Data Retention

- **Per-project retention policies** — 1, 3, 7, 14, 30, 60, 90 days, or never delete
- **Automatic daily pruning**

### Multi-Tenant Architecture

- **Teams** with role-based access
- **Multiple projects** per team
- **Per-project settings**, API tokens, and integrations
- Team invitations via email

### Asynchronous Ingestion

- All incoming data is processed via **Laravel Queues**
- Zero-latency API responses — data is queued immediately
- Broadcasting happens in the background worker

### AI Agent Access (MCP)

- **Model Context Protocol server** so AI coding agents can work with your data
- Read projects, list and inspect issues, and query telemetry
- Update issue status and comment on issues from the agent
- Scoped to the user's teams with **Sanctum tokens**; record output is sanitized

---

# Quick Start

> For the full guide — installation, configuration, and troubleshooting — see the **[LaraOwl Documentation](https://docs.laraowl.com)**.

## Server Installation

Choose one of the following methods to install the LaraOwl server:

### Docker

Docker runs **FrankenPHP Classic** with PHP 8.4. PostgreSQL is the default database. See the [deployment guide](docker/README.md) for MySQL and upgrade instructions.

#### Changes in `.env` for docker configuration:

First copy the production environment file:

```bash
cp -n .env.production.example .env
```

Generate a key once with `openssl rand -base64 32`. Set `APP_KEY=base64:<generated value>` in `.env`, replace the database and Redis passwords, then configure these public endpoints and Reverb credentials.

```dotenv
APP_URL=https://your-production-domain.com
APP_HOSTNAME=your-production-domain.com
REVERB_APP_ID=000000
REVERB_APP_KEY=xxxxxxxxxxxxxxxxxxxxx
REVERB_APP_SECRET=xxxxxxxxxxxxxxxxxxxxx
```

The docker-compose.yaml file already has the correct service names for `db`, `redis`, and `reverb`. You only need to change the hostname and database credentials if you want to customize them.

#### Starting Production server
Use the following command to start the server in production mode:

```bash
docker compose up -d --build
```

The server will be available at `https://your-production-domain.com`. Make sure your DNS resolves for `ws.your-production-domain.com` and `your-production-domain.com`. Caddy will automatically fetch and renew SSL certificates for your domain.  

You can add a simple user through a tinker sessions with the following command:

```bash
docker compose exec app sh
```

Then run the following commands to start a tinker session:


```bash
php artisan tinker
```

And then create a admin user.

```
App\Models\User::updateOrCreate(
    ['email' => 'admin@laraowl.com'],
    ['name' => 'Admin', 'password' => bcrypt('changeme')]
);
```

#### Using Composer

**Requirements:**

- PHP 8.3+
- Node.js 18+
- Composer
- MySQL 8.0+ or PostgreSQL
- A queue worker

```bash
composer create-project laraowl/laraowl laraowl
cd laraowl
```
Once the files are ready, complete the setup:

```bash
# Install frontend dependencies
npm install

# Environment setup
cp .env.example .env
php artisan key:generate

# Configure your database in .env, then:
php artisan migrate

# Build frontend assets
npm run build

# Start the server
php artisan serve
```

### Required Background Processes

LaraOwl needs these processes running alongside the web server:

```bash
# Process queued records (required)
php artisan queue:work

# WebSocket server for real-time updates (required)
php artisan reverb:start

# Scheduler for uptime checks & data pruning (required)
php artisan schedule:work
```

---

## Client Integration

Use the [PHP client](https://github.com/laraowl/client) with Composer, the [Laravel Go module](https://github.com/laraowl/laraowl-go) or the [Laravel Rust crate](https://github.com/laraowl/laraowl-rust). Each service uses its own SDK settings for source capture, request fields and headers. Give each service a stable `LARAOWL_SERVICE_NAME`. Set `LARAOWL_RELEASE` at deploy time if the build does not include version metadata.

### 1. Install the Client Package

In the Laravel application you want to monitor:

```bash
composer require laraowl/client
```

### 2. Configure

Run the interactive setup command:

```bash
php artisan laraowl:install
```

Or manually add to your `.env`:

```env
LARAOWL_SERVER_URL=https://your-laraowl-server.com
LARAOWL_TOKEN=your_project_api_token
```

You can find the API token in **Project Settings → API Keys** within the LaraOwl dashboard.

### 3. Optional: Send Logs

To forward application logs to LaraOwl:

```env
LOG_STACK=stack,laraowl
```

That's it. Your application will immediately begin sending telemetry data to the LaraOwl server.

---

## Connect an AI Agent (MCP)

LaraOwl exposes a [Model Context Protocol](https://modelcontextprotocol.io) server so AI coding agents can read projects, triage issues and query telemetry on your behalf. Every tool is scoped to your teams.

Generate a token from **Settings → MCP Tokens**, or via Artisan:

```bash
php artisan laraowl:mcp-token user@example.com --name=mcp
```

Then point your agent at the server. For Claude Code:

```bash
claude mcp add --transport http laraowl https://your-laraowl-server.com/mcp \
  --header "Authorization: Bearer <token>"
```

Available tools: `list-projects`, `list-issues`, `get-issue`, `query-telemetry`, `update-issue-status`, `comment-on-issue`.

---

## Architecture

```
┌──────────────────┐         HTTPS POST          ┌──────────────────────┐
│  Your Laravel    │  ──────────────────────────▶ │  LaraOwl Server      │
│  Application     │     /api/ingest              │                      │
│                  │     (API Token Auth)         │  ┌────────────────┐  │
│  laraowl/client  │                              │  │ IngestController│  │
│  package         │                              │  └───────┬────────┘  │
└──────────────────┘                              │          │           │
                                                  │    Queue Dispatch    │
                                                  │          │           │
                                                  │  ┌───────▼────────┐  │
                                                  │  │ ProcessIngested │  │
                                                  │  │ Records (Job)  │  │
                                                  │  └───────┬────────┘  │
                                                  │          │           │
                                                  │  ┌───────▼────────┐  │
                                                  │  │ IngestService   │  │
                                                  │  │ • Store records │  │
                                                  │  │ • Group issues  │  │
                                                  │  │ • Check threats │  │
                                                  │  │ • Fire alerts   │  │
                                                  │  └───────┬────────┘  │
                                                  │          │           │
                                                  │    WebSocket Push    │
                                                  │    (Reverb)          │
                                                  │          │           │
                                                  │  ┌───────▼────────┐  │
                                                  │  │ React Dashboard │  │
                                                  │  │ (Inertia + SSR) │  │
                                                  │  └────────────────┘  │
                                                  └──────────────────────┘
```

**Data flow:**
1. The **client package** hooks into Laravel's service container and captures requests, exceptions, queries, jobs, etc.
2. Captured data is sent via authenticated HTTP POST to the server's `/api/ingest` endpoint.
3. The server **immediately queues** the payload and responds with `200 OK` (zero processing delay).
4. A **queue worker** processes the records: stores them, calculates fingerprints for grouping, runs security analysis, and checks alert thresholds.
5. A **WebSocket event** (`ProjectDataIngested`) is broadcast so the dashboard updates in real-time.

---

## Production Deployment

### Environment Variables

Key variables to configure for production:

```env
APP_ENV=production
APP_DEBUG=false
APP_URL=https://your-domain.com

# Database
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_DATABASE=laraowl
DB_USERNAME=laraowl
DB_PASSWORD=your-secure-password

# Queue (use Redis for best performance)
QUEUE_CONNECTION=redis

# Broadcasting
BROADCAST_CONNECTION=reverb

# Reverb WebSocket
REVERB_HOST="your-domain.com"
REVERB_PORT=8080
REVERB_SCHEME=https
```

### Process Management (Supervisor)

Example Supervisor configuration for the queue worker:

```ini
[program:laraowl-queue]
process_name=%(program_name)s_%(process_num)02d
command=php /path/to/laraowl/artisan queue:work --sleep=3 --tries=3 --max-time=3600
autostart=true
autorestart=true
stopasgroup=true
killasgroup=true
numprocs=2
redirect_stderr=true
stdout_logfile=/var/log/laraowl/queue.log

[program:laraowl-reverb]
command=php /path/to/laraowl/artisan reverb:start
autostart=true
autorestart=true
redirect_stderr=true
stdout_logfile=/var/log/laraowl/reverb.log
```

### Scheduler (Cron)

Add to your server's crontab:

```
* * * * * cd /path/to/laraowl && php artisan schedule:run >> /dev/null 2>&1
```

This handles:
- **Uptime checks** — every 30 seconds
- **Data pruning** — daily cleanup based on retention settings

---

## Dashboard Sections

| Section | Description |
|---|---|
| **Overview** | High-level project health — requests, errors, performance at a glance |
| **Issues** | Exceptions, failed operations, security evidence, dependency findings and bulk management |
| **Insights** | Release comparisons, dependency health and project security summaries |
| **Requests** | HTTP traffic analysis with route-level breakdown, plus a live feed of every individual request, filterable by status, method, path, IP or user |
| **Exceptions** | Grouped errors with stack traces and occurrence tracking |
| **Jobs** | Queue job monitoring — processed, failed, duration |
| **Commands** | Artisan command execution history |
| **Scheduled Tasks** | Cron job health and execution log |
| **Queries** | Database query analytics — slow queries, N+1 detection |
| **Notifications** | Outbound notification tracking by channel |
| **Mail** | Email delivery monitoring |
| **Cache** | Cache hit/miss analytics by key |
| **Outgoing Requests** | External HTTP call monitoring |
| **Users** | Authenticated user activity tracking |
| **Uptime** | Site availability monitoring |
| **Logs** | Centralized log viewer with search |
| **Firewall** | Cloudflare WAF management (traffic, rules, audit) |
| **Settings** | General, Security, Integrations, Alert Rules, Thresholds, API Keys, Cloudflare |

---

## Contributing

Contributions are welcome! Please feel free to submit a Pull Request.

## License

LaraOwl is open-source software licensed under the [Apache License 2.0](LICENSE).
