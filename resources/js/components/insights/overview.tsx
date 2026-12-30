import { Link, router } from '@inertiajs/react';
import {
    Activity,
    ArrowRight,
    ChevronDown,
    Clock3,
    Gauge,
    ServerCrash,
    Timer,
} from 'lucide-react';
import { useEffect, useState } from 'react';
import { EmptyChart } from '@/components/empty-chart';
import { TraceTimeline } from '@/components/trace-timeline';
import { displayTime, useDisplayZone } from '@/lib/display-time';
import { timeLabel } from '@/lib/elapsed-time';
import { useTimelinePages } from '@/lib/timeline-pages';
import { action, box, field, metric, number, Stat } from './shared';
import type { Totals, Href } from './shared';

const panels = {
    history: [
        'Request history',
        'Top endpoints by volume across retained hourly aggregates, including the current partial hour.',
    ],
    backlog: [
        'Live queue depth',
        'Latest client snapshot. Pending counts ready jobs where supported. Total can include delayed and reserved jobs. Refreshes every 15 seconds.',
    ],
    endpoints: [
        'Endpoint performance',
        'Slowest p95 first. Stage times are means in milliseconds. Errors count 5xx responses.',
    ],
    anomalies: [
        'Latency anomalies',
        'Last 10 arrivals vs. the previous 20 per endpoint. Flags a doubling with at least 100 ms extra.',
    ],
    repeated: [
        'Possible N+1 queries',
        'At least five matching SELECTs at one call site in a single execution. Inspect the trace to confirm.',
    ],
    slow: [
        'Slow queries',
        'Calls taking at least 100 ms, grouped by query fingerprint and ranked by total time.',
    ],
    memory: [
        'Possible memory leaks',
        'Three rising 10-request averages on one worker with at least 4 MiB growth. Check retained objects before diagnosing a leak.',
    ],
    queues: [
        'Queue health',
        'Observed attempts and retries. Wait uses matched dispatch and first attempt, including scheduled delays.',
    ],
    timeline: [
        'Distributed trace',
        'Events load in batches for this project. Match an outgoing span with the receiving parent.',
    ],
};
type Panel = keyof typeof panels;
type Row = Record<string, string | number | null>;
type Report = {
    sample: number;
    score: number | null;
    selected: string | null;
    traces: string[];
    sections: Record<Exclude<Panel, 'history' | 'backlog'>, Row[]>;
};

export type OverviewData = {
    report: Report;
    history: { since: string; totals: Totals; routes: Row[] };
    hours: number;
    backlog: Row[];
};

function display(
    key: string,
    value: Row[string],
    hours: number,
    displayZone: string,
) {
    if (value === null || value === '') {
        return '—';
    }

    if (['time', 'first', 'last'].includes(key)) {
        const date = new Date(Number(value) * 1000);

        return Number.isFinite(date.valueOf())
            ? displayTime(date, displayZone) + ' ' + displayZone
            : '—';
    }

    if (key === 'trace') {
        return (
            <Link
                className="font-mono text-sky-400 hover:underline"
                href={
                    '?hours=' +
                    hours +
                    '&trace=' +
                    encodeURIComponent(value) +
                    '#timeline'
                }
            >
                {value}
            </Link>
        );
    }

    return value;
}

