import { ArrowRightLeft, Flame, Repeat2, X } from 'lucide-react';
import { useEffect, useState, useMemo } from 'react';
import { Button } from '@/components/ui/button';
import { localEvents } from '@/lib/telemetry-details';
import {
    timelineRead,
    useTimelinePages,
    useTimelineUrl,
} from '@/lib/timeline-pages';
import type { PageStatus } from '@/lib/timeline-pages';
import {
    buildTimeline,
    compareTimings,
    timeLabel,
    timelineStats,
} from '@/lib/trace-timeline';
import type { TimelineRecord, TimelineStats } from '@/lib/trace-timeline';

export function PageProgress({ page }: { page: PageStatus }) {
    if (page.status === 'done') {
        return null;
    }

    return (
        <div
            className="flex flex-wrap items-center gap-2 px-5 pb-3 text-xs text-muted-foreground"
            role="status"
        >
            {page.status === 'loading'
                ? 'Loading remaining events…'
                : page.status === 'paused'
                  ? 'More events available.'
                  : 'Could not load the next page.'}{' '}
            Analysis is partial.
            {page.status !== 'loading' && (
                <Button variant="outline" size="xs" onClick={page.resume}>
                    {page.status === 'failed' ? 'Retry' : 'Load more'}
                </Button>
            )}
        </div>
    );
}

function Difference({
    current,
    stats,
}: {
    current: TimelineStats;
    stats: TimelineStats;
}) {
    const values = compareTimings(current, stats);
    const delta = values[0].delta;

    return (
        <div className="space-y-2">
            <p className="break-words">
                <strong>
                    #{stats.request?.recordId} · {stats.request?.label}
                </strong>
                {stats.request?.label !== current.request?.label && (
                    <span className="ml-2 text-amber-600 dark:text-amber-400">
                        Different endpoint
                    </span>
                )}
                {delta !== null && (
                    <span>
                        {' '}
                        ·{' '}
                        {delta === 0
                            ? 'Same duration'
                            : 'Current request is ' +
                              timeLabel(Math.abs(delta)) +
                              (delta > 0 ? ' slower' : ' faster')}
                    </span>
                )}
            </p>
            <div className="max-h-60 overflow-auto rounded-xl border">
                <table className="w-full text-right text-[11px] whitespace-nowrap tabular-nums sm:text-xs">
                    <thead className="sticky top-0 bg-card text-muted-foreground">
                        <tr>
                            <th className="p-2 text-left">Metric</th>
                            <th className="p-2">Current</th>
                            <th className="p-2">Baseline</th>
                            <th className="p-2">Change</th>
                        </tr>
                    </thead>
                    <tbody>
                        {values.map(({ name, current, baseline, delta }) => {
                            const format = (value: number | null) =>
                                value === null
                                    ? '—'
                                    : name.endsWith(' count')
                                      ? String(value)
                                      : timeLabel(value);

                            return (
                                <tr key={name} className="border-t">
                                    <th className="p-2 text-left font-medium">
                                        {name}
                                    </th>
                                    <td className="p-2">{format(current)}</td>
                                    <td className="p-2">{format(baseline)}</td>
                                    <td
                                        className={
                                            'p-2 ' +
                                            (!delta
                                                ? 'text-muted-foreground'
                                                : delta > 0
                                                  ? 'text-rose-600 dark:text-rose-400'
                                                  : 'text-emerald-600 dark:text-emerald-400')
                                        }
                                    >
                                        {delta === null
                                            ? '—'
                                            : (delta > 0
                                                  ? '+'
                                                  : delta < 0
                                                    ? '−'
                                                    : '') +
                                              format(Math.abs(delta))}
                                    </td>
                                </tr>
                            );
                        })}
                    </tbody>
                </table>
            </div>
            <p className="text-muted-foreground">
                Times cover captured activity only. Stages include their child
                operations.
            </p>
        </div>
    );
}

