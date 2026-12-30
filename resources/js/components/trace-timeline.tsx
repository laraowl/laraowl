import {
    ChartGantt,
    Flame,
    Maximize,
    Minimize,
    ChevronDown,
    ChevronRight,
    ChevronsDownUp,
    ChevronsUpDown,
    Focus,
    Minus,
    Plus,
    RotateCcw,
    Search,
    X,
} from 'lucide-react';
import { useCallback, useRef, useState, useMemo, useLayoutEffect } from 'react';
import {
    TimelineAnalysis,
    useRequestComparison,
} from '@/components/timeline-analysis';
import type { Mode } from '@/components/timeline-analysis';
import { Button } from '@/components/ui/button';
import { Dialog, DialogTitle, DialogContent } from '@/components/ui/dialog';
import { displayTime, useDisplayZone } from '@/lib/display-time';
import { exactTimeLabel } from '@/lib/elapsed-time';
import type { PageStatus } from '@/lib/timeline-pages';
import {
    barPosition,
    buildTimeline,
    fitWindow,
    timeLabel,
    visibleRows,
    timelineStats,
    virtualRange,
    rowHeight,
} from '@/lib/trace-timeline';
import type { TimelineRecord, TimelineRow } from '@/lib/trace-timeline';

function tone(row: TimelineRow) {
    if (row.kind === 'exception' || (row.status ?? 0) >= 500) {
        return 'text-rose-600 dark:text-rose-400';
    }

    switch (row.kind) {
        case 'request':
            return 'text-emerald-600 dark:text-emerald-400';
        case 'query':
            return 'text-blue-600 dark:text-blue-400';
        case 'cache':
        case 'cache-event':
            return 'text-amber-600 dark:text-amber-400';
        case 'outgoing-request':
        case 'span':
            return 'text-violet-600 dark:text-violet-400';
        case 'stage':
            return 'text-muted-foreground';
        default:
            return 'text-cyan-700 dark:text-cyan-400';
    }
}

const title = (row: TimelineRow) =>
    row.kind === 'stage' ? row.label : row.kind.replaceAll('-', ' ');
const grid = 'grid grid-cols-[clamp(7.5rem,30%,19rem)_minmax(0,1fr)]';
type View = ReturnType<typeof fitWindow>;

function Inspector({
    row,
    origin,
    focus,
    close,
}: {
    row: TimelineRow;
    origin: number | null;
    focus: () => void;
    close: () => void;
}) {
    const zone = useDisplayZone();
    const [exact, showExact] = useState(false);
    const format = exact ? exactTimeLabel : timeLabel;
    const end =
        row.start !== null && row.duration !== null
            ? row.start + row.duration
            : null;

    return (
        <div
            className="space-y-2 border-t bg-muted/25 px-4 py-3"
            aria-live="polite"
        >
            <div className="flex flex-wrap items-center gap-2">
                <strong className={'mr-auto uppercase ' + tone(row)}>
                    {title(row)} {row.status || ''}
                </strong>
                {(row.start !== null || row.duration !== null) && (
                    <Button
                        variant={exact ? 'secondary' : 'ghost'}
                        size="xs"
                        aria-pressed={exact}
                        onClick={() => showExact(!exact)}
                        title="Show precise values in microseconds"
                    >
                        Exact µs
                    </Button>
                )}
                {row.start !== null && (
                    <Button size="xs" variant="outline" onClick={focus}>
                        <Focus /> Focus
                    </Button>
                )}
                <Button
                    size="icon-xs"
                    variant="ghost"
                    aria-label="Close event details"
                    onClick={close}
                >
                    <X />
                </Button>
            </div>
            {row.kind !== 'stage' && row.label && (
                <pre className="max-h-28 overflow-auto break-all whitespace-pre-wrap">
                    {row.label}
                </pre>
            )}
            <dl className="flex flex-wrap gap-x-5 gap-y-1 text-muted-foreground">
                {[
                    [
                        'Start',
                        row.start === null
                            ? 'Not captured'
                            : '+' + format(row.start),
                    ],
                    [
                        'Duration',
                        row.duration === null
                            ? 'Not captured'
                            : format(row.duration),
                    ],
                    ['End', end === null ? '' : '+' + format(end)],
                    [
                        'Time',
                        origin !== null && row.start !== null
                            ? displayTime((origin + row.start) / 1000, zone) +
                              ' ' +
                              zone
                            : '',
                    ],
                    ['Service', row.service],
                    ['Source', row.source],
                    ['Stage', row.phase],
                    ['Span', row.span],
                    ['Parent', row.parentSpan],
                    ['Execution', row.execution],
                ].map(
                    ([key, value]) =>
                        value && (
                            <div className="flex min-w-0 gap-1.5" key={key}>
                                <dt>{key}</dt>
                                <dd className="font-mono break-all text-foreground">
                                    {value}
                                </dd>
                            </div>
                        ),
                )}
            </dl>
        </div>
    );
}

