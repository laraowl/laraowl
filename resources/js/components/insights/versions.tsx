import { displayTime, useDisplayZone } from '@/lib/display-time';
import { Link, router } from '@inertiajs/react';
import {
    Activity,
    ArrowLeftRight,
    ArrowRight,
    ArrowUpRight,
    CircleCheck,
    CircleDot,
    Clock3,
    GitBranch,
    GitCommitHorizontal,
    GitCompareArrows,
    History,
    ServerCrash,
    Tags,
    TriangleAlert,
} from 'lucide-react';
import { useState } from 'react';
import { action, box, Empty, field, metric, number, Stat } from './shared';
import type { Href, Period, Periods, Tab } from './shared';

type Scope = { scope: string; service: string; environment: string };
type Comparison = {
    baseline: string;
    base_id: string;
    base_sha: string | null;
    previous_rate: number;
    previous_p95: number | null;
    previous_requests: number;
    points: number;
    latency_change: number | null;
    ready: boolean;
    signals: string[];
};
type Release = {
    identity: string;
    name: string;
    branch: string | null;
    repository: string | null;
    commit_sha: string | null;
    first_seen: string;
    last_seen: string;
    requests: number;
    errors: number;
    rate: number | null;
    p95: number | null;
    p50: number | null;
    p99: number | null;
    timed: number;
    queries: number | null;
    queries_samples: number;
    peak_memory_usage: number | null;
    peak_memory_usage_samples: number;
    issues: number;
    comparison: Comparison | null;
};
function Status({ item }: { item: Release }) {
    const comparison = item.comparison;
    const regression = !!comparison?.signals.length;

    return (
        <span
            className={
                'inline-flex items-center gap-1 rounded-full px-2.5 py-1 text-xs font-medium ' +
                (regression
                    ? 'bg-red-500/10 text-red-500'
                    : comparison?.ready
                      ? 'bg-emerald-500/10 text-emerald-400'
                      : 'bg-muted text-muted-foreground')
            }
        >
            {regression && <TriangleAlert className="size-3" />}
            {regression
                ? 'Regression'
                : comparison?.ready
                  ? 'Stable'
                  : comparison
                    ? 'Collecting data'
                    : item.requests
                      ? 'Observed'
                      : 'No requests'}
        </span>
    );
}
export type Versions = {
    scopes: Scope[];
    scope: string | null;
    items: Release[];
    returned?: {
        issue_number: number;
        title: string;
        status: string;
        regressed_release: string;
    }[];
};
type Row = [string, number | null, number | null, string?, boolean?];
const label = (r: Release) =>
    r.name + (r.commit_sha ? ' · ' + r.commit_sha.slice(0, 8) : '');
const range = (p: Period) =>
    p.start === p.end ? p.start : p.start + ' – ' + p.end;
const rate = (p: Period) => (p.requests ? (p.errors / p.requests) * 100 : null);