const diagnostics: Panel[] = ['anomalies', 'repeated', 'slow', 'memory'];
function Section({
    panel,
    rows: initial,
    trace,
    hours,
    children,
}: {
    panel: Panel;
    rows: Row[];
    trace?: string | null;
    hours: number;
    children?: React.ReactNode;
}) {
    const displayZone = useDisplayZone();

    const [open, setOpen] = useState(
        () =>
            panel === 'history' ||
            (diagnostics.includes(panel) && initial.length > 0) ||
            (typeof location !== 'undefined' && location.hash === '#' + panel),
    );
    const { rows: loaded, state: page } = useTimelinePages(
        initial,
        open && panel === 'timeline' ? (trace ?? undefined) : undefined,
        '0',
        true,
    );
    const rows =
        panel === 'timeline'
            ? [...loaded].sort(
                  (a, b) =>
                      Number(a.time ?? Infinity) - Number(b.time ?? Infinity),
              )
            : loaded;
    const columns = Object.keys(rows[0] ?? {}).filter(
        (key) => panel !== 'timeline' || !['id', 'query_group'].includes(key),
    );
    const [start, move] = useState(0);
    useEffect(() => {
        const jump = () => {
            if (location.hash === '#' + panel) {
                setOpen(true);
                requestAnimationFrame(() =>
                    document.getElementById(panel)?.scrollIntoView(),
                );
            }
        };
        jump();
        window.addEventListener('hashchange', jump);

        return () => window.removeEventListener('hashchange', jump);
    }, [panel]);

    return (
        <section id={panel} className="min-w-0 scroll-mt-20">
            <h3>
                <button
                    className="flex w-full cursor-pointer items-center justify-between gap-4 px-5 py-4 text-left text-sm font-medium hover:bg-muted/30"
                    onClick={() => setOpen(!open)}
                    aria-expanded={open}
                >
                    {panels[panel][0]}
                    <span className="flex items-center gap-3">
                        <span
                            className={
                                'rounded-md px-2 py-0.5 text-xs tabular-nums ' +
                                (diagnostics.includes(panel) && rows.length
                                    ? 'bg-amber-400/10 text-amber-300'
                                    : 'bg-muted text-muted-foreground')
                            }
                        >
                            {rows.length}
                        </span>
                        <ChevronDown
                            className={
                                'size-4 text-muted-foreground transition-transform ' +
                                (open ? 'rotate-180' : '')
                            }
                        />
                    </span>
                </button>
            </h3>
            {open && (
                <>
                    <p className="px-5 pb-4 text-sm leading-relaxed text-muted-foreground">
                        {panels[panel][1]}
                    </p>
                    {children}
                    {panel === 'timeline' && rows.length > 0 && (
                        <div className="border-t">
                            <TraceTimeline
                                key={trace}
                                page={page}
                                records={loaded.map((row) => ({
                                    id: String(row.id),
                                    query_group: String(row.query_group ?? ''),
                                    type: String(row.event),
                                    operation: String(row.operation ?? ''),
                                    payload: {
                                        timestamp: row.time,
                                        duration:
                                            row.ms === null
                                                ? undefined
                                                : Number(row.ms) * 1000,

                                        server: row.server,
                                        service_name: row.service,
                                        execution_id: row.execution,
                                        span: row.span,
                                        parent_span: row.parent,
                                    },
                                }))}
                            />
                        </div>
                    )}
                    {rows.length ? (
                        <div className="overflow-x-auto">
                            <table className="w-full text-left text-sm whitespace-nowrap tabular-nums">
                                <thead className="bg-muted/50 text-xs text-muted-foreground">
                                    <tr>
                                        {columns.map((col) => (
                                            <th
                                                className="px-5 py-3 font-medium capitalize"
                                                key={col}
                                            >
                                                {panel === 'timeline' &&
                                                col === 'ms'
                                                    ? 'Duration'
                                                    : col.replaceAll('_', ' ')}
                                            </th>
                                        ))}
                                    </tr>
                                </thead>
                                <tbody>
                                    {(panel === 'timeline'
                                        ? rows.slice(start, start + 50)
                                        : rows
                                    ).map((row, i) => (
                                        <tr
                                            key={i}
                                            className="border-t hover:bg-muted/30"
                                        >
                                            {columns.map((col) => (
                                                <td
                                                    key={col}
                                                    className="px-5 py-3"
                                                >
                                                    {panel === 'timeline' &&
                                                    col === 'ms'
                                                        ? timeLabel(
                                                              row.ms == null
                                                                  ? null
                                                                  : Number(
                                                                        row.ms,
                                                                    ) * 1000,
                                                          )
                                                        : display(
                                                              col,
                                                              row[col],
                                                              hours,
                                                              displayZone,
                                                          )}
                                                </td>
                                            ))}
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    ) : panel === 'timeline' ? (
                        <div className="h-24 border-t px-5">
                            <EmptyChart
                                shape="waterfall"
                                title="No trace events"
                                size="compact"
                                color="#3b82f6"
                            />
                        </div>
                    ) : (
                        <p className="bg-muted/20 px-5 py-4 text-sm break-words text-muted-foreground">
                            {panel === 'backlog'
                                ? 'No snapshot yet. Set LARAOWL_MONITOR_QUEUES on the client and run its scheduler.'
                                : 'No matching events.'}
                        </p>
                    )}
                    {panel === 'timeline' && rows.length > 50 && (
                        <div className="flex items-center justify-end gap-4 border-t px-5 py-3 text-xs">
                            <button
                                className="cursor-pointer disabled:opacity-40"
                                disabled={!start}
                                onClick={() => move(start - 50)}
                            >
                                Previous
                            </button>
                            <span>
                                {start + 1}–{Math.min(start + 50, rows.length)}{' '}
                                of {rows.length}
                            </span>
                            <button
                                className="cursor-pointer disabled:opacity-40"
                                disabled={start + 50 >= rows.length}
                                onClick={() => move(start + 50)}
                            >
                                Next
                            </button>
                        </div>
                    )}
                </>
            )}
        </section>
    );
}

export function recommendations(sections: Report['sections']) {
    const result: {
        panel: Panel;
        title: string;
        note: string;
        priority: number;
    }[] = [];
    const add = (panel: Panel, title: string, note: string, priority: number) =>
        result.push({ panel, title, note, priority });
    const anomaly = sections.anomalies?.[0];

    if (anomaly) {
        add(
            'anomalies',
            'Latency increased on ' + anomaly.endpoint,
            anomaly.previous_ms +
                ' → ' +
                anomaly.recent_ms +
                ' ms. Compare deployments and downstream calls.',
            3,
        );
    }

    const repeated = sections.repeated?.[0];

    if (repeated) {
        add(
            'repeated',
            'Check for N+1 queries',
            repeated.count +
                ' matching SELECTs at one call site (' +
                repeated.total_ms +
                ' ms). Inspect the trace for a loop.',
            Number(repeated.total_ms) >= 500 ? 3 : 2,
        );
    }

    const slow = sections.slow?.[0];

    if (slow) {
        add(
            'slow',
            'Review slow queries',
            slow.total_ms +
                ' ms combined for ' +
                slow.count +
                ' calls. Check the query plan and index coverage.',
            2,
        );
    }

    const memory = sections.memory?.[0];

    if (memory) {
        add(
            'memory',
            'Review worker memory',
            memory.growth_mib +
                ' MiB growth. Compare worker lifetimes and retained objects.',
            2,
        );
    }

    const queue = sections.queues?.find((r) => Number(r.failed) > 0);

    if (queue) {
        add(
            'queues',
            'Inspect queue ' + queue.queue,
            queue.failed +
                ' failed attempts. Review the earliest exception before retrying.',
            3,
        );
    }

    const route = sections.endpoints?.find(
        (r) =>
            Number(r.requests) >= 20 &&
            Number(r.errors) / Number(r.requests) >= 0.05,
    );

    if (route) {
        add(
            'endpoints',
            'Review ' + route.endpoint,
            route.errors +
                ' server errors across ' +
                route.requests +
                ' requests. Inspect related issues.',
            3,
        );
    }

    return result.sort((a, b) => b.priority - a.priority);
}

function SmartInsights({ report }: { report: Report }) {
    const items = recommendations(report.sections);

    if (!items.length) {
        return null;
    }

    return (
        <section className={box + ' p-5'}>
            <h2 className="font-semibold">Smart insights</h2>
            <p className="mt-1 text-xs text-muted-foreground">
                Based on the latest {number(report.sample)} events · Select a
                finding to inspect the evidence.
            </p>
            <div className="mt-3 divide-y">
                {items.map((item) => (
                    <a
                        key={item.panel}
                        href={'#' + item.panel}
                        className="block rounded-md p-2 text-sm hover:bg-muted/40"
                    >
                        <span className="mr-2 text-xs font-medium text-amber-600 dark:text-amber-400">
                            {item.priority === 3 ? 'High' : 'Review'}
                        </span>
                        <strong className="break-words">{item.title}</strong>
                        <p className="mt-1 text-xs text-muted-foreground">
                            {item.note}
                        </p>
                    </a>
                ))}
            </div>
        </section>
    );
}

export function Overview({
    report,
    history,
    hours,
    backlog,
    href,
}: { href: Href } & OverviewData) {
    const displayZone = useDisplayZone();
    const { sample, score, selected, traces } = report;
    const sections = { ...report.sections, history: history.routes, backlog };
    const { requests, errors, mean_ms, max_ms } = history.totals;
    const [trace, setTrace] = useState(selected ?? '');
    useEffect(() => {
        const timer = window.setInterval(() => {
            if (!document.hidden) {
                router.reload({ only: ['backlog'] });
            }
        }, 15000);

        return () => window.clearInterval(timer);
    }, []);

    return (
        <>
            <div className="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <h2 className="font-semibold">Request health</h2>
                    <p className="mt-1 text-xs text-muted-foreground">
                        Since {displayTime(history.since, displayZone, 'short')}{' '}
                        {displayZone}· Includes the current hour
                    </p>
                </div>
                <select
                    aria-label="History period"
                    className={field}
                    value={hours}
                    onChange={(e) =>
                        router.visit(
                            href('overview', {
                                hours: e.target.value,
                                trace: selected,
                            }),
                            { preserveScroll: true },
                        )
                    }
                >
                    <option value={1}>Current hour</option>
                    <option value={24}>24 hours</option>
                    <option value={168}>7 days</option>
                    <option value={720}>30 days</option>
                </select>
            </div>
            <div
                className={
                    box +
                    ' grid grid-cols-2 divide-x divide-y overflow-hidden md:grid-cols-4 md:divide-y-0'
                }
            >
                <Stat
                    icon={Activity}
                    title="Requests"
                    value={number(requests)}
                />
                <Stat
                    icon={ServerCrash}
                    title="5xx errors"
                    value={number(errors)}
                    hint={
                        requests
                            ? metric((errors / requests) * 100, '% of requests')
                            : undefined
                    }
                />
                <Stat
                    icon={Clock3}
                    title="Mean latency"
                    value={metric(mean_ms, ' ms')}
                />
                <Stat
                    icon={Timer}
                    title="Peak latency"
                    value={metric(max_ms, ' ms')}
                />
            </div>
            <SmartInsights report={report} />
            <section
                className={
                    box +
                    ' grid gap-5 p-5 lg:grid-cols-[1fr_auto] lg:items-center'
                }
            >
                <div className="flex items-center gap-5">
                    <div className="relative grid size-20 shrink-0 place-items-center">
                        {score == null ? (
                            <EmptyChart
                                shape="ring"
                                size="mini"
                                title="No performance score"
                                color="currentColor"
                            />
                        ) : (
                            <>
                                <svg
                                    viewBox="0 0 80 80"
                                    aria-hidden
                                    className="absolute inset-0 -rotate-90"
                                >
                                    <circle
                                        cx="40"
                                        cy="40"
                                        r="36"
                                        fill="none"
                                        strokeWidth="6"
                                        className="stroke-muted"
                                    />
                                    <circle
                                        cx="40"
                                        cy="40"
                                        r="36"
                                        pathLength="100"
                                        fill="none"
                                        strokeWidth="6"
                                        strokeLinecap="round"
                                        strokeDasharray={score + ' 100'}
                                        className={
                                            score === 0
                                                ? 'stroke-none'
                                                : score >= 90
                                                  ? 'stroke-emerald-400'
                                                  : score >= 70
                                                    ? 'stroke-amber-400'
                                                    : 'stroke-rose-400'
                                        }
                                    />
                                </svg>
                                <div className="text-center">
                                    <strong className="text-xl tabular-nums">
                                        {score}
                                    </strong>
                                    <span className="block text-[10px] text-muted-foreground">
                                        / 100
                                    </span>
                                </div>
                            </>
                        )}
                    </div>
                    <div>
                        <h2 className="flex items-center gap-2 font-semibold">
                            <Gauge className="size-4" />
                            Performance score
                        </h2>
                        <p className="mt-1 text-sm text-muted-foreground">
                            Based on the latest {number(sample)} events,
                            independent of the history period.
                        </p>
                        <details className="mt-2 text-xs text-muted-foreground">
                            <summary className="cursor-pointer hover:text-foreground">
                                How scoring works
                            </summary>
                            <p className="mt-2 max-w-lg leading-relaxed">
                                We sample up to 2,000 events. Requests up to 300
                                ms earn full credit, up to 1,200 ms earn half.
                                Slower requests and 5xx responses earn zero.
                            </p>
                        </details>
                    </div>
                </div>
                <Link
                    className="inline-flex items-center gap-2 text-sm font-medium hover:underline"
                    href={href('releases')}
                >
                    View releases <ArrowRight className="size-4" />
                </Link>
            </section>
            {(
                [
                    ['Diagnostics', diagnostics],
                    [
                        'Traffic & queues',
                        ['history', 'endpoints', 'queues', 'backlog'],
                    ],
                ] as [string, Panel[]][]
            ).map(([title, keys]) => (
                <div key={title}>
                    <h2 className="mb-3 font-semibold">{title}</h2>
                    <div className={box + ' divide-y overflow-hidden'}>
                        {keys.map((panel) => (
                            <Section
                                key={panel}
                                panel={panel}
                                rows={sections[panel]}
                                hours={hours}
                            />
                        ))}
                    </div>
                </div>
            ))}
            <div className={box + ' overflow-hidden'}>
                <Section
                    key={selected}
                    trace={selected}
                    panel="timeline"
                    rows={sections.timeline}
                    hours={hours}
                >
                    <form
                        className="flex flex-wrap gap-2 px-5 pb-5"
                        onSubmit={(event) => {
                            event.preventDefault();

                            if (trace.trim()) {
                                router.visit(
                                    href('overview', { trace: trace.trim() }) +
                                        '#timeline',
                                );
                            }
                        }}
                    >
                        <input
                            aria-label="Trace ID"
                            placeholder="Enter a trace ID"
                            list="traces"
                            required
                            maxLength={64}
                            value={trace}
                            onChange={(e) => setTrace(e.target.value)}
                            className={field + ' flex-1 basis-44 font-mono'}
                        />
                        <datalist id="traces">
                            {traces.map((id) => (
                                <option value={id} key={id} />
                            ))}
                        </datalist>
                        <button className={action}>Load trace</button>
                    </form>
                </Section>
            </div>
        </>
    );
}
