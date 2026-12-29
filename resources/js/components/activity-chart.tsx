import { displayTime, useDisplayZone } from '@/lib/display-time';
import { usePage } from '@inertiajs/react';
import { ScanLine, RotateCcw, ZoomIn } from 'lucide-react';
import { useState, useId, useMemo } from 'react';
import {
    Area,
    Bar,
    ComposedChart,
    CartesianGrid,
    ReferenceLine,
    ReferenceArea,
    ResponsiveContainer,
    Tooltip,
    XAxis,
    YAxis,
} from 'recharts';
import {
    activityRange,
    change,
    formatValue,
    metrics,
    pointsFor,
} from './chart-series';
import type { Metric, Datum, Release } from './chart-series';
import { EmptyChart } from './empty-chart';
export { EmptyChart } from './empty-chart';

type Props = {
    rows: Datum[];
    metric: Metric;
    title: string;
    color?: string;
    current?: number;
    small?: boolean;
};
type Context = {
    previous?: Record<string, number | null>;
    baseline?: string;
    releases?: Release[];
};
const controls =
    'inline-flex h-7 cursor-pointer items-center gap-1 rounded-md px-1.5 text-muted-foreground transition-colors hover:bg-muted hover:text-foreground focus-visible:ring-2 focus-visible:ring-ring';
const indexOf = (e: { activeTooltipIndex?: number | string | null }) =>
    e.activeTooltipIndex == null ? -1 : Number(e.activeTooltipIndex);