// Keep comparison data alive while the chart moves into the full-screen dialog.
export function useRequestComparison(stats: TimelineStats) {
    const [compare, toggle] = useState(false);
    const [revision, retry] = useState(0);
    const url = useTimelineUrl() + '/requests';
    const [input, change] = useState('');
    const [id, choose] = useState('');
    const [list, setList] = useState<TimelineRecord[]>();
    const [selected, set] = useState<TimelineRecord>();
    const [error, fail] = useState('');
    const current = String(stats.request?.recordId);
    useEffect(() => {
        if (!compare || (id ? selected : list)) {
            return;
        }

        const control = new AbortController();
        timelineRead<TimelineRecord[]>(
            url + (id ? '?id=' + id : ''),
            control.signal,
        )
            .then((data) => {
                if (control.signal.aborted) {
                    return;
                }

                if (id) {
                    set(data[0]);
                } else {
                    setList(data.filter((item) => String(item.id) !== current));
                }
            })
            .catch(() => {
                if (!control.signal.aborted) {
                    fail(
                        id
                            ? 'Request unavailable in this project.'
                            : 'Could not load recent requests.',
                    );
                }
            });

        return () => control.abort();
    }, [url, id, current, compare, list, selected, revision]);
    function pick(value: string) {
        change(value);
        set(undefined);
        fail('');
        choose(value);
        retry((n) => n + 1);
    }
    const { rows, state } = useTimelinePages<TimelineRecord>(
        [],
        compare ? selected?.trace_id : undefined,
        String(selected?.id ?? 0),
        false,
        true,
    );
    const baseline = useMemo(
        () =>
            compare && selected && state.status === 'done'
                ? timelineStats(
                      buildTimeline(
                          [selected, ...rows],
                          localEvents(selected, rows),
                      ),
                      true,
                  )
                : null,
        [selected, compare, rows, state.status],
    );

    return {
        compare,
        toggle,
        baseline,
        state,
        input,
        change,
        id,
        selected,
        list,
        current,
        error,
        pick,
    };
}
type Comparison = ReturnType<typeof useRequestComparison>;

function Compare({
    stats,
    ready,
    comparison,
}: {
    stats: TimelineStats;
    ready: boolean;
    comparison: Comparison;
}) {
    const {
        toggle,
        baseline,
        state,
        input,
        change,
        id,
        selected,
        list,
        current,
        error,
        pick,
    } = comparison;
    const choices = list
        ?.map((item) => buildTimeline([item]).roots[0])
        .sort(
            (a, b) =>
                Number(b.label === stats.request?.label) -
                    Number(a.label === stats.request?.label) ||
                (a.duration ?? Infinity) - (b.duration ?? Infinity),
        );

    return (
        <div className="mx-4 mb-4 min-w-0 space-y-3 rounded-2xl border bg-muted/15 p-3 sm:mx-6">
            <div className="flex items-center justify-between gap-2">
                <strong>Compare requests · Current #{current}</strong>
                <Button
                    variant="ghost"
                    size="icon-xs"
                    aria-label="Close comparison"
                    onClick={() => toggle(false)}
                >
                    <X />
                </Button>
            </div>
            <form
                className="flex flex-wrap gap-2"
                onSubmit={(e) => {
                    e.preventDefault();
                    pick(input);
                }}
            >
                <select
                    className="h-8 min-w-0 flex-[1_1_16rem] rounded-lg border bg-card px-2"
                    aria-label="Recent requests"
                    value={
                        choices?.some((item) => String(item.recordId) === id)
                            ? id
                            : ''
                    }
                    onChange={(e) => pick(e.target.value)}
                >
                    <option value="">
                        {!choices
                            ? 'Recent requests'
                            : choices.length
                              ? 'Recent requests · Same endpoint first'
                              : 'No other recent requests'}
                    </option>
                    {choices?.map((item) => (
                        <option key={item.recordId} value={item.recordId}>
                            #{item.recordId} · {timeLabel(item.duration)} ·{' '}
                            {item.label} {item.status}
                        </option>
                    ))}
                </select>
                <input
                    className="h-8 w-28 rounded-lg border px-2"
                    aria-label="Baseline request ID"
                    placeholder="Request ID"
                    inputMode="numeric"
                    pattern="[1-9][0-9]{0,18}"
                    required
                    value={input}
                    onChange={(e) => change(e.target.value)}
                />
                <Button
                    size="sm"
                    disabled={
                        input === current || !input || (id === input && !error)
                    }
                >
                    Compare
                </Button>
            </form>
            {error ? (
                <p role="alert">{error}</p>
            ) : id && !selected ? (
                <p>Loading request…</p>
            ) : selected && state.status !== 'done' ? (
                <PageProgress page={state} />
            ) : baseline && ready ? (
                <Difference current={stats} stats={baseline} />
            ) : !ready ? (
                <p>Waiting for the current trace to finish loading.</p>
            ) : null}
        </div>
    );
}

