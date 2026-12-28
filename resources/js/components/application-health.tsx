import { Link } from '@inertiajs/react';
import {
    ArrowUpRight,
    CircleAlert,
    CircleCheck,
    CircleHelp,
    HeartPulse,
    ChevronRight,
} from 'lucide-react';
import {
    Popover,
    PopoverTrigger,
    PopoverContent,
} from '@/components/ui/popover';
import { healthSummary } from './monitoring-analysis';
import type { Metrics, HealthInsights } from './monitoring-analysis';

const caption = 'text-[11px] font-medium text-muted-foreground';

export function ApplicationHealth(
    props: Metrics & {
        range: string;
        insights?: HealthInsights | null;
        href: (page: string) => string;
        base: string;
    },
) {
    const { score, signals, weight, delta, items } = healthSummary(
        props,
        props.insights,
    );
    const [label, scoreColor, glow] =
        score === null
            ? [
                  'Collecting data',
                  'text-muted-foreground',
                  'bg-muted-foreground',
              ]
            : score >= 90
              ? ['Excellent', 'text-emerald-500', 'bg-emerald-500']
              : score >= 70
                ? ['Fair', 'text-amber-500', 'bg-amber-500']
                : ['Poor', 'text-red-500', 'bg-red-500'];

    return (
        <div className="@container relative flex flex-1 flex-col justify-center">
            <div
                aria-hidden
                className={
                    'pointer-events-none absolute top-0 right-0 h-24 w-24 translate-x-8 -translate-y-8 rounded-full opacity-20 blur-3xl ' +
                    glow
                }
            />
            <div className="relative flex flex-col gap-5 p-5 @lg:px-8 @lg:py-6">
                <div className="flex flex-wrap items-center justify-between gap-2">
                    <h2 className="flex items-center gap-2 text-xs font-black tracking-widest text-muted-foreground uppercase">
                        <HeartPulse className="size-4" />
                        Application health
                    </h2>
                    <div className="flex items-center gap-2 text-xs text-muted-foreground">
                        {props.range}{' '}
                        <Popover>
                            <PopoverTrigger asChild>
                                <button
                                    type="button"
                                    aria-label="How health is calculated"
                                    className="relative grid size-5 cursor-pointer place-items-center rounded-full text-muted-foreground after:absolute after:-inset-1 hover:text-foreground focus-visible:ring-2 focus-visible:ring-ring"
                                >
                                    <CircleHelp className="size-4" />
                                </button>
                            </PopoverTrigger>
                            <PopoverContent
                                align="start"
                                collisionPadding={12}
                                className="max-h-[70vh] w-[min(21rem,90vw)] space-y-3 overflow-y-auto p-4 text-xs"
                            >
                                <h3 className="font-semibold">
                                    Health score breakdown
                                </h3>
                                {signals.map((s) => (
                                    <div key={s.name} className="space-y-1.5">
                                        <div className="flex justify-between font-medium">
                                            <span>{s.name}</span>
                                            <span>
                                                {Math.round(s.score)}/100
                                            </span>
                                        </div>
                                        <div className="h-1 rounded-full bg-muted">
                                            <div
                                                className={
                                                    'h-full rounded-full ' +
                                                    (s.score >= 90
                                                        ? 'bg-emerald-500'
                                                        : s.score >= 70
                                                          ? 'bg-amber-500'
                                                          : 'bg-red-500')
                                                }
                                                style={{
                                                    width: s.score + '%',
                                                }}
                                            />
                                        </div>
                                        <p className={caption}>
                                            {s.note} ·{' '}
                                            {Math.round(
                                                (s.weight / weight) * 100,
                                            )}
                                            % weight
                                        </p>
                                    </div>
                                ))}
                                <p className="leading-relaxed text-muted-foreground">
                                    Each signal needs 20 samples. Errors,
                                    latency and jobs carry weights of 50%, 35%
                                    and 15%. Missing weights are redistributed.
                                </p>
                                <p className="leading-relaxed text-muted-foreground">
                                    Each 1% failure reduces that signal by 10
                                    points. P95 gets full credit up to 500 ms,
                                    then scales by 500 ms / P95. Availability is
                                    tracked separately.
                                </p>
                            </PopoverContent>
                        </Popover>
                    </div>
                </div>
                <div className="grid min-w-0 items-center gap-4 @lg:grid-cols-[auto_minmax(0,1fr)] @2xl:gap-7">
                    <div className="flex items-center gap-3 @lg:flex-col @lg:gap-1 @2xl:flex-row @2xl:gap-4">
                        <div
                            className={
                                'relative grid size-[76px] shrink-0 place-items-center @4xl:size-[88px] ' +
                                scoreColor
                            }
                            role="img"
                            aria-label={
                                score === null
                                    ? 'Not enough samples'
                                    : 'Health score ' + score + ' out of 100'
                            }
                        >
                            <svg
                                aria-hidden
                                viewBox="0 0 88 88"
                                className="absolute inset-0 size-full -rotate-90"
                                fill="none"
                                strokeWidth="6"
                            >
                                <circle
                                    cx="44"
                                    cy="44"
                                    r="38"
                                    className="stroke-muted"
                                />
                                {score !== null && score > 0 && (
                                    <circle
                                        cx="44"
                                        cy="44"
                                        r="38"
                                        stroke="currentColor"
                                        pathLength="100"
                                        strokeDasharray={score + ' 100'}
                                        strokeLinecap="round"
                                        className="motion-safe:transition-[stroke-dasharray] motion-safe:duration-500"
                                    />
                                )}
                            </svg>
                            <span className="grid justify-items-center">
                                <strong className="text-2xl leading-7 font-semibold tracking-tight text-foreground tabular-nums">
                                    {score ?? '—'}
                                </strong>
                                <span className="text-[10px] text-muted-foreground">
                                    / 100
                                </span>
                            </span>
                        </div>

                        <div>
                            <strong className="text-base tracking-tight">
                                {label}
                            </strong>
                            <p className="text-xs text-muted-foreground">
                                {signals.length} of 3 signals
                            </p>
                        </div>
                    </div>
                    <div className="grid min-w-0 gap-2.5 border-t border-border pt-4 @lg:border-t-0 @lg:border-l @lg:pt-0 @lg:pl-5 @2xl:pl-7">
                        {items.length === 0 && (
                            <p className="text-sm text-muted-foreground">
                                Waiting for enough samples to assess application
                                health.
                            </p>
                        )}
                        {items.map(({ title, note, page, priority }) => (
                            <Link
                                key={title}
                                className="group flex min-w-0 items-center gap-2.5 rounded-md focus-visible:ring-2 focus-visible:ring-ring"
                                href={
                                    page.startsWith('insights')
                                        ? props.base + '/' + page
                                        : props.href(page)
                                }
                            >
                                {priority ? (
                                    <CircleAlert
                                        className={
                                            'size-4 shrink-0 ' +
                                            (priority >= 90
                                                ? 'text-red-500'
                                                : 'text-amber-500')
                                        }
                                    />
                                ) : (
                                    <CircleCheck className="size-4 shrink-0 text-emerald-500" />
                                )}
                                <span className="flex min-w-0 flex-1 flex-wrap items-baseline gap-x-2">
                                    <span className="text-sm font-medium group-hover:underline">
                                        {title}
                                    </span>
                                    <span className="text-xs text-muted-foreground">
                                        {note}
                                    </span>
                                </span>
                                <ChevronRight className="size-3.5 shrink-0 text-muted-foreground group-hover:text-foreground" />
                            </Link>
                        ))}
                    </div>
                </div>
                <div className="flex flex-wrap items-center justify-between gap-2 border-t border-border pt-3 text-xs text-muted-foreground">
                    <span>
                        {delta === null ? (
                            'No comparable baseline'
                        ) : (
                            <>
                                <strong
                                    className={
                                        delta > 0
                                            ? 'text-emerald-500'
                                            : delta < 0
                                              ? 'text-red-500'
                                              : ''
                                    }
                                >
                                    {delta > 0 ? '+' : ''}
                                    {delta}{' '}
                                    {Math.abs(delta) === 1 ? 'pt' : 'pts'}
                                </strong>{' '}
                                vs previous period
                            </>
                        )}
                    </span>
                    <Link
                        className="inline-flex items-center gap-1 font-medium text-foreground hover:underline"
                        href={props.base + '/insights'}
                    >
                        View insights <ArrowUpRight className="size-4" />
                    </Link>
                </div>
            </div>
        </div>
    );
}