export function ActivityChart(props: Props) {
    const { props: page, url } = usePage();
    const context = (page.chartContext ?? {}) as Context;

    const rows =
        props.metric === 'users' && Array.isArray(page.hourlyUsers)
            ? page.hourlyUsers
            : props.rows;

    return (
        <Plot
            key={url + props.metric}
            {...props}
            rows={rows}
            context={context}
        />
    );
}
function Plot({
    rows,
    metric,
    title,
    color,
    current,
    small,
    context,
}: Props & { context: Context }) {
    const displayZone = useDisplayZone();
    const id = useId().replaceAll(':', '');
    const [hidden, setHidden] = useState<string[]>([]);
    const [range, setRange] = useState<readonly [number, number] | null>(null);
    const [drag, setDrag] = useState<[number, number] | null>(null);
    const points = useMemo(
        () => pointsFor(rows ?? [], metric, context.releases, displayZone),
        [rows, metric, context.releases, displayZone],
    );
    const active = activityRange(points, metric);
    const lines = metrics[metric].map((s) => ({
        ...s,
        color: color ?? s.color,
    }));
    const visible = lines.filter((s) => !hidden.includes(s.key));
    const area = [
        'duration',
        'rate',
        'users',
        'response',
        'issues',
        'firewall',
        'trend',
        'allowed',
        'denied',
    ].includes(metric);
    const zoom = range && range[1] < points.length ? range : null;
    const data = (zoom ? points.slice(zoom[0], zoom[1] + 1) : points).map(
        (p, x) => ({ ...p, ...p.values, x }),
    );
    const baseline =
        context.previous?.[
            metric === 'exceptions'
                ? 'exceptions'
                : lines.length > 1
                  ? 'total'
                  : lines[0].key
        ];
    const delta = change(current, baseline);
    const unit = (v: number) => formatValue(v, metric);
    const canTrim = active && (active[0] > 0 || active[1] < points.length - 1);
    const direction =
        delta === null
            ? 0
            : ['duration', 'response', 'exceptions', 'occurrences'].includes(
                    metric,
                )
              ? -delta
              : metric === 'rate'
                ? delta
                : 0;
    const showDots =
        data.length <= 2 ||
        data.some(
            (p, i) =>
                p.values[lines[0].key] != null &&
                data[i - 1]?.values[lines[0].key] == null &&
                data[i + 1]?.values[lines[0].key] == null,
        );

    if (!active) {
        return (
            <EmptyChart
                shape={area ? 'area' : 'bars'}
                color={lines[0].color}
                accent={lines[1]?.color}
                title={title}
                size={small ? 'mini' : 'compact'}
            />
        );
    }

    const markerCount = data.filter((p) => p.releases.length).length;

    return (
        <div
            className="flex size-full min-w-0 flex-col gap-1"
            role="group"
            aria-label={lines.map((s) => s.label).join(', ')}
        >
            {!small && (
                <div className="flex flex-wrap items-center gap-x-2 gap-y-1 text-[11px] font-medium tabular-nums">
                    {lines.length > 1 &&
                        lines.map((s) => {
                            const enabled = !hidden.includes(s.key);
                            const total = data.reduce(
                                (sum, p) => sum + (p.values[s.key] ?? 0),
                                0,
                            );

                            return (
                                <button
                                    type="button"
                                    key={s.key}
                                    aria-pressed={enabled}
                                    disabled={enabled && visible.length === 1}
                                    onClick={() =>
                                        setHidden(
                                            enabled
                                                ? [...hidden, s.key]
                                                : hidden.filter(
                                                      (k) => k !== s.key,
                                                  ),
                                        )
                                    }
                                    className={
                                        'inline-flex h-7 items-center gap-1.5 rounded-md px-1 hover:bg-muted focus-visible:ring-2 focus-visible:ring-ring disabled:cursor-default ' +
                                        (enabled
                                            ? 'cursor-pointer'
                                            : 'cursor-pointer line-through opacity-50')
                                    }
                                >
                                    <span
                                        className="size-2 rounded-full"
                                        style={{ background: s.color }}
                                    />
                                    {s.label}
                                    <span className="text-muted-foreground">
                                        {formatValue(total, metric, true)}
                                    </span>
                                </button>
                            );
                        })}
                    {zoom ? (
                        <span className="text-muted-foreground">
                            {data[0].tick} – {data[data.length - 1].tick}
                        </span>
                    ) : delta !== null && baseline != null ? (
                        <span
                            title={
                                'Previous period · ' +
                                context.baseline
                                    ?.split(' – ')
                                    .map((t) =>
                                        displayTime(t, displayZone, 'short'),
                                    )
                                    .join(' – ') +
                                ' ' +
                                displayZone +
                                ' · ' +
                                unit(baseline)
                            }
                            className={
                                'rounded-md px-1.5 py-1 ' +
                                (direction > 0
                                    ? 'bg-emerald-500/10 text-emerald-700 dark:text-emerald-400'
                                    : direction < 0
                                      ? 'bg-red-500/10 text-red-600 dark:text-red-400'
                                      : 'bg-muted text-muted-foreground')
                            }
                        >
                            {delta > 0 ? '+' : ''}
                            {delta}% vs previous
                        </span>
                    ) : null}
                    {markerCount > 0 && (
                        <span
                            className="inline-flex items-center gap-1 text-muted-foreground"
                            title="First recorded occurrence of a release"
                        >
                            <span className="h-3 border-l border-dashed border-violet-400" />
                            Releases
                        </span>
                    )}
                    <div className="ml-auto flex items-center gap-0.5">
                        {zoom ? (
                            <button
                                type="button"
                                className={controls}
                                onClick={() => setRange(null)}
                            >
                                <RotateCcw className="size-3.5" />
                                Reset
                            </button>
                        ) : canTrim ? (
                            <button
                                type="button"
                                className={controls}
                                onClick={() => setRange(active)}
                                title="Trim inactive edges only"
                            >
                                <ScanLine className="size-3.5" />
                                View available data
                            </button>
                        ) : null}
                        {data.length > 2 && (
                            <button
                                type="button"
                                aria-label="Zoom into latest half"
                                title="Zoom into latest half or drag across the chart"
                                className={controls}
                                onClick={() =>
                                    setRange([
                                        (zoom?.[0] ?? 0) +
                                            Math.floor(data.length / 2),
                                        zoom?.[1] ?? points.length - 1,
                                    ])
                                }
                            >
                                <ZoomIn className="size-3.5" />
                            </button>
                        )}
                    </div>
                </div>
            )}
            <div
                className={
                    'min-h-0 w-full flex-1 select-none ' +
                    (small ? '' : 'cursor-crosshair')
                }
                onMouseLeave={() => setDrag(null)}
            >
                <ResponsiveContainer width="100%" height="100%" minWidth={0}>
                    <ComposedChart
                        data={data}
                        margin={
                            small
                                ? { top: 3, bottom: 2, left: 1, right: 1 }
                                : { top: 8, right: 12, bottom: 1, left: 0 }
                        }
                        onMouseDown={(e) => {
                            const x = indexOf(e);

                            if (!small && x >= 0) {
                                setDrag([x, x]);
                            }
                        }}
                        onMouseMove={(e) => {
                            const x = indexOf(e);

                            if (drag && x >= 0 && x !== drag[1]) {
                                setDrag([drag[0], x]);
                            }
                        }}
                        onMouseUp={() => {
                            if (drag && drag[0] !== drag[1]) {
                                const start = zoom?.[0] ?? 0;
                                setRange([
                                    start + Math.min(...drag),
                                    start + Math.max(...drag),
                                ]);
                            }

                            setDrag(null);
                        }}
                    >
                        <defs>
                            {visible.map((s) => (
                                <linearGradient
                                    key={s.key}
                                    id={id + s.key}
                                    x1="0"
                                    y1="0"
                                    x2="0"
                                    y2="1"
                                >
                                    <stop
                                        offset="0%"
                                        stopColor={s.color}
                                        stopOpacity={0.3}
                                    />
                                    <stop
                                        offset="100%"
                                        stopColor={s.color}
                                        stopOpacity={0.015}
                                    />
                                </linearGradient>
                            ))}
                        </defs>
                        {!small && (
                            <CartesianGrid
                                vertical={false}
                                stroke="var(--border)"
                                strokeDasharray="3 4"
                            />
                        )}
                        <XAxis
                            hide={small}
                            dataKey="x"
                            tickFormatter={(x) => data[x]?.tick ?? ''}
                            tick={{
                                fontSize: 10,
                                fill: 'var(--muted-foreground)',
                            }}
                            minTickGap={26}
                            tickLine={false}
                            axisLine={false}
                            height={23}
                            tickMargin={7}
                            interval="preserveStartEnd"
                        />
                        <YAxis
                            hide={small}
                            tickCount={4}
                            width={48}
                            tick={{
                                fontSize: 10,
                                fill: 'var(--muted-foreground)',
                            }}
                            axisLine={false}
                            tickLine={false}
                            allowDecimals={[
                                'duration',
                                'response',
                                'rate',
                            ].includes(metric)}
                            domain={metric === 'rate' ? [0, 100] : [0, 'auto']}
                            tickFormatter={(n) => formatValue(n, metric, true)}
                        />
                        {!drag && (
                            <Tooltip
                                isAnimationActive={false}
                                cursor={
                                    area
                                        ? {
                                              stroke: 'var(--muted-foreground)',
                                              strokeDasharray: '3 3',
                                          }
                                        : {
                                              fill: 'var(--muted-foreground)',
                                              opacity: 0.1,
                                          }
                                }
                                filterNull={false}
                                content={({ active, label }) => {
                                    const p = data[Number(label)];

                                    if (!active || !p) {
                                        return null;
                                    }

                                    const sum = lines.reduce(
                                        (n, s) => n + (p.values[s.key] ?? 0),
                                        0,
                                    );

                                    return (
                                        <div className="max-w-60 rounded-lg border border-border bg-popover/95 px-3 py-2 text-xs text-popover-foreground shadow-lg backdrop-blur-sm">
                                            <p className="mb-1 text-[10px] text-muted-foreground">
                                                {p.label}
                                            </p>
                                            {visible.map((s) => {
                                                const n = p.values[s.key];

                                                return (
                                                    <div
                                                        className="flex items-center gap-2 py-0.5"
                                                        key={s.key}
                                                    >
                                                        <span
                                                            className="size-2 rounded-full"
                                                            style={{
                                                                background:
                                                                    s.color,
                                                            }}
                                                        />
                                                        {s.label}
                                                        <strong className="ml-auto tabular-nums">
                                                            {n === null
                                                                ? 'No sample'
                                                                : unit(n)}
                                                        </strong>
                                                        {lines.length > 1 &&
                                                            n !== null &&
                                                            sum > 0 && (
                                                                <span className="text-muted-foreground">
                                                                    {(
                                                                        (100 *
                                                                            n) /
                                                                        sum
                                                                    ).toFixed(
                                                                        1,
                                                                    )}
                                                                    %
                                                                </span>
                                                            )}
                                                    </div>
                                                );
                                            })}
                                            {lines.length > 1 && (
                                                <div className="mt-1 flex justify-between border-t pt-1">
                                                    All series{' '}
                                                    <strong>{unit(sum)}</strong>
                                                </div>
                                            )}
                                            {p.releases
                                                .slice(0, 3)
                                                .map((r, i) => (
                                                    <p
                                                        className="mt-1 break-words text-violet-500 dark:text-violet-300"
                                                        key={i}
                                                    >
                                                        First seen · {r}
                                                    </p>
                                                ))}
                                            {p.releases.length > 3 && (
                                                <p>
                                                    +{p.releases.length - 3}{' '}
                                                    more releases
                                                </p>
                                            )}
                                        </div>
                                    );
                                }}
                            />
                        )}
                        {visible.map((s) =>
                            area ? (
                                <Area
                                    key={s.key}
                                    type="linear"
                                    dataKey={s.key}
                                    name={s.label}
                                    stroke={s.color}
                                    strokeWidth={small ? 1.5 : 2}
                                    fill={'url(#' + id + s.key + ')'}
                                    fillOpacity={1}
                                    dot={
                                        showDots
                                            ? {
                                                  r: 2.5,
                                                  fill: s.color,
                                                  strokeWidth: 0,
                                              }
                                            : false
                                    }
                                    activeDot={{ r: 4 }}
                                    connectNulls={false}
                                    isAnimationActive={false}
                                />
                            ) : (
                                <Bar
                                    key={s.key}
                                    dataKey={s.key}
                                    name={s.label}
                                    fill={s.color}
                                    stackId="events"
                                    maxBarSize={42}
                                    radius={[2, 2, 0, 0]}
                                    isAnimationActive={false}
                                />
                            ),
                        )}
                        {!small &&
                            data
                                .filter((p) => p.releases.length)
                                .map((p) => (
                                    <ReferenceLine
                                        key={p.x}
                                        x={p.x}
                                        stroke="#a78bfa"
                                        strokeDasharray="4 3"
                                        strokeOpacity={0.8}
                                    />
                                ))}
                        {drag && (
                            <ReferenceArea
                                x1={Math.min(...drag)}
                                x2={Math.max(...drag)}
                                fill="var(--foreground)"
                                fillOpacity={0.12}
                            />
                        )}
                    </ComposedChart>
                </ResponsiveContainer>
            </div>
        </div>
    );
}