// The ruler owns the cursor so moving the pointer doesn't rerender every event.
function Ruler({
    view,
    select,
    pinned,
    pin,
}: {
    view: View;
    select: (left: number, size: number) => void;
    pinned: number | null;
    pin: (at: number | null) => void;
}) {
    const [drag, setDrag] = useState<number | null>(null);
    const [hover, setHover] = useState<number | null>(null);
    const cursor = drag !== null ? hover : (pinned ?? hover);
    const position = (at: number) => ((at - view.start) / view.size) * 100;
    const atX = (el: HTMLElement, x: number) => {
        const rect = el.getBoundingClientRect();

        return (
            view.start +
            view.size * Math.max(0, Math.min(1, (x - rect.left) / rect.width))
        );
    };

    return (
        <div
            className="@container sticky top-0 z-20 h-10 cursor-crosshair touch-pan-y bg-card font-mono text-[10px] tabular-nums select-none"
            role="slider"
            tabIndex={0}
            aria-label="Timeline cursor"
            aria-valuemin={view.start}
            aria-valuemax={view.start + view.size}
            aria-valuenow={pinned ?? view.start}
            aria-valuetext={timeLabel(pinned ?? view.start, view.size)}
            onKeyDown={(e) => {
                const step = view.size / (e.shiftKey ? 10 : 100);
                const at = pinned ?? view.start;

                if (e.key === 'ArrowLeft' || e.key === 'ArrowDown') {
                    pin(Math.max(view.start, at - step));
                } else if (e.key === 'ArrowRight' || e.key === 'ArrowUp') {
                    pin(Math.min(view.start + view.size, at + step));
                } else if (e.key === 'Home') {
                    pin(view.start);
                } else if (e.key === 'End') {
                    pin(view.start + view.size);
                } else if (e.key === 'Escape') {
                    pin(null);
                } else {
                    return;
                }

                e.preventDefault();
            }}
            title="Click to pin a time or drag to zoom"
            onPointerDown={(e) => {
                if (e.button !== 0) {
                    return;
                }

                e.currentTarget.setPointerCapture(e.pointerId);
                const at = atX(e.currentTarget, e.clientX);
                setDrag(at);
                setHover(at);
            }}
            onPointerMove={(e) => setHover(atX(e.currentTarget, e.clientX))}
            onPointerLeave={() => setHover(null)}
            onPointerCancel={() => {
                setDrag(null);
                setHover(null);
            }}
            onPointerUp={(e) => {
                if (drag === null) {
                    return;
                }

                const at = atX(e.currentTarget, e.clientX);

                if (Math.abs(at - drag) > view.size * 0.015) {
                    select(Math.min(at, drag), Math.abs(at - drag));
                    pin(null);
                } else {
                    pin(
                        pinned !== null &&
                            Math.abs(at - pinned) < view.size * 0.015
                            ? null
                            : at,
                    );
                }

                setDrag(null);
                setHover(null);
            }}
        >
            {[0, 1, 2, 3, 4].map((i) => (
                <span
                    key={i}
                    className={
                        'absolute top-3 whitespace-nowrap text-muted-foreground ' +
                        (i === 0
                            ? 'pl-1.5'
                            : i === 4
                              ? '-translate-x-full pr-1.5'
                              : i === 2
                                ? 'hidden -translate-x-1/2 @[20rem]:inline'
                                : 'hidden -translate-x-1/2 @[34rem]:inline')
                    }
                    style={{ left: i * 25 + '%' }}
                >
                    {timeLabel(view.start + (view.size * i) / 4, view.size)}
                </span>
            ))}
            {drag !== null && hover !== null && (
                <div
                    className="pointer-events-none absolute top-0 h-screen bg-blue-500/15"
                    style={{
                        left: position(Math.min(hover, drag)) + '%',
                        width:
                            position(Math.max(drag, hover)) -
                            position(Math.min(drag, hover)) +
                            '%',
                    }}
                />
            )}
            {cursor !== null &&
                position(cursor) >= 0 &&
                position(cursor) <= 100 && (
                    <div
                        className="pointer-events-none absolute top-1 h-screen w-px bg-blue-500"
                        style={{ left: position(cursor) + '%' }}
                    >
                        <span
                            className={
                                'absolute top-0 rounded-md bg-blue-600 px-2 py-1.5 text-xs whitespace-nowrap text-white ' +
                                (position(cursor) > 50 ? 'right-0' : 'left-0')
                            }
                        >
                            {timeLabel(cursor, view.size)}
                        </span>
                    </div>
                )}
        </div>
    );
}