function Metrics({
    before,
    after,
    rows,
}: {
    before: string;
    after: string;
    rows: Row[];
}) {
    return (
        <div
            className={box + ' overflow-hidden'}
            role="group"
            aria-label="Metric comparison"
        >
            <div className="hidden grid-cols-[1fr_1.1fr_1.1fr_0.9fr] gap-3 bg-muted/40 px-5 py-4 text-right text-xs font-medium break-words text-muted-foreground sm:grid">
                <span className="self-end text-left">Metric</span>
                <span>
                    Baseline
                    <strong className="mt-1 block text-sm text-foreground">
                        {before}
                    </strong>
                </span>
                <span>
                    Target
                    <strong className="mt-1 block text-sm text-foreground">
                        {after}
                    </strong>
                </span>
                <span className="self-end">Change</span>
            </div>
            {rows.map(([title, a, b, unit = '', neutral]) => {
                const diff =
                    a !== null && b !== null
                        ? Number((b - a).toFixed(3))
                        : null;
                const color =
                    neutral || !diff
                        ? 'text-muted-foreground'
                        : diff > 0
                          ? 'text-rose-400'
                          : 'text-emerald-400';
                const peak = Math.max(a ?? 0, b ?? 0);

                return (
                    <div
                        key={title}
                        className="grid grid-cols-3 items-center gap-3 border-t p-4 text-right text-sm tabular-nums first-of-type:border-0 sm:grid-cols-[1fr_1.1fr_1.1fr_0.9fr] sm:p-5"
                    >
                        <div className="col-span-3 text-left font-medium sm:col-span-1">
                            {title}
                        </div>
                        {[a, b].map((n, i) => (
                            <div key={i} className="min-w-0 break-words">
                                <span className="mb-1 block text-xs text-muted-foreground sm:hidden">
                                    {i ? 'Target' : 'Baseline'}
                                </span>
                                {metric(n, unit)}
                                <div className="mt-2 h-1 overflow-hidden rounded-full bg-muted">
                                    <div
                                        className={
                                            'h-full rounded-full ' +
                                            (i ? 'bg-sky-400' : 'bg-zinc-500')
                                        }
                                        style={{
                                            width: peak
                                                ? (100 * (n ?? 0)) / peak + '%'
                                                : '0%',
                                        }}
                                    />
                                </div>
                            </div>
                        ))}
                        <div className={'font-medium break-words ' + color}>
                            <span className="mb-1 block text-xs text-muted-foreground sm:hidden">
                                Change
                            </span>
                            {diff !== null && diff > 0 ? '+' : ''}
                            {metric(diff, unit === '%' ? ' pp' : unit)}
                        </div>
                    </div>
                );
            })}
            <p className="border-t px-5 py-3 text-xs leading-relaxed text-muted-foreground">
                Change is target minus baseline. Error rates use percentage
                points (pp). A dash means no measurement.
            </p>
        </div>
    );
}

export function PeriodComparison({
    periods,
    href,
}: {
    periods: Periods;
    href: Href;
}) {
    const { before: a, after: b, max, days } = periods;
    const [left, setLeft] = useState(a.end);
    const [right, setRight] = useState(b.end);
    const [duration, setDuration] = useState(days);
    const same = left === right;

    return (
        <>
            <div>
                <h2 className="font-semibold">Project traffic</h2>
                <p className="mt-1 text-sm text-muted-foreground">
                    Compare all services across two equal periods. Pick the last
                    complete UTC day of each period.
                </p>
            </div>
            <form
                className="grid gap-4 sm:grid-cols-2 lg:grid-cols-[1fr_1fr_1fr_auto] lg:items-end"
                onSubmit={(e) => {
                    e.preventDefault();

                    if (!same) {
                        router.visit(
                            href('comparisons', {
                                mode: 'periods',
                                days: duration,
                                baseline_end: left,
                                target_end: right,
                            }),
                            { preserveScroll: true },
                        );
                    }
                }}
            >
                <label className="grid min-w-0 gap-2 text-xs text-muted-foreground">
                    Period length
                    <select
                        className={field}
                        value={duration}
                        onChange={(e) => setDuration(Number(e.target.value))}
                    >
                        {[1, 7, 30].map((d) => (
                            <option key={d} value={d}>
                                {d} {d === 1 ? 'day' : 'days'}
                            </option>
                        ))}
                    </select>
                </label>
                {[left, right].map((day, i) => (
                    <label
                        key={i}
                        className="grid min-w-0 gap-2 text-xs text-muted-foreground"
                    >
                        {i ? 'Target ends' : 'Baseline ends'}
                        <input
                            type="date"
                            className={field + ' w-full'}
                            required
                            min="1970-02-01"
                            max={max}
                            value={day}
                            onChange={(e) =>
                                (i ? setRight : setLeft)(e.target.value)
                            }
                        />
                    </label>
                ))}
                <button className={action + ' self-end'} disabled={same}>
                    Compare
                </button>
                {same && (
                    <span
                        role="alert"
                        className="col-span-full text-sm text-amber-300"
                    >
                        Choose two different end dates.
                    </span>
                )}
            </form>
            <div className="space-y-2 text-xs text-muted-foreground sm:hidden">
                <p>Baseline · {range(a)}</p>
                <p>Target · {range(b)}</p>
            </div>
            {(!a.requests || !b.requests) && (
                <p className="text-sm text-muted-foreground">
                    At least one period has no retained requests. Choose dates
                    with traffic for a meaningful comparison.
                </p>
            )}
            <Metrics
                before={range(a)}
                after={range(b)}
                rows={[
                    ['Requests', a.requests, b.requests, '', true],
                    ['Server errors', a.errors, b.errors],
                    ['5xx rate', rate(a), rate(b), '%'],
                    ['Mean latency', a.mean_ms, b.mean_ms, ' ms'],
                    ['Peak latency', a.max_ms, b.max_ms, ' ms'],
                ]}
            />
        </>
    );
}

