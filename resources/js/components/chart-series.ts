type Series = { key: string; label: string; color: string };
const series = (key: string, label: string, color: string): Series => ({
    key,
    label,
    color,
});
const green = '#10b981',
    orange = '#f97316',
    red = '#ef4444',
    blue = '#3b82f6';
const outcomes = [
    series('ok', 'Success', green),
    series('server_error', 'Failed', red),
];
export const metrics = {
    occurrences: [series('count', 'Occurrences', '#8b95ac')],
    http: [
        series('ok', '1–3xx', '#94a3b8'),
        series('client_error', '4xx', orange),
        series('server_error', '5xx', red),
    ],
    audience: [
        series('authed', 'Authenticated', green),
        series('guest', 'Guest', orange),
    ],
    users: [series('active_users', 'Active users', green)],
    duration: [series('avg_duration', 'Avg. latency', blue)],
    response: [series('response_time', 'Response time', blue)],
    jobs: [
        series('ok', 'Processed', green),
        series('server_error', 'Failed', red),
    ],
    runs: outcomes,
    queries: [series('total', 'Queries', '#8b95ac')],
    exceptions: [series('total', 'Exceptions', red)],
    cache: [
        series('hits', 'Hit', blue),
        series('misses', 'Miss', red),
        series('writes', 'Write', orange),
    ],
    rate: [series('hit_rate', 'Hit rate', orange)],
    issues: [series('count', 'Issues', blue)],
    firewall: [
        series('allowed', 'Allowed', blue),
        series('denied', 'Blocked', red),
        series('challenged', 'Challenged', '#eab308'),
    ],
    allowed: [series('allowed', 'Allowed', blue)],
    denied: [series('denied', 'Blocked', red)],
    trend: [series('v', 'Activity', blue)],
};
export type Metric = keyof typeof metrics;
export type Datum = Record<string, unknown>;
export type Release = { at: number; label: string };
export type Point = {
    at: number;
    end: number;
    label: string;
    tick: string;
    values: Record<string, number | null>;
    releases: string[];
};
function measured(value: unknown) {
    if (value == null || value === '' || !Number.isFinite(Number(value))) {
        return null;
    }

    return Number(value);
}
export function pointsFor(
    rows: Datum[],
    metric: Metric,
    releases: Release[] = [],
    timeZone = 'UTC',
) {
    const dateFmt = new Intl.DateTimeFormat('en', {
        day: 'numeric',
        month: 'short',
        timeZone,
    });
    const clockFmt = new Intl.DateTimeFormat('en-GB', {
        hour: '2-digit',
        hourCycle: timeZone === 'UTC' ? 'h23' : 'h12',
        minute: '2-digit',
        timeZone,
    });

    // Active user counts are distinct per hour, not additive across minutes.
    if (
        metric === 'users' &&
        rows.length &&
        Number(rows[0].end) - Number(rows[0].at) < 3600
    ) {
        const hours = new Map<number, Datum>();

        for (const row of rows) {
            const at = Math.floor(Number(row.at) / 3600) * 3600;
            hours.set(at, {
                at,
                end: at + 3600,
                active_users: Math.max(
                    Number(hours.get(at)?.active_users ?? 0),
                    Number(row.active_users ?? 0),
                ),
            });
        }

        rows = [...hours.values()];
    }

    const points = rows
        .map((row, i): Point => {
            const at =
                Number(row.at) ||
                Date.parse(
                    String(row.date ?? row.time ?? row.checked_at).replace(
                        /^(\d{4}-\d\d-\d\d)[ T](\d\d:\d\d(:\d\d(\.\d+)?)?)$/,
                        '$1T$2Z',
                    ),
                ) / 1000;
            const end = Number(row.end) || at + (row.checked_at ? 1 : 86400);
            const day = end - at >= 86400 && !row.checked_at;
            const time = Number.isFinite(at) ? new Date(at * 1000) : null;
            const tick = time
                ? day || end - at > 3600
                    ? dateFmt.format(time)
                    : clockFmt.format(time)
                : String(row.minute ?? i + 1);
            const stamp = (date: Date) =>
                dateFmt.format(date) +
                (day && timeZone === 'UTC'
                    ? ''
                    : ' · ' + clockFmt.format(date));
            const label = time
                ? stamp(time) +
                  (end - at > 60 &&
                  (timeZone !== 'UTC' || !day || end - at > 86400)
                      ? ' – ' + stamp(new Date((end - 1) * 1000))
                      : '') +
                  ' ' +
                  timeZone
                : tick;
            const values: Point['values'] = {};

            for (const { key } of metrics[metric]) {
                let value = measured(row[key]);

                if (metric === 'duration') {
                    value =
                        Number(row.duration_count) > 0 && value !== null
                            ? value / 1000
                            : null;
                }

                if (metric === 'rate') {
                    value =
                        Number(row.total) > 0
                            ? (100 * Number(row.hits)) / Number(row.total)
                            : null;
                }

                values[key] = value;
            }

            return { at, end, label, tick, values, releases: [] };
        })
        .sort((a, b) => a.at - b.at);

    if (metric === 'response') {
        points.forEach((p, i) => {
            p.end = points[i + 1]?.at ?? p.end;
        });
    }

    for (const r of releases) {
        const point = points.find((p) => p.at <= r.at && r.at < p.end);

        if (point) {
            point.releases.push(
                r.label +
                    ' · ' +
                    clockFmt.format(new Date(r.at * 1000)) +
                    ' ' +
                    timeZone,
            );
        }
    }

    return points;
}
export function activityRange(points: Point[], metric: Metric) {
    const measured = ['duration', 'response', 'rate'].includes(metric);
    const active = (p: Point) =>
        Object.values(p.values).some((n) => n !== null && (measured || n > 0));
    const start = points.findIndex(active);

    if (start < 0) {
        return null;
    }

    let end = points.length - 1;

    while (end > start && !active(points[end])) {
        end--;
    }

    return [start, end] as const;
}
export function change(current: unknown, previous: unknown) {
    const a = measured(current),
        b = measured(previous);

    return a === null || b === null || b <= 0
        ? null
        : Math.round((1000 * (a - b)) / b) / 10;
}
export function formatValue(value: number, metric: Metric, compact = false) {
    const ms = metric === 'duration' || metric === 'response';
    const seconds = ms && value >= 1000;
    const n = seconds ? value / 1000 : value;

    return (
        n.toLocaleString('en', {
            notation: compact ? 'compact' : 'standard',
            maximumFractionDigits: ms ? 3 : 1,
        }) + (ms ? (seconds ? 's' : 'ms') : metric === 'rate' ? '%' : '')
    );
}
