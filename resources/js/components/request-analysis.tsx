import { analyzeRequest, fmt } from './monitoring-analysis';
import type { Event, Fields } from './monitoring-analysis';
export function RequestAnalysis({
    root,
    events,
}: {
    root: Fields;
    events: Event[];
}) {
    const { total, suggestions } = analyzeRequest(root, events);

    if (!suggestions.length) {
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
        </section>
    );
}