export function TraceTimeline({
    records,
    local,
    highlight,
    page,
}: {
    records: TimelineRecord[];
    local?: TimelineRecord[];
    highlight?: number;
    page: PageStatus;
}) {
    const tree = useMemo(() => buildTimeline(records, local), [records, local]);
    const { roots, all, total, origin } = tree;
    const stats = useMemo(
        () => timelineStats(tree, local !== undefined),
        [tree, local],
    );
    const comparison = useRequestComparison(stats);
    const [mode, setMode] = useState<Mode>('');
    const [full, fullscreen] = useState(false);
    const scroller = useRef<HTMLDivElement>(null);
    const [position, scroll] = useState({ top: 0, height: 700 });
    const offset = useRef(0);
    const observe = useCallback((el: HTMLDivElement | null) => {
        scroller.current = el;

        if (!el) {
            return;
        }

        el.scrollTop = offset.current;
        const observer = new ResizeObserver(() =>
            scroll((old) =>
                old.height === el.clientHeight
                    ? old
                    : { ...old, height: el.clientHeight },
            ),
        );
        observer.observe(el);

        return () => observer.disconnect();
    }, []);
    const extent = Math.max(1, total);
    const [windowRange, setRange] = useState<View | null>(null);
    const view = windowRange
        ? fitWindow(extent, windowRange.start, windowRange.size)
        : { start: 0, size: extent };
    const [pinned, pin] = useState<number | null>(null);
    const [folded, fold] = useState(new Set<string>());
    const [search, find] = useState('');
    const [kind, filter] = useState('');
    const [selected, inspect] = useState<string | undefined>(() =>
        highlight == null
            ? undefined
            : all.find((r) => String(r.recordId) === String(highlight))?.id,
    );
    const selectedRow =
        selected === undefined
            ? undefined
            : all.find((row) => row.id === selected);
    const visible = useMemo(
        () =>
            visibleRows(
                roots,
                folded,
                search,
                kind,
                mode === 'path'
                    ? stats.path.ids
                    : mode === 'repeats'
                      ? new Set(stats.repeats.keys())
                      : undefined,
            ),
        [roots, folded, search, kind, mode, stats],
    );
    const { first, end } = virtualRange(
        visible.length,
        position.top,
        position.height,
    );
    useLayoutEffect(() => {
        if (scroller.current) {
            scroller.current.scrollTop = 0;
        }
    }, [mode, kind, search]);
    const filtered = Boolean(search.trim() || kind || mode);
    const branches = useMemo(() => all.filter((r) => r.children.length), [all]);
    const track = useRef<HTMLDivElement>(null);
    const pointer = useRef<HTMLDivElement>(null);

    function zoom(factor: number) {
        const anchor = pinned ?? view.start + view.size / 2;
        setRange(
            fitWindow(
                extent,
                anchor - (anchor - view.start) * factor,
                view.size * factor,
            ),
        );
    }
    function fit() {
        setRange(null);
        pin(null);
    }
    function focus(row: TimelineRow) {
        if (row.start === null) {
            return;
        }

        const size = Math.max(1, (row.duration || extent / 100) * 1.25);
        setRange(
            fitWindow(
                extent,
                row.start + ((row.duration ?? 0) - size) / 2,
                size,
            ),
        );
        pin(row.start);
    }

    const content = (
        <section
            aria-label="Timeline"
            className={
                'min-w-0 text-xs ' +
                (full ? 'flex h-dvh flex-col overflow-y-auto bg-card' : '')
            }
        >
            <div className="flex flex-wrap items-center gap-x-3 gap-y-2 px-4 py-4 sm:px-6">
                <h3 className="flex items-center gap-2 text-base font-semibold">
                    <ChartGantt className="size-4 text-muted-foreground" />
                    Timeline
                </h3>
                <span className="mr-auto text-muted-foreground">
                    {records.length}{' '}
                    {records.length === 1 ? 'record' : 'records'}
                    {total > 0 && (
                        <>
                            {' '}
                            ·{' '}
                            <span className="font-mono">
                                {timeLabel(total)}
                            </span>
                        </>
                    )}
                </span>
                <div className="flex items-center gap-1 rounded-full border p-0.5">
                    <Button
                        size="icon-sm"
                        variant="ghost"
                        disabled={view.size >= extent}
                        aria-label="Zoom out"
                        title="Zoom out"
                        onClick={() => zoom(2)}
                    >
                        <Minus />
                    </Button>
                    <span className="min-w-9 text-center font-mono text-[11px]">
                        {+(extent / view.size).toFixed(1)}×
                    </span>
                    <Button
                        size="icon-sm"
                        variant="ghost"
                        disabled={view.size <= 1}
                        aria-label="Zoom in"
                        title="Zoom in"
                        onClick={() => zoom(0.5)}
                    >
                        <Plus />
                    </Button>
                    <Button
                        size="sm"
                        variant="ghost"
                        onClick={fit}
                        title="Reset zoom and cursor"
                    >
                        <RotateCcw /> Fit
                    </Button>
                    <Button
                        variant="ghost"
                        size="icon-sm"
                        aria-label={full ? 'Exit fullscreen' : 'Fullscreen'}
                        title={full ? 'Exit fullscreen (Esc)' : 'Fullscreen'}
                        onClick={() => fullscreen(!full)}
                    >
                        {full ? <Minimize /> : <Maximize />}
                    </Button>
                </div>
            </div>
            <TimelineAnalysis
                page={page}
                stats={stats}
                comparison={comparison}
                mode={mode}
                select={(next) => {
                    setMode(next);
                    filter('');
                    find('');
                    fit();
                    inspect(undefined);
                }}
            />
            <div className="flex flex-wrap items-center gap-2 px-4 pb-4 sm:px-6">
                <label className="flex h-9 min-w-0 flex-[1_1_11rem] items-center gap-2 rounded-full border px-3 focus-within:ring-1">
                    <Search className="size-3.5 shrink-0 text-muted-foreground" />
                    <input
                        type="search"
                        aria-label="Search timeline"
                        placeholder="Search events, SQL, services…"
                        value={search}
                        onChange={(e) => find(e.target.value)}
                        className="min-w-0 flex-1 bg-transparent outline-none"
                    />
                </label>
                <select
                    aria-label="Filter event type"
                    className="h-9 max-w-44 min-w-0 rounded-full border bg-card px-3"
                    value={kind}
                    onChange={(e) => filter(e.target.value)}
                >
                    <option value="">All types</option>
                    {[...new Set(all.map((r) => r.kind))].sort().map((t) => (
                        <option value={t} key={t}>
                            {t.replaceAll('-', ' ')}
                        </option>
                    ))}
                </select>
                {!!branches.length && !filtered && (
                    <Button
                        size="sm"
                        variant="ghost"
                        onClick={() =>
                            fold(
                                new Set(
                                    folded.size
                                        ? []
                                        : branches.map((r) => r.id),
                                ),
                            )
                        }
                    >
                        {folded.size ? (
                            <>
                                <ChevronsUpDown /> Expand all
                            </>
                        ) : (
                            <>
                                <ChevronsDownUp /> Collapse all
                            </>
                        )}
                    </Button>
                )}
                {filtered && (
                    <Button
                        variant="ghost"
                        size="sm"
                        onClick={() => {
                            setMode('');
                            filter('');
                            find('');
                        }}
                    >
                        <X /> Clear
                    </Button>
                )}
            </div>
            {view.size < extent && (
                <label className="mx-5 mb-3 flex items-center gap-3 font-mono text-[11px] text-muted-foreground">
                    {timeLabel(view.start, view.size)}
                    <input
                        aria-label="Pan timeline"
                        type="range"
                        className="h-5 min-w-0 flex-1 cursor-ew-resize accent-blue-500"
                        min={0}
                        max={extent - view.size}
                        step="any"
                        value={view.start}
                        onChange={(e) => {
                            pin(null);
                            setRange({
                                ...view,
                                start: Number(e.target.value),
                            });
                        }}
                    />
                    {timeLabel(view.start + view.size, view.size)}
                </label>
            )}
            <div
                ref={observe}
                tabIndex={0}
                aria-label="Timeline events"
                onScroll={(e) => {
                    const top = e.currentTarget.scrollTop;
                    offset.current = top;
                    scroll((old) => ({ ...old, top }));
                }}
                className={
                    'relative overflow-x-hidden overflow-y-auto border-t [overflow-anchor:none] ' +
                    (full ? 'min-h-64 flex-1' : 'max-h-[min(62vh,42rem)]')
                }
                onPointerMove={(e) => {
                    const marker = pointer.current;
                    const ruler = track.current;

                    if (
                        !ruler ||
                        !marker ||
                        pinned !== null ||
                        e.pointerType === 'touch'
                    ) {
                        return;
                    }

                    const rect = ruler.getBoundingClientRect();
                    const fraction = (e.clientX - rect.left) / rect.width;
                    marker.hidden =
                        fraction < 0 ||
                        fraction > 1 ||
                        e.clientY <= rect.bottom;

                    if (marker.hidden) {
                        return;
                    }

                    marker.style.left = fraction * 100 + '%';
                    const label = marker.firstElementChild as HTMLElement;
                    label.style.transform =
                        fraction > 0.5 ? 'translateX(-100%)' : '';
                    label.textContent = timeLabel(
                        view.start + fraction * view.size,
                        view.size,
                    );
                }}
                onPointerLeave={() => {
                    if (pointer.current) {
                        pointer.current.hidden = true;
                    }
                }}
            >
                <div className="overflow-clip">
                    <div
                        className={grid + ' sticky top-0 z-20 border-b bg-card'}
                    >
                        <div className="flex items-center border-r px-3 font-medium text-muted-foreground">
                            Events · {visible.length}
                        </div>
                        <div className="relative" ref={track}>
                            {total > 0 && (
                                <Ruler
                                    view={view}
                                    pinned={pinned}
                                    pin={pin}
                                    select={(start, size) =>
                                        setRange(fitWindow(extent, start, size))
                                    }
                                />
                            )}
                            {total === 0 && (
                                <div className="p-3 text-muted-foreground">
                                    No time range
                                </div>
                            )}
                            {pinned === null && total > 0 && (
                                <div
                                    hidden
                                    ref={pointer}
                                    className="pointer-events-none absolute top-1 z-30 h-screen w-px bg-blue-500"
                                >
                                    <span className="absolute rounded-md bg-blue-600 px-2 py-1.5 font-mono whitespace-nowrap text-white" />
                                </div>
                            )}
                        </div>
                    </div>
                    {!visible.length && (
                        <p className="p-6 text-center text-muted-foreground">
                            No matching events. Clear filters to see the full
                            trace.
                        </p>
                    )}
                    <div aria-hidden style={{ height: first * rowHeight }} />
                    {visible.slice(first, end).map(({ row, depth }) => {
                        const repeated = stats.repeats.get(row.id);
                        const hot = stats.path.largest?.row === row;
                        const onPath =
                            mode === 'path' && stats.path.ids.has(row.id);
                        const bar = barPosition(row, view.start, view.size);
                        const color = tone(row);
                        const active = selected === row.id;
                        const duration = timeLabel(row.duration);
                        const name = title(row);
                        const summary = [
                            name,
                            hot ? 'Largest contributor' : '',
                            repeated ? 'Possible N+1 ×' + repeated : '',
                            row.kind === 'stage' ? '' : row.label,
                            row.service,
                            duration,
                        ]
                            .filter(Boolean)
                            .join(' · ');
                        const toggle = () =>
                            inspect(active ? undefined : row.id);

                        return (
                            <div
                                key={row.id}
                                style={{ height: rowHeight }}
                                className={
                                    grid +
                                    ' group border-b border-border/50' +
                                    (active
                                        ? 'bg-blue-500/10'
                                        : onPath
                                          ? 'bg-orange-500/5 hover:bg-orange-500/10'
                                          : 'hover:bg-muted/40')
                                }
                            >
                                <div
                                    className="flex min-w-0 items-center border-r pr-2"
                                    style={{
                                        paddingLeft:
                                            'min(' +
                                            Math.min(depth, 5) * 14 +
                                            'px, 18%)',
                                    }}
                                >
                                    {row.children.length > 0 && !filtered ? (
                                        <Button
                                            size="icon-xs"
                                            variant="ghost"
                                            aria-expanded={!folded.has(row.id)}
                                            aria-label={
                                                (folded.has(row.id)
                                                    ? 'Expand '
                                                    : 'Collapse ') + name
                                            }
                                            onClick={() => {
                                                const next = new Set(folded);

                                                if (!next.delete(row.id)) {
                                                    next.add(row.id);
                                                }

                                                fold(next);
                                            }}
                                        >
                                            {folded.has(row.id) ? (
                                                <ChevronRight />
                                            ) : (
                                                <ChevronDown />
                                            )}
                                        </Button>
                                    ) : (
                                        <span
                                            className={
                                                'mx-2.5 size-1.5 shrink-0 rounded-full bg-current ' +
                                                color
                                            }
                                        />
                                    )}
                                    <button
                                        type="button"
                                        title={summary}
                                        className="min-w-0 flex-1 cursor-pointer py-1.5 text-left focus-visible:outline-blue-500"
                                        aria-pressed={active}
                                        aria-label={summary}
                                        onClick={toggle}
                                    >
                                        <span className="block truncate text-xs font-semibold tracking-wide uppercase">
                                            {hot && (
                                                <Flame
                                                    className="mr-1 inline size-3.5 text-orange-500"
                                                    aria-label="Largest contributor"
                                                />
                                            )}
                                            {name}
                                            {repeated && (
                                                <span className="ml-1 rounded bg-amber-500/15 px-1 text-[10px] text-amber-700 dark:text-amber-300">
                                                    N+1 ×{repeated}
                                                </span>
                                            )}
                                        </span>
                                        <span className="block truncate font-mono text-[11px] text-muted-foreground">
                                            {duration}
                                            {row.kind !== 'stage' &&
                                                (row.label || row.service) &&
                                                ' · ' +
                                                    (row.label || row.service)}
                                        </span>
                                    </button>
                                </div>
                                <button
                                    type="button"
                                    tabIndex={-1}
                                    title={summary}
                                    aria-label={'Inspect ' + summary}
                                    aria-pressed={active}
                                    className="relative min-w-0 cursor-pointer overflow-hidden text-left font-mono text-xs whitespace-nowrap"
                                    onClick={toggle}
                                >
                                    <span className="absolute inset-0 bg-[linear-gradient(to_right,var(--border)_1px,transparent_1px)] bg-size-[25%_100%] opacity-50" />
                                    {bar ? (
                                        <>
                                            <span
                                                className={
                                                    'absolute inset-y-2 min-w-[3px] rounded-md border border-current/35 bg-current/10 group-hover:bg-current/20 ' +
                                                    color
                                                }
                                                style={{
                                                    left:
                                                        'min(' +
                                                        bar.left +
                                                        '%, calc(100% - 3px))',
                                                    width: bar.width + '%',
                                                }}
                                            >
                                                <span className="absolute inset-y-0 left-0 w-0.5 rounded-full bg-current" />
                                            </span>
                                            <span
                                                className={
                                                    'absolute top-1/2 max-w-full -translate-y-1/2 truncate px-2 ' +
                                                    (bar.left > 65 &&
                                                    bar.width < 25
                                                        ? '-translate-x-full'
                                                        : '')
                                                }
                                                style={{
                                                    left: bar.left + '%',
                                                    maxWidth:
                                                        (bar.left > 65 &&
                                                        bar.width < 25
                                                            ? bar.left
                                                            : 100 - bar.left) +
                                                        '%',
                                                }}
                                            >
                                                <span className="font-medium">
                                                    {row.kind === 'stage'
                                                        ? row.label
                                                        : row.kind ===
                                                            'cache-event'
                                                          ? 'Cache'
                                                          : name}
                                                </span>
                                                <span className="ml-2 text-muted-foreground">
                                                    {duration}
                                                </span>
                                                {row.kind !== 'stage' && (
                                                    <span className="ml-3 text-muted-foreground">
                                                        {row.label}
                                                    </span>
                                                )}
                                            </span>
                                        </>
                                    ) : (
                                        <span className="absolute inset-x-3 top-1/2 -translate-y-1/2 truncate text-muted-foreground">
                                            {row.start === null
                                                ? 'No timestamp'
                                                : row.start < view.start
                                                  ? '← Earlier'
                                                  : 'Later →'}{' '}
                                            · {row.label}
                                        </span>
                                    )}
                                </button>
                            </div>
                        );
                    })}
                    <div
                        aria-hidden
                        style={{ height: (visible.length - end) * rowHeight }}
                    />
                </div>
            </div>
            {selectedRow && visible.some(({ row }) => row === selectedRow) && (
                <Inspector
                    row={selectedRow}
                    origin={origin}
                    focus={() => focus(selectedRow)}
                    close={() => inspect(undefined)}
                />
            )}
            <div className="flex flex-wrap items-center justify-between gap-2 border-t px-5 py-3 text-[11px] text-muted-foreground">
                {total > 0 && (
                    <span>
                        Drag on the ruler to zoom. Click or use arrow keys to
                        pin a time. Select an event for details.
                    </span>
                )}
                {pinned !== null && (
                    <button
                        className="cursor-pointer text-blue-600 dark:text-blue-400"
                        onClick={() => pin(null)}
                    >
                        Unpin {timeLabel(pinned, view.size)}
                    </button>
                )}
                {page.status === 'done' && records.length === 1 && (
                    <span>No linked events captured.</span>
                )}
            </div>
        </section>
    );

    if (!full) {
        return content;
    }

    return (
        <Dialog open onOpenChange={fullscreen}>
            <DialogContent
                aria-describedby={undefined}
                showCloseButton={false}
                className="block h-dvh w-screen max-w-none rounded-none border-0 bg-card p-0 sm:max-w-none"
            >
                <DialogTitle className="sr-only">Timeline</DialogTitle>
                {content}
            </DialogContent>
        </Dialog>
    );
}
