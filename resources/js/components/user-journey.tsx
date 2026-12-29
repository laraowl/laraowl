import { displayTime, useDisplayZone } from '@/lib/display-time';
import { Link } from '@inertiajs/react';

import { journey } from './monitoring-analysis';
import type { Row } from './monitoring-analysis';
export function UserJourney({
    rows,
    href,
}: {
    rows: Row[];
    href: (id: number) => string;
}) {
    const displayZone = useDisplayZone();
    const steps = journey(rows);

    if (!steps.length) {
        return null;
    }

    const failed = steps.filter((s) => s.failed).length;

    return (
        <details className="rounded-lg border bg-card p-4 text-sm">
            <summary className="cursor-pointer font-medium">
                User journey · {steps.length} events{' '}
                <span className="text-xs text-muted-foreground">
                    {' '}
                    · {failed} failures · filtered page, oldest first
                </span>
            </summary>
            <ol className="mt-3 max-h-64 divide-y overflow-auto">
                {steps.map((step, i) => (
                    <li key={step.id}>
                        {i > 0 && step.time - steps[i - 1].time >= 1800000 && (
                            <div className="py-2 text-xs text-muted-foreground">
                                {Math.floor(
                                    (step.time - steps[i - 1].time) / 60000,
                                )}{' '}
                                min gap
                            </div>
                        )}
                        <Link
                            className="flex items-center gap-3 rounded px-1 py-2 text-xs hover:bg-muted/50"
                            href={href(step.id)}
                        >
                            <time className="shrink-0 text-muted-foreground tabular-nums">
                                {displayTime(step.time, displayZone, 'full')}
                            </time>
                            <span className="min-w-0 flex-1 truncate font-mono">
                                {step.name}
                            </span>
                            <span
                                className={
                                    step.failed
                                        ? 'text-red-500'
                                        : 'text-muted-foreground'
                                }
                            >
                                {step.code || (step.failed ? 'Failed' : 'View')}
                            </span>
                        </Link>
                    </li>
                ))}
            </ol>
        </details>
    );
}
