import { timeLabel } from '../lib/elapsed-time.js';

export type Fields = Record<string, unknown>;
export type Event = { type: string; payload?: Fields };
function numeric(v: unknown) {
    if (typeof v !== 'number' && (typeof v !== 'string' || !v.trim())) {
        return null;
    }

    return Number.isFinite(Number(v)) && Number(v) >= 0 ? Number(v) : null;
}
function ms(p: Fields) {
    const ns = numeric(p.duration_ns);
    const us = numeric(p.duration);

    return ns !== null ? ns / 1e6 : us !== null ? us / 1000 : null;
}
const groups: Record<string, string> = {
    query: 'Database',
    'outgoing-request': 'External HTTP',
    cache: 'Cache',
    'cache-event': 'Cache',
    mail: 'Mail',
};
export const fmt = (n: number) => timeLabel(n * 1000);

export function analyzeRequest(root: Fields, events: Event[]) {
    const start = numeric(root.timestamp);
    const total = ms(root);
    const repeats = new Map<string, number>();
    const spans = events
        .flatMap(({ type, payload: p = {} }, index) => {
            if (
                type === 'query' &&
                typeof p.sql === 'string' &&
                /^\s*select\b/i.test(p.sql) &&
                p.file &&
                p.line
            ) {
                const site = JSON.stringify([
                    p.connection,
                    p.file,
                    p.line,
                    p.sql,
                ]);
                repeats.set(site, (repeats.get(site) ?? 0) + 1);
            }

            const time = numeric(p.timestamp);
            const duration = ms(p);

            if (
                time === null ||
                start === null ||
                !total ||
                duration === null
            ) {
                return [];
            }

            const offset = (time - start) * 1000;
            const left = Math.max(0, offset);
            const right = Math.min(total, offset + duration);

            if (right < left) {
                return [];
            }

            return [
                {
                    index,
                    type,
                    group: groups[type] ?? 'Other events',
                    left,
                    right,
                    duration,
                },
            ];
        })
        .sort((a, b) => a.left - b.left);
    // Sweep interval edges. Overlap across different categories is reported separately.
    const edges = spans
        .flatMap((s) => [
            { at: s.left, group: s.group, delta: 1 },
            { at: s.right, group: s.group, delta: -1 },
        ])
        .sort((a, b) => a.at - b.at);
    const active = new Map<string, number>();
    const times = new Map<string, number>();
    let last = 0;

    for (const edge of [...edges, { at: total ?? 0, group: '', delta: 0 }]) {
        const name =
            active.size > 1
                ? 'Concurrent work'
                : (active.keys().next().value ?? 'Unattributed');

        if (edge.at > last) {
            times.set(name, (times.get(name) ?? 0) + edge.at - last);
        }

        const count = (active.get(edge.group) ?? 0) + edge.delta;

        if (count) {
            active.set(edge.group, count);
        } else {
            active.delete(edge.group);
        }

        last = edge.at;
    }

    const parts = [...times].sort((a, b) => b[1] - a[1]);
    const repeated = Math.max(0, ...repeats.values());
    const suggestions: string[] = [];

    if (repeated >= 5) {
        suggestions.push(
            'The same SELECT ran ' +
                repeated +
                ' times at one call site. Check for a loop or missing eager loading.',
        );
    }

    const longest = spans
        .filter((s) => ['Database', 'External HTTP', 'Cache'].includes(s.group))
        .sort((a, b) => b.right - b.left - (a.right - a.left))[0];

    if (
        longest &&
        total &&
        longest.right - longest.left >= 100 &&
        (longest.right - longest.left) / total >= 0.4
    ) {
        suggestions.push(
            longest.group +
                ' occupied ' +
                fmt(longest.right - longest.left) +
                ' of this request. ' +
                (longest.group === 'Database'
                    ? 'Review the query plan and indexes.'
                    : longest.group === 'Cache'
                      ? 'Review cache connectivity.'
                      : 'Review upstream latency and retries.'),
        );
    }

    return { total, parts, spans, suggestions };
}

