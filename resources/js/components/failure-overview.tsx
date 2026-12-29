import { CircleAlert, ChevronRight } from 'lucide-react';
import type { ReactNode } from 'react';
import { RuntimeBadges } from '@/components/runtime-badges';
import { textField } from '@/lib/telemetry-details';
import type { Payload } from './issue-inspector';

const responses: Record<number, string> = {
    500: 'Internal Server Error',
    501: 'Not Implemented',
    502: 'Bad Gateway',
    503: 'Service Unavailable',
    504: 'Gateway Timeout',
    505: 'HTTP Version Not Supported',
    507: 'Insufficient Storage',
    508: 'Loop Detected',
};
const stages = [
    ['bootstrap', 'Bootstrap', 'bg-violet-500'],
    ['before_middleware', 'Before middleware', 'bg-sky-500'],
    ['action', 'Action', 'bg-emerald-500'],
    ['render', 'Render', 'bg-amber-500'],
    ['after_middleware', 'After middleware', 'bg-sky-500'],
    ['sending', 'Sending', 'bg-indigo-500'],
    ['terminating', 'Terminating', 'bg-slate-500'],
] as const;
const number = (v: unknown) =>
    typeof v === 'number' && Number.isFinite(v) && v >= 0 ? v : undefined;
const milliseconds = (n: number) =>
    (n / 1000).toLocaleString('en', { maximumFractionDigits: 3 }) + ' ms';

function describe(p: Payload) {
    switch (p.t) {
        case 'request': {
            const status = Number(p.status_code);

            return [
                Number.isInteger(status) && status >= 500 && status < 600
                    ? 'HTTP ' + status
                    : 'HTTP',
                responses[status] ?? 'Request failed',
                status === 503
                    ? 'Check maintenance mode, middleware and service availability at the time of this request.'
                    : status === 504 || status === 502
                      ? 'Review gateway logs and upstream response times for this request.'
                      : 'Review middleware, response handling and logs for this request.',
            ];
        }
        case 'command':
            return [
                Number.isInteger(p.exit_code)
                    ? 'Exit ' + String(p.exit_code)
                    : 'Failed',
                'Command failed',
                'Check the command’s exit conditions and console logs for this run.',
            ];
        case 'job-attempt':
            return [
                'Failed',
                'Job attempt',
                'Review the worker logs and retry history for this job.',
            ];
        case 'scheduled-task':
            return [
                'Failed',
                'Scheduled task',
                'Review scheduler logs and task output for this run.',
            ];
        default:
            return [
                'Event',
                'Event overview',
                'Review the recorded event and related trace for more context.',
            ];
    }
}