function Commit({ item }: { item: Release }) {
    const displayZone = useDisplayZone();
    const { repository: repo, commit_sha: sha, branch } = item;
    const valid =
        repo &&
        sha &&
        /^[\w-]+\/[\w-][\w.-]*$/.test(repo) &&
        /^[0-9a-f]{7,64}$/.test(sha);

    return (
        <div className="flex flex-wrap items-center gap-4 text-xs break-all text-muted-foreground">
            {branch && (
                <span className="inline-flex min-w-0 items-center gap-1.5">
                    <GitBranch className="size-3.5 shrink-0" />
                    {branch}
                </span>
            )}
            {sha && (
                <span className="inline-flex items-center gap-1.5 font-mono">
                    <GitCommitHorizontal className="size-4" />
                    {valid ? (
                        <a
                            className="inline-flex items-center gap-1 hover:text-foreground hover:underline"
                            href={
                                'https://github.com/' + repo + '/commit/' + sha
                            }
                            target="_blank"
                            rel="noreferrer"
                        >
                            {sha.slice(0, 8)}
                            <ArrowUpRight className="size-3" />
                        </a>
                    ) : (
                        sha.slice(0, 8)
                    )}
                </span>
            )}
            <span>
                Last seen {displayTime(item.last_seen, displayZone, 'short')}{' '}
                {displayZone}
            </span>
        </div>
    );
}

