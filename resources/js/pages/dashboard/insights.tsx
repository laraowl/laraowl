import { Head, Link, router } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import type { ReactNode } from 'react';
import AppLayout from '@/layouts/app-layout';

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
    releases: [
        'Deployments',
        'First and last observed request per release in this sample.',
    ],
    queues: [
        'Queue health',
        'Observed attempts and retries. Wait uses matched dispatch and first attempt, including scheduled delays.',
    ],
    timeline: [
        'Distributed trace',
        'Up to 200 events for this project in timestamp order. Match an outgoing span with the receiving parent.',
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

type Props = {
    report: Report;
    history: { since: string; totals: Row; routes: Row[] };
    hours: number;
    backlog: Row[];
};

function Waterfall({ rows }: { rows: Row[] }) {
    const start = Math.min(...rows.map((row) => Number(row.time)));
    const spans = rows.map((row) => ({
        offset: Math.max(0, (Number(row.time) - start) * 1000),
        duration: Math.max(0, Number(row.ms)),
        label: [row.event, row.server, row.operation]
            .filter(Boolean)
            .join(' · '),
    }));
    const end = Math.max(
        1,
        ...spans.map((span) => span.offset + span.duration),
    );

    return (
        <figure className="space-y-2 border-t p-5 text-xs tabular-nums">
            <figcaption className="flex justify-between text-muted-foreground">
                <span>Trace waterfall · 0 ms</span>
                <span>{end.toFixed(2)} ms</span>
            </figcaption>
            {spans.map(({ offset, duration, label }, index) => (
                <div
                    key={index}
                    className="grid gap-1 sm:grid-cols-[32%_1fr_7rem] sm:items-center"
                >
                    <span className="truncate" title={label}>
                        {label}
                    </span>
                    <div
                        className="relative h-4 overflow-hidden rounded bg-muted"
                        title={`Start +${offset.toFixed(2)} ms`}
                    >
                        <div
                            className="absolute inset-y-0 min-w-0.5 rounded bg-sky-500"
                            style={{
                                left: `min(${(100 * offset) / end}%, calc(100% - 2px))`,
                                width: `${(100 * duration) / end}%`,
                            }}
                        />
                    </div>
                    <span className="sm:text-right">
                        {duration.toFixed(2)} ms
                    </span>
                </div>
            ))}
        </figure>
    );
}

function display(key: string, value: Row[string], hours: number) {
    if (value === null || value === '') {
        return '—';
    }

    if (['time', 'first', 'last'].includes(key)) {
        const date = new Date(Number(value) * 1000);

        return Number.isFinite(date.valueOf()) ? date.toISOString() : '—';
    }

    if (key === 'trace') {
        return (
            <Link
                className="text-primary underline"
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

export default function Insights({ report, history, hours, backlog }: Props) {
    const { sample, score, selected, traces } = report;
    const sections = { ...report.sections, history: history.routes, backlog };
    useEffect(() => {
        const timer = window.setInterval(() => {
            if (!document.hidden) {
router.reload({ only: ['backlog'] });
}
        }, 15000);

        return () => window.clearInterval(timer);
    }, []);
    const [trace, setTrace] = useState(selected ?? '');

    return (
        <>
            <Head title="Performance insights" />
            <div className="mx-auto w-full min-w-0 space-y-6 pb-10">
                <header className="flex flex-wrap items-center justify-between gap-5 rounded-xl border bg-card p-6">
                    <div>
                        <h1 className="text-2xl font-semibold">
                            Performance insights
                        </h1>
                        <p className="mt-2 text-sm text-muted-foreground">
                            Latest {sample.toLocaleString()} events · Up to
                            2,000 sampled for score and diagnostics
                        </p>
                        <p className="text-sm text-muted-foreground">
                            Requests up to 300 ms earn full credit, up to 1,200
                            ms earn half. Slower requests and 5xx earn zero.
                        </p>
                    </div>
                    <div className="text-right">
                        <p className="text-xs tracking-widest uppercase">
                            Score
                        </p>
                        <strong className="text-3xl tabular-nums">
                            {score ?? '—'} / 100
                        </strong>
                    </div>
                </header>
                <nav className="flex flex-wrap gap-2">
                    {(Object.keys(panels) as Panel[]).map((key) => (
                        <a
                            key={key}
                            href={'#' + key}
                            className="rounded-full border px-3 py-1 text-sm hover:bg-muted"
                        >
                            {panels[key][0]}
                        </a>
                    ))}
                </nav>
                {(Object.keys(panels) as Panel[]).map((key) => {
                    const rows = sections[key];
                    const columns = Object.keys(rows[0] ?? {});

                    return (
                        <section
                            key={key}
                            id={key}
                            className="min-w-0 scroll-mt-20 rounded-xl border bg-card"
                        >
                            <div className="p-5">
                                <h2 className="text-lg font-semibold">
                                    {panels[key][0]}
                                </h2>
                                {key === 'history' && (
                                    <div className="my-3 flex flex-wrap items-center gap-3 text-sm">
                                        <select
                                            aria-label="History period"
                                            className="rounded-md border bg-background px-3 py-2"
                                            value={hours}
                                            onChange={(e) =>
                                                router.get(
                                                    window.location.pathname,
                                                    {
                                                        hours: Number(
                                                            e.target.value,
                                                        ),
                                                        trace:
                                                            selected ??
                                                            undefined,
                                                    },
                                                    { preserveScroll: true },
                                                )
                                            }
                                        >
                                            <option value={1}>
                                                Current hour
                                            </option>
                                            <option value={24}>24 hours</option>
                                            <option value={168}>7 days</option>
                                            <option value={720}>30 days</option>
                                        </select>
                                        <span>
                                            Since{' '}
                                            {new Date(
                                                history.since,
                                            ).toLocaleString()}
                                        </span>
                                        <strong>
                                            {Number(
                                                history.totals.requests,
                                            ).toLocaleString()}{' '}
                                            requests · {history.totals.errors}{' '}
                                            errors ·{' '}
                                            {history.totals.mean_ms ?? '—'} ms
                                            mean ·{' '}
                                            {history.totals.max_ms ?? '—'} ms
                                            max
                                        </strong>
                                    </div>
                                )}
                                <p className="text-sm text-muted-foreground">
                                    {panels[key][1]}
                                </p>
                                {key === 'timeline' && (
                                    <form
                                        className="mt-4 flex flex-wrap gap-2"
                                        onSubmit={(event) => {
                                            event.preventDefault();
                                            router.get(
                                                window.location.pathname +
                                                    '#timeline',
                                                { trace: trace.trim(), hours },
                                                { preserveScroll: true },
                                            );
                                        }}
                                    >
                                        <input
                                            aria-label="Trace ID"
                                            list="traces"
                                            required
                                            maxLength={64}
                                            value={trace}
                                            onChange={(e) =>
                                                setTrace(e.target.value)
                                            }
                                            className="min-w-0 flex-1 rounded-md border bg-background px-3 font-mono text-sm"
                                        />
                                        <datalist id="traces">
                                            {traces.map((id) => (
                                                <option value={id} key={id} />
                                            ))}
                                        </datalist>
                                        <button className="rounded-md bg-primary px-4 py-2 text-sm text-primary-foreground">
                                            Load trace
                                        </button>
                                    </form>
                                )}
                            </div>
                            {key === 'timeline' && rows.length > 0 && (
                                <Waterfall rows={rows} />
                            )}
                            {rows.length ? (
                                <div className="overflow-x-auto">
                                    <table className="w-full text-left text-sm whitespace-nowrap tabular-nums">
                                        <thead className="bg-muted text-xs text-muted-foreground uppercase">
                                            <tr>
                                                {columns.map((col) => (
                                                    <th
                                                        className="px-5 py-3"
                                                        key={col}
                                                    >
                                                        {col.replaceAll(
                                                            '_',
                                                            ' ',
                                                        )}
                                                    </th>
                                                ))}
                                            </tr>
                                        </thead>
                                        <tbody>
                                            {rows.map((row, i) => (
                                                <tr
                                                    key={i}
                                                    className="border-t hover:bg-muted/40"
                                                >
                                                    {columns.map((col) => (
                                                        <td
                                                            key={col}
                                                            className="px-5 py-3"
                                                        >
                                                            {display(
                                                                col,
                                                                row[col],
                                                                hours,
                                                            )}
                                                        </td>
                                                    ))}
                                                </tr>
                                            ))}
                                        </tbody>
                                    </table>
                                </div>
                            ) : (
                                <p className="border-t px-5 py-4 text-sm break-words text-muted-foreground">
                                    {key === 'backlog'
                                        ? 'No snapshot yet. Set LARAOWL_MONITOR_QUEUES on the client and run its scheduler.'
                                        : 'No matching events.'}
                                </p>
                            )}
                        </section>
                    );
                })}
            </div>
        </>
    );
}

Insights.layout = (page: ReactNode) => (
    <AppLayout breadcrumbs={[{ title: 'Performance insights', href: '#' }]}>
        {page}
    </AppLayout>
);