export function FailureOverview({
    payload: p,
    hasRequest,
    traceException,
    children,
}: {
    payload: Payload;
    hasRequest: boolean;
    traceException: boolean;
    children: ReactNode;
}) {
    const [badge, title, hint] = describe(p);
    const timings =
        p.t === 'request'
            ? stages.flatMap(([key, label, color]) => {
                  const duration = number(p[key]);

                  return duration === undefined
                      ? []
                      : [{ label, color, duration }];
              })
            : [];
    const total = Math.max(
        number(p.duration) ?? 0,
        timings.reduce((n, s) => n + s.duration, 0),
    );
    const duration = number(p.duration);
    const memory = number(p.peak_memory_usage);
    const details = [
        [
            'Route',
            !hasRequest && p.t === 'request'
                ? textField(p.route_path)
                : undefined,
        ],
        ['Attempt', number(p.attempt)],
        ['Queue', textField(p.queue)],
        ['Connection', textField(p.connection)],
        ['Schedule', textField(p.cron)],
        ['Schedule zone', textField(p.timezone)],
        [
            'Duration',
            duration !== undefined && !(hasRequest && p.t === 'request')
                ? milliseconds(duration)
                : undefined,
        ],
        [
            'Peak memory',
            memory !== undefined && !(hasRequest && p.t === 'request')
                ? (memory / 1048576).toFixed(2) + ' MB'
                : undefined,
        ],
        ['Queries', number(p.queries)],
        ['Cache events', number(p.cache_events)],
        ['Outgoing requests', number(p.outgoing_requests)],
        ['Logs', number(p.logs)],
        ['Jobs queued', number(p.jobs_queued)],
    ].filter(([, value]) => value !== undefined && value !== 0);
    const context = [
        ['Service', textField(p.service_name)],
        ['Environment', textField(p.environment)],
        ['Release', textField(p.deploy)],
        ['Branch', textField(p.branch)],
        ['Commit', textField(p.commit_sha)],
        ['Server', hasRequest ? undefined : textField(p.server)],
    ].filter(([, v]) => v);

    return (
        <section
            className="overflow-hidden rounded-xl border border-border bg-card"
            aria-label="Failure overview"
        >
            <div className="flex flex-wrap items-center justify-between gap-3 border-b px-5 py-4">
                <div className="flex flex-wrap items-center gap-2">
                    <span className="rounded-md bg-rose-500/10 px-2 py-1 font-mono text-xs font-semibold text-rose-600 dark:text-rose-400">
                        {badge}
                    </span>
                    <h2 className="text-sm font-semibold">{title}</h2>
                </div>
                {children}
            </div>
            <div className="space-y-4 px-5 py-4">
                <div className="flex gap-3">
                    <CircleAlert className="mt-0.5 size-4 shrink-0 text-amber-500" />
                    <div className="space-y-1">
                        <h3 className="text-sm font-medium">
                            {traceException
                                ? 'Exception recorded in the same trace'
                                : p.stack?.length
                                  ? 'Stack captured with this event'
                                  : number(p.exceptions)
                                    ? 'Exception details unavailable for this event'
                                    : 'No exception attached to this event'}
                        </h3>
                        <p className="text-xs leading-5 text-muted-foreground">
                            {traceException
                                ? 'Check the trace events below to see whether the exception is related. '
                                : ''}
                            {hint}
                        </p>
                    </div>
                </div>
                <RuntimeBadges payload={p} />
                {details.length > 0 && (
                    <dl className="grid grid-cols-2 gap-4 sm:grid-cols-3">
                        {details.map(([label, value]) => (
                            <div key={label}>
                                <dt className="text-xs text-muted-foreground">
                                    {label}
                                </dt>
                                <dd className="mt-1 text-sm font-medium [overflow-wrap:anywhere] tabular-nums">
                                    {value}
                                </dd>
                            </div>
                        ))}
                    </dl>
                )}
            </div>
            {timings.length > 0 && (
                <div className="space-y-3 border-t px-5 py-4">
                    <h3 className="text-sm font-semibold">Request lifecycle</h3>
                    {timings.map(({ label, duration, color }) => (
                        <div
                            key={label}
                            className="grid grid-cols-[7rem_minmax(0,1fr)_auto] items-center gap-2 text-xs sm:grid-cols-[9rem_minmax(0,1fr)_6rem]"
                        >
                            <span className="text-muted-foreground">
                                {label}
                            </span>
                            <div
                                aria-hidden="true"
                                className="h-1.5 overflow-hidden rounded-full bg-muted"
                            >
                                <div
                                    className={'h-full rounded-full ' + color}
                                    style={{
                                        width:
                                            (total
                                                ? (duration / total) * 100
                                                : 0) + '%',
                                    }}
                                />
                            </div>
                            <span className="text-right tabular-nums">
                                {milliseconds(duration)}
                            </span>
                        </div>
                    ))}
                </div>
            )}
            {context.length > 0 && (
                <details className="group border-t">
                    <summary className="flex cursor-pointer list-none items-center gap-2 px-5 py-3 text-xs font-medium hover:bg-muted/50">
                        <ChevronRight className="size-4 group-open:rotate-90" />
                        Environment &amp; release
                    </summary>
                    <dl className="grid grid-cols-[auto_minmax(0,1fr)] gap-x-5 gap-y-2 px-5 pb-4 text-xs">
                        {context.map(([label, value]) => (
                            <div className="contents" key={label}>
                                <dt className="text-muted-foreground">
                                    {label}
                                </dt>
                                <dd className="font-mono [overflow-wrap:anywhere]">
                                    {value}
                                </dd>
                            </div>
                        ))}
                    </dl>
                </details>
            )}
        </section>
    );
}
