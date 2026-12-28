import { EmptyChart } from '@/components/empty-chart';

import { analyzeRequest, fmt } from './monitoring-analysis';
import type { Event, Fields } from './monitoring-analysis';
export function RequestAnalysis({
    root,
    events,
}: {
    root: Fields;
    events: Event[];
}) {
    const { total, parts, spans, suggestions } = analyzeRequest(root, events);

    if (!total && !suggestions.length) {
        return null;
    }

    return (
        <section className="mt-5 space-y-3 rounded-lg border p-4 text-xs">
            <div className="flex flex-wrap items-center justify-between gap-2">
                <h3 className="text-sm font-semibold">Request analysis</h3>
                {!!total && <span className="font-mono">{fmt(total)}</span>}
            </div>
            {suggestions.map((note) => (
                <p
                    key={note}
                    className="rounded-md bg-amber-500/10 p-3 leading-relaxed text-amber-700 dark:text-amber-300"
                >
                    <strong>Possible cause · </strong>
                    {note}
                </p>
            ))}
            {total && spans.length ? (
                <>
                    <div className="flex flex-wrap gap-x-5 gap-y-2">
                        {parts.map(([label, value]) => (
                            <span key={label}>
                                {label}{' '}
                                <strong>
                                    {Math.round((value / total) * 100)}%
                                </strong>{' '}
                                · {fmt(value)}
                            </span>
                        ))}
                    </div>
                    <details open={spans.length <= 6}>
                        <summary className="cursor-pointer py-1 font-medium">
                            Waterfall · {spans.length} timed events
                        </summary>
                        <div className="max-h-64 divide-y overflow-auto">
                            {spans.map((s) => (
                                <details key={s.index}>
                                    <summary className="grid cursor-pointer grid-cols-[minmax(4rem,1fr)_2fr_auto] items-center gap-2 py-2 hover:bg-muted/40">
                                        <span className="truncate">
                                            {s.type}
                                        </span>
                                        <span className="relative h-2 overflow-hidden rounded bg-muted">
                                            <span
                                                className={
                                                    'absolute inset-y-0 min-w-px rounded ' +
                                                    (s.group === 'Database'
                                                        ? 'bg-amber-500'
                                                        : s.group === 'Cache'
                                                          ? 'bg-emerald-500'
                                                          : s.group ===
                                                              'External HTTP'
                                                            ? 'bg-violet-500'
                                                            : 'bg-blue-500')
                                                }
                                                style={{
                                                    left:
                                                        (s.left / total) * 100 +
                                                        '%',
                                                    width:
                                                        ((s.right - s.left) /
                                                            total) *
                                                            100 +
                                                        '%',
                                                }}
                                            />
                                        </span>
                                        <span className="font-mono">
                                            {fmt(s.duration)}
                                        </span>
                                    </summary>
                                    <p className="pb-2 text-muted-foreground">
                                        {s.group} · Within request {fmt(s.left)}{' '}
                                        – {fmt(s.right)}
                                    </p>
                                </details>
                            ))}
                        </div>
                    </details>
                    <p className="text-muted-foreground">
                        Overlaps count once. Unattributed time includes
                        unmeasured work. {events.length - spans.length} events
                        without usable timing.
                    </p>
                </>
            ) : (
                <div className="h-20">
                    <EmptyChart
                        shape="waterfall"
                        title="No timed child events"
                        color="currentColor"
                        size="compact"
                    />
                </div>
            )}
        </section>
    );
}