const colors = [
    'bg-blue-500',
    'bg-amber-500',
    'bg-violet-500',
    'bg-cyan-500',
    'bg-pink-500',
    'bg-muted-foreground/30',
];
export type Mode = 'path' | 'repeats' | '';
export function TimelineAnalysis({
    stats,
    mode,
    select,
    comparison,
    page,
}: {
    stats: TimelineStats;
    mode: Mode;
    comparison: Comparison;
    select: (mode: Mode) => void;
    page: PageStatus;
}) {
    const { compare, toggle } = comparison;
    const { path, groups, parts, total, measured } = stats;
    const top = path.largest;
    const pct = (us: number) => (total ? (us / total) * 100 : 0);

    return (
        <>
            <PageProgress page={page} />
            {measured && (
                <div className="space-y-2 px-4 pb-3 sm:px-6">
                    <div className="flex items-center justify-between gap-2">
                        <span className="font-medium">Time breakdown</span>
                        <span className="text-muted-foreground">
                            {stats.request ? 'Request' : 'Trace'} ·{' '}
                            {timeLabel(total)}
                        </span>
                    </div>
                    <div className="flex h-1.5 overflow-hidden rounded-full">
                        {parts.map(({ name, us }, i) => (
                            <div
                                key={name}
                                className={colors[i]}
                                style={{ width: pct(us) + '%' }}
                            />
                        ))}
                    </div>
                    <div className="flex flex-wrap gap-x-4 gap-y-1.5 text-[11px] tabular-nums">
                        {parts.map(
                            ({ name, us, count, known }, i) =>
                                !!(us || count) && (
                                    <span
                                        key={name}
                                        className="inline-flex items-center gap-1.5"
                                    >
                                        <span
                                            className={
                                                'size-2 rounded-full ' +
                                                colors[i]
                                            }
                                        />
                                        {name}{' '}
                                        {known && (
                                            <strong>
                                                {+pct(us).toFixed(1)}%
                                            </strong>
                                        )}
                                        <span className="text-muted-foreground">
                                            {known
                                                ? timeLabel(us)
                                                : 'No timing'}
                                        </span>
                                    </span>
                                ),
                        )}
                    </div>
                </div>
            )}
            <div className="flex flex-wrap items-center gap-2 px-4 pb-3 sm:px-6">
                {top && (
                    <Button
                        size="sm"
                        variant={mode === 'path' ? 'secondary' : 'outline'}
                        className="max-w-full shrink text-xs"
                        aria-pressed={mode === 'path'}
                        onClick={() => select(mode === 'path' ? '' : 'path')}
                    >
                        <Flame className="text-orange-500" />
                        Slowest path · {timeLabel(path.time)}
                    </Button>
                )}
                {groups > 0 && (
                    <Button
                        size="sm"
                        variant={mode === 'repeats' ? 'secondary' : 'outline'}
                        className="text-xs"
                        aria-pressed={mode === 'repeats'}
                        onClick={() =>
                            select(mode === 'repeats' ? '' : 'repeats')
                        }
                    >
                        <Repeat2 className="text-amber-500" />
                        Possible N+1 · {groups}{' '}
                        {groups === 1 ? 'group' : 'groups'}
                    </Button>
                )}
                {stats.request?.recordId != null && (
                    <Button
                        size="sm"
                        variant="ghost"
                        className="ml-auto text-xs"
                        aria-expanded={compare}
                        onClick={() => toggle(!compare)}
                    >
                        <ArrowRightLeft />
                        Compare requests
                    </Button>
                )}
            </div>
            {mode && (
                <p className="px-5 pb-3 text-muted-foreground">
                    {mode === 'path'
                        ? 'Estimated longest sequence of non-overlapping timed operations. The flame marks the largest contributor. Timing alone cannot prove blocking.'
                        : 'At least five matching SELECTs in one execution, grouped by source when available. Check for loops and missing eager loading.'}
                </p>
            )}
            {compare && (
                <Compare
                    stats={stats}
                    ready={page.status === 'done'}
                    comparison={comparison}
                />
            )}
        </>
    );
}