function Releases({
    data,
    item,
    href,
}: {
    data: Versions;
    item: Release;
    href: Href;
}) {
    const displayZone = useDisplayZone();
    return (
        <>
            <section className={box}>
                <div className="flex flex-wrap items-center justify-between gap-4 border-b p-5">
                    <div className="min-w-0 space-y-2">
                        <div className="flex flex-wrap items-center gap-3">
                            <h2 className="text-xl font-semibold break-all">
                                {item.name}
                            </h2>
                            <Status item={item} />
                        </div>
                        <Commit item={item} />
                    </div>
                    {data.items.length >= 2 && (
                        <Link
                            className={action}
                            href={href('comparisons', {
                                release: item.identity,
                                base: item.comparison?.base_id,
                            })}
                        >
                            <GitCompareArrows className="size-4" />
                            Compare releases
                        </Link>
                    )}
                </div>
                <div className="grid grid-cols-2 md:grid-cols-4">
                    <Stat
                        icon={Activity}
                        title="Requests"
                        value={number(item.requests)}
                    />
                    <Stat
                        icon={ServerCrash}
                        title="5xx rate"
                        value={metric(item.rate, '%')}
                        hint={number(item.errors) + ' server errors'}
                    />
                    <Stat
                        icon={Clock3}
                        title="P95 latency"
                        value={metric(item.p95, ' ms')}
                    />
                    <Stat
                        icon={CircleDot}
                        title="New issues"
                        value={number(item.issues)}
                    />
                </div>
            </section>
            <div>
                <h2 className="font-semibold">Release history</h2>
                <p className="mt-1 text-sm text-muted-foreground">
                    Select a version to inspect it. The latest 50 releases are
                    ordered by first observation.
                </p>
            </div>
            <div className={box + ' divide-y overflow-hidden'}>
                <div className="hidden grid-cols-[2fr_1.5fr_1fr_1fr_1fr_1.4fr] items-center gap-2 bg-muted/40 px-5 py-3 text-right text-xs text-muted-foreground lg:grid">
                    <span className="text-left">Version</span>
                    <span className="text-left">
                        First seen ({displayZone})
                    </span>
                    <span>Requests</span>
                    <span>5xx rate</span>
                    <span>P95</span>
                    <span>Status</span>
                </div>
                {data.items.map((r) => (
                    <Link
                        key={r.identity}
                        href={href('releases', {
                            release: r.identity,
                            base: null,
                        })}
                        preserveScroll
                        aria-current={
                            item.identity === r.identity ? 'true' : undefined
                        }
                        className={
                            'grid grid-cols-3 items-center gap-3 border-l-2 px-4 py-4 text-sm tabular-nums transition-colors hover:bg-muted/40 lg:grid-cols-[2fr_1.5fr_1fr_1fr_1fr_1.4fr] lg:gap-2 lg:px-5 lg:text-right ' +
                            (r.identity === item.identity
                                ? 'border-l-sky-400 bg-sky-400/5'
                                : 'border-l-transparent')
                        }
                    >
                        <span className="col-span-2 min-w-0 text-left font-semibold break-all lg:col-span-1">
                            {r.name}{' '}
                            <span className="font-mono text-xs font-normal text-muted-foreground">
                                {r.commit_sha?.slice(0, 8)}
                            </span>
                        </span>
                        <span className="col-span-3 text-left text-xs text-muted-foreground lg:col-span-1">
                            {displayTime(r.first_seen, displayZone, 'short')}
                            <span className="lg:hidden"> {displayZone}</span>
                        </span>
                        <span>
                            <small className="block text-muted-foreground lg:hidden">
                                Requests
                            </small>
                            {number(r.requests)}
                        </span>
                        <span>
                            <small className="block text-muted-foreground lg:hidden">
                                5xx rate
                            </small>
                            {metric(r.rate, '%')}
                        </span>
                        <span>
                            <small className="block text-muted-foreground lg:hidden">
                                P95
                            </small>
                            {metric(r.p95, ' ms')}
                        </span>
                        <span className="col-start-3 row-start-1 justify-self-end lg:col-start-auto lg:row-start-auto">
                            <Status item={r} />
                        </span>
                    </Link>
                ))}
            </div>
        </>
    );
}