export type Metrics = {
    requests: number;
    errors: number;
    timed: number;
    p95: number;
    jobs: number;
    failed: number;
};
export function healthMetrics({
    requests,
    errors,
    timed,
    p95,
    jobs,
    failed,
}: Metrics) {
    const signals: {
        name: string;
        score: number;
        weight: number;
        note: string;
    }[] = [];
    const rate = (name: string, total: number, bad: number, weight: number) => {
        if (total >= 20 && bad >= 0 && bad <= total) {
            signals.push({
                name,
                weight,
                score: Math.max(0, 100 - (1000 * bad) / total),
                note: bad + ' of ' + total + ' failed',
            });
        }
    };
    rate('HTTP 5xx', requests, errors, 50);

    if (timed >= 20 && p95 >= 0) {
        signals.push({
            name: 'Latency',
            weight: 35,
            score: Math.min(100, 50000000 / Math.max(1, p95)),
            note: 'P95 ≈ ' + Math.round(p95 / 1000) + ' ms',
        });
    }

    rate('Job attempts', jobs, failed, 15);
    const weight = signals.reduce((n, s) => n + s.weight, 0);
    const score = weight
        ? Math.round(
              signals.reduce((n, s) => n + s.score * s.weight, 0) / weight,
          )
        : null;

    return { score, signals, weight };
}
export type Row = {
    id: number;
    type: string;
    created_at: string;
    payload?: Record<string, unknown>;
};
export function journey(rows: Row[]) {
    return rows
        .flatMap((r) => {
            const p = r.payload ?? {};
            const t = Number(p.timestamp);
            const time =
                t > 0 && t < 1e11 ? t * 1000 : Date.parse(r.created_at);

            if (!Number.isFinite(time)) {
                return [];
            }

            const code = Number(p.status_code);
            const failed =
                r.type === 'exception' ||
                code >= 400 ||
                p.status === 'failed' ||
                Number(p.exit_code) > 0;
            const path = String(p.route_path || p.path || p.url || '')
                .split(/[?#]/)[0]
                .replace(/^https?:\/\/[^/]+/i, '');
            const name =
                r.type === 'request'
                    ? [p.method, path].filter(Boolean).join(' ')
                    : r.type;

            return [
                {
                    id: r.id,
                    time,
                    failed,
                    name: name || r.type,
                    code: code >= 100 && code <= 599 ? code : null,
                },
            ];
        })
        .sort((a, b) => a.time - b.time);
}

export function possibleCause(
    kind: string,
    events: { type: string; duration?: number; current: boolean }[],
    related: { reason: string }[],
) {
    const hints: string[] = [];
    const at = events.findIndex((e) => e.current);
    const before = at < 0 ? [] : events.slice(0, at);
    const database = /QueryException|PDOException|DatabaseError|SqlError/i.test(
        kind,
    );
    const network =
        /ConnectException|ConnectionError|TimeoutError|TimeoutException|RequestException/i.test(
            kind,
        );

    if (database) {
        hints.push(
            'Database exception. Check the failing statement and database connection at the first application frame.',
        );
    }

    if (network) {
        hints.push(
            'Connection or timeout exception. Check downstream response times and connection limits.',
        );
    }

    const slow = before
        .filter(
            (e) =>
                ['query', 'outgoing-request'].includes(e.type) &&
                Number(e.duration) >= 500000,
        )
        .sort((a, b) => Number(b.duration) - Number(a.duration))[0];

    if (slow) {
        hints.push(
            'A ' +
                (slow.type === 'query'
                    ? 'database query'
                    : 'downstream request') +
                ' lasting ' +
                fmt(Number(slow.duration) / 1000) +
                ' started earlier in this trace. Check whether the failing operation depended on it.',
        );
    }

    const count = related.filter((x) => x.reason === 'Same call site').length;

    if (count) {
        hints.push(
            count +
                ' related ' +
                (count === 1 ? 'issue shares' : 'issues share') +
                ' this call site. Check the common code path first.',
        );
    }

    return hints;
}

export type HealthInsights = {
    previous: Metrics;
    querySamples: number;
    queryPeak: number | null;
    repeatedTrace: string | null;
    comparison: {
        scope: string;
        release: string;
        base: string;
        signals: string[];
    } | null;
};

export function healthSummary(metrics: Metrics, info?: HealthInsights | null) {
    const health = healthMetrics(metrics);
    const prior = info?.previous && healthMetrics(info.previous);
    const delta =
        health.score !== null &&
        prior &&
        prior.score !== null &&
        prior.weight === health.weight
            ? health.score - prior.score
            : null;
    const items: {
        title: string;
        note: string;
        page: string;
        priority: number;
    }[] = [];
    const add = (priority: number, title: string, note: string, page: string) =>
        items.push({ priority, title, note, page });
    const release = info?.comparison;

    if (release) {
        const { scope, release: id, base, signals } = release;
        const page =
            'insights?' +
            new URLSearchParams({
                tab: 'comparisons',
                scope,
                release: id,
                base,
            });

        if (signals.length) {
            add(
                90,
                'Release regression',
                signals.join(' and ') + ' increased',
                page,
            );
        } else {
            add(0, 'Release comparison', 'No regression detected', page);
        }
    }

    if (info?.repeatedTrace) {
        add(
            65,
            'Possible N+1 query',
            'Repeated SELECTs in one execution',
            'insights?trace=' + encodeURIComponent(info.repeatedTrace),
        );
    }

    if (info && info.queryPeak !== null && info.querySamples > 0) {
        if (info.queryPeak >= 100000) {
            add(
                45,
                'Slow query detected',
                'Query took at least 100 ms',
                'queries',
            );
        } else if (!info.repeatedTrace && info.querySamples >= 20) {
            add(
                0,
                'Database responding quickly',
                'All sampled queries under 100 ms',
                'queries',
            );
        }
    }

    if (metrics.failed > 0) {
        add(
            metrics.failed * 20 >= metrics.jobs ? 95 : 55,
            'Job failures',
            'Review failed attempts',
            'jobs',
        );
    } else if (metrics.jobs >= 20) {
        add(0, 'Queue processing', 'No failed attempts', 'jobs');
    }

    if (metrics.errors > 0) {
        add(
            metrics.errors * 20 >= metrics.requests ? 100 : 50,
            'Server failures',
            'Review affected endpoints',
            'requests',
        );
    }

    if (metrics.timed >= 20 && metrics.p95 > 500000) {
        add(75, 'Slow responses', 'P95 above target', 'requests');
    } else if (metrics.timed >= 20 && metrics.p95 >= 0) {
        add(0, 'Response times', 'Within the P95 target', 'requests');
    }

    if (metrics.requests >= 20 && !metrics.errors) {
        add(0, 'HTTP reliability', 'No server failures', 'requests');
    }

    const warnings = items.filter((item) => item.priority > 0);

    return {
        ...health,
        delta,
        items: (warnings.length ? warnings : items)
            .sort((a, b) => b.priority - a.priority)
            .slice(0, 3),
    };
}