function Compare({
    items,
    item,
    base,
    href,
}: {
    items: Release[];
    item: Release;
    base?: string | null;
    href: Href;
}) {
    const previous =
        items.find(
            (r) =>
                r.identity === (base || item.comparison?.base_id) &&
                r.identity !== item.identity,
        ) ?? items.find((r) => r.identity !== item.identity);

    if (!previous) {
        return (
            <Empty icon={GitCompareArrows} title="One more release needed">
                Send requests from a second version of this service or compare
                two time periods above.
            </Empty>
        );
    }

    const a = previous,
        b = item;
    const visit = (left: string, right: string) =>
        router.visit(href('comparisons', { base: left, release: right }), {
            preserveScroll: true,
        });
    const c = b.comparison?.base_id === a.identity ? b.comparison : null;
    const count = Math.min(a.requests, b.requests);

    return (
        <>
            <div className="grid items-end gap-3 sm:grid-cols-[1fr_auto_1fr]">
                {[a, b].map((r, i) => (
                    <label
                        key={i}
                        className={
                            'grid min-w-0 gap-2 text-xs font-medium text-muted-foreground ' +
                            (i ? 'sm:col-start-3' : '')
                        }
                    >
                        {i ? 'Target release' : 'Baseline release'}
                        <select
                            className={field + ' w-full'}
                            value={r.identity}
                            onChange={(e) => {
                                const id = e.target.value;

                                if (id === (i ? a : b).identity) {
                                    visit(b.identity, a.identity);
                                } else if (i) {
                                    visit(a.identity, id);
                                } else {
                                    visit(id, b.identity);
                                }
                            }}
                        >
                            {items.map((x) => (
                                <option key={x.identity} value={x.identity}>
                                    {label(x)}
                                </option>
                            ))}
                        </select>
                    </label>
                ))}
                <button
                    className="col-start-1 row-start-2 grid size-10 cursor-pointer place-items-center justify-self-center rounded-lg border hover:bg-muted sm:col-start-2 sm:row-start-1"
                    aria-label="Swap releases"
                    title="Swap releases"
                    onClick={() => visit(b.identity, a.identity)}
                >
                    <ArrowLeftRight className="size-4" />
                </button>
            </div>
            <div className="flex flex-wrap items-center justify-between gap-3 text-sm">
                {count < 20 ? (
                    <span className="inline-flex items-center gap-2 text-muted-foreground">
                        <History className="size-4 shrink-0" />
                        Collecting data. Each release needs 20 requests for
                        regression checks.
                    </span>
                ) : c ? (
                    <span className="flex flex-wrap items-center gap-2">
                        <Status item={b} />
                        {c.signals.join(' · ')}
                    </span>
                ) : (
                    <span className="text-muted-foreground">
                        Custom comparison. Automatic alerts use the previous
                        release with traffic.
                    </span>
                )}
                <Link
                    href={href('releases', { release: b.identity })}
                    className="inline-flex items-center gap-1 font-medium hover:underline"
                >
                    Inspect target <ArrowRight className="size-4" />
                </Link>
            </div>
            <Metrics
                before={label(a)}
                after={label(b)}
                rows={[
                    ['Requests', a.requests, b.requests, '', true],
                    ['Server errors', a.errors, b.errors],
                    ['5xx rate', a.rate, b.rate, '%'],
                    ['P50 latency', a.p50, b.p50, ' ms'],
                    ['P95 latency', a.p95, b.p95, ' ms'],
                    ['P99 latency', a.p99, b.p99, ' ms'],
                    ['Queries / request', a.queries, b.queries],
                    [
                        'Mean peak memory',
                        a.peak_memory_usage,
                        b.peak_memory_usage,
                        ' MiB',
                    ],
                    ['New issues', a.issues, b.issues],
                ]}
            />
            <p className="mt-2 text-xs text-muted-foreground">
                Samples (baseline → target) · Latency {a.timed} → {b.timed} ·
                Queries {a.queries_samples} → {b.queries_samples} · Memory{' '}
                {a.peak_memory_usage_samples} → {b.peak_memory_usage_samples}.
                Missing measurements are excluded.
            </p>
        </>
    );
}

function Regressions({
    data,
    href,
    path,
}: {
    data: Versions;
    href: Href;
    path: string;
}) {
    const flagged = data.items.filter((x) => x.comparison?.signals.length);
    const checked = data.items.filter((x) => x.comparison?.ready).length;
    const returned = data.returned ?? [];

    return (
        <>
            <div className="space-y-1">
                <h2 className="font-semibold">Performance regressions</h2>
                <p className="text-sm leading-relaxed text-muted-foreground">
                    Each version is checked against the previous release with
                    traffic. {checked} of {data.items.length} releases have
                    enough data.
                </p>
            </div>
            {flagged.length ? (
                <div className={box + ' divide-y'}>
                    {flagged.map((item) => {
                        const c = item.comparison!;

                        return (
                            <Link
                                className="flex flex-wrap items-center justify-between gap-4 p-5 hover:bg-muted/30"
                                key={item.identity}
                                href={href('comparisons', {
                                    release: item.identity,
                                    base: c.base_id,
                                })}
                            >
                                <div className="min-w-0 space-y-2">
                                    <div className="flex flex-wrap items-center gap-2 text-sm font-semibold break-all">
                                        <TriangleAlert className="size-4 text-rose-400" />
                                        {label(item)}
                                        <span className="font-normal text-muted-foreground">
                                            vs {c.baseline}
                                        </span>
                                    </div>
                                    <p className="text-sm text-rose-400">
                                        {c.signals
                                            .map((s) =>
                                                s === 'Error rate'
                                                    ? '5xx rate +' +
                                                      number(c.points) +
                                                      ' pp'
                                                    : 'P95 latency +' +
                                                      metric(
                                                          c.latency_change,
                                                          '%',
                                                      ),
                                            )
                                            .join(' · ')}
                                    </p>
                                </div>
                                <span className="inline-flex items-center gap-2 text-sm">
                                    Compare <ArrowRight className="size-4" />
                                </span>
                            </Link>
                        );
                    })}
                </div>
            ) : (
                <Empty
                    icon={checked ? CircleCheck : History}
                    title={
                        checked
                            ? 'No performance regressions detected'
                            : 'Waiting for more traffic'
                    }
                >
                    {checked
                        ? 'No eligible comparisons crossed a threshold.'
                        : 'We need two releases with at least 20 requests each. You can still compare their measurements.'}
                </Empty>
            )}
            <details className="text-sm text-muted-foreground">
                <summary className="cursor-pointer hover:text-foreground">
                    When does a release trigger an alert?
                </summary>
                <p className="mt-2 max-w-3xl leading-relaxed">
                    Enabled performance anomaly rules check the latest release
                    after both versions reach 20 requests. The 5xx rate must
                    rise by at least 2 percentage points with at least 3 server
                    errors, or P95 latency must rise by at least 30% and 50 ms.
                </p>
            </details>
            <div>
                <h2 className="mb-3 font-semibold">Issues that returned</h2>
                {returned.length ? (
                    <div className={box + ' divide-y'}>
                        {returned.map((issue) => {
                            const version = data.items.find(
                                (x) => x.identity === issue.regressed_release,
                            );

                            return (
                                <Link
                                    className="flex flex-wrap items-center justify-between gap-3 p-4 text-sm hover:bg-muted/30"
                                    key={issue.issue_number}
                                    href={
                                        path.replace(
                                            /\/insights$/,
                                            '/issues/',
                                        ) + issue.issue_number
                                    }
                                >
                                    <span className="min-w-0 break-all">
                                        #{issue.issue_number} · {issue.title}
                                    </span>
                                    <span className="inline-flex items-center gap-2 break-all text-muted-foreground">
                                        {version && label(version)} ·{' '}
                                        {issue.status}
                                        <ArrowUpRight className="size-4" />
                                    </span>
                                </Link>
                            );
                        })}
                    </div>
                ) : (
                    <p className={box + ' p-5 text-sm text-muted-foreground'}>
                        No previously resolved issues have returned in these
                        releases.
                    </p>
                )}
            </div>
        </>
    );
}

export function VersionPanel({
    tab,
    data,
    href,
    release,
    base,
    path,
}: {
    tab: Exclude<Tab, 'overview'>;
    data: Versions;
    href: Href;
    release?: string | null;
    base?: string | null;
    path: string;
}) {
    const item = release
        ? data.items.find((r) => r.identity === release)
        : data.items[0];

    if (
        !data.items.length ||
        (!item && tab !== 'regressions') ||
        (tab === 'comparisons' &&
            base &&
            !data.items.some((r) => r.identity === base))
    ) {
        if (data.items.length || data.scopes.length) {
            return (
                <Empty icon={Tags} title="Release unavailable">
                    This selection is outside the latest results.{' '}
                    <Link
                        className="underline"
                        href={href('releases', {
                            scope: null,
                            release: null,
                            base: null,
                        })}
                    >
                        Show latest releases
                    </Link>
                </Empty>
            );
        }

        return (
            <Empty icon={Tags} title="No releases observed yet">
                Send a request with the updated SDK. If your build has no
                version metadata, set <code>LARAOWL_RELEASE</code> when
                deploying.
            </Empty>
        );
    }

    if (tab === 'regressions') {
        return <Regressions data={data} href={href} path={path} />;
    }

    if (!item) {
        return null;
    }

    if (tab === 'comparisons') {
        return (
            <Compare items={data.items} item={item} base={base} href={href} />
        );
    }

    return <Releases data={data} item={item} href={href} />;
}
