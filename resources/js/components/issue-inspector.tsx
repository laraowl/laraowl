import { Link } from '@inertiajs/react';
import {
    ChevronRight,
    Copy,
    FileCode2,
    Layers,
    ShieldCheck,
} from 'lucide-react';
import { useState } from 'react';
import { atomDark } from 'react-syntax-highlighter/dist/esm/styles/prism';
import { ActivityChart } from '@/components/activity-chart';
import { CodeBlock } from '@/components/code-block';
import type { CodeLanguage } from '@/components/code-block';
import { FailureOverview } from '@/components/failure-overview';
import { issueReport } from '@/components/issue-report';
import type { ReportContext } from '@/components/issue-report';
import { RuntimeBadges } from '@/components/runtime-badges';
import { SecurityActivity } from '@/components/security-activity';
import { SecurityFinding } from '@/components/security-finding';
import { displayTime, useDisplayZone } from '@/lib/display-time';
import { runtimeDetails } from '@/lib/telemetry-details';

type Frame = {
    file?: string;
    source?: string;
    line?: number;
    vendor?: boolean;
    preview?: Record<string, string>;
};
type Values = Record<string, string | number | boolean | string[]>;
export type Payload = Record<string, unknown> & {
    stack?: Frame[];
    handled?: boolean;
    input?: Values;
    code?: string | number;
    file?: string;
    line?: number;
    class?: string;
    message?: string;
    deploy?: string;
    service_name?: string;
    environment?: string;
    user?: string;
};
type Request = {
    id: string;
    method?: string;
    route_path?: string;
    status_code?: number;
    server?: string;
    duration?: number;
    request_size?: number;
    response_size?: number;
    peak_memory_usage?: number;
    memory_scope?: string;
    headers?: Values;
    response_headers?: Values;
    input?: Values;
    user?: string;
};
export type IssueContext = {
    days: { date: string; count: number }[];
    request: Request | null;
    events: {
        type: string;
        label: string;
        level?: string;
        duration?: number;
        time?: number;
        current: boolean;
    }[];
    limited: boolean;
};

const location = (f: Frame) => [f.file, f.line].filter(Boolean).join(':');
const bytes = (n?: number) =>
    n == null
        ? null
        : n < 1024
          ? n + ' B'
          : n < 1048576
            ? (n / 1024).toFixed(1) + ' KB'
            : (n / 1048576).toFixed(1) + ' MB';
const ms = (n?: number) =>
    n == null
        ? null
        : (n / 1000).toLocaleString('en', { maximumFractionDigits: 3 }) + ' ms';
const surface = 'overflow-hidden rounded-xl border border-border bg-card';
const heading =
    'flex flex-wrap items-center justify-between gap-2 px-5 py-4 text-sm font-semibold';
const row =
    'flex min-w-0 cursor-pointer list-none items-center gap-2 px-4 py-3 text-xs hover:bg-muted/50 [&::-webkit-details-marker]:hidden';
const arrow =
    'size-3.5 shrink-0 text-muted-foreground transition-transform group-open/frame:rotate-90';

function StackFrame({
    frame,
    language,
    initial,
}: {
    frame: Frame;
    language: CodeLanguage;
    initial: boolean;
}) {
    const indexes = Object.keys(frame.preview ?? {})
        .map(Number)
        .filter(Number.isInteger);
    const start = Math.min(...indexes);
    const length = Math.min(11, Math.max(...indexes) - start + 1);
    const preview = indexes.length
        ? Array.from(
              { length },
              (_, i) => frame.preview?.[start + i] ?? '',
          ).join('\n')
        : null;
    const label = (
        <>
            <span className="min-w-0 flex-1 font-mono [overflow-wrap:anywhere]">
                {frame.source || (frame.vendor ? 'Dependency' : 'Application')}
            </span>
            <span className="max-w-[60%] text-right font-mono [overflow-wrap:anywhere] text-muted-foreground">
                {location(frame)}
            </span>
        </>
    );

    if (!preview) {
        return (
            <div className="flex items-center gap-2 px-4 py-3 text-xs">
                <span className="mx-1 size-1.5 shrink-0 rounded-full bg-muted-foreground/50" />
                {label}
            </div>
        );
    }

    return (
        <details className="group/frame" open={initial}>
            <summary className={row}>
                <ChevronRight className={arrow} />
                {label}
            </summary>
            <div className="overflow-x-auto bg-[#19191d] text-xs">
                <CodeBlock
                    language={language}
                    style={atomDark}
                    showLineNumbers
                    startingLineNumber={start}
                    wrapLongLines={false}
                    customStyle={{
                        background: 'transparent',
                        margin: 0,
                        padding: '12px 0',
                        minWidth: 'max-content',
                        lineHeight: '1.85',
                        tabSize: 4,
                        overflow: 'visible',
                    }}
                    lineProps={(n) => ({
                        style: {
                            display: 'block',
                            paddingRight: 24,
                            borderLeft:
                                '3px solid ' +
                                (n === frame.line ? '#fb466e' : 'transparent'),
                            backgroundColor:
                                n === frame.line ? '#69182eb3' : 'transparent',
                        },
                    })}
                >
                    {preview}
                </CodeBlock>
            </div>
        </details>
    );
}

function Fields({ title, fields }: { title: string; fields?: Values }) {
    if (!fields || !Object.keys(fields).length) {
        return null;
    }

    return (
        <div className="border-t px-5 py-3">
            <h4 className="mb-2 text-xs font-medium text-muted-foreground">
                {title}
            </h4>
            {Object.entries(fields).map(([k, v]) => (
                <div
                    key={k}
                    className="grid grid-cols-[minmax(0,1fr)_minmax(0,2fr)] gap-2 py-1 font-mono text-xs [overflow-wrap:anywhere]"
                >
                    <span>{k}</span>
                    <span>{Array.isArray(v) ? v.join(', ') : String(v)}</span>
                </div>
            ))}
        </div>
    );
}

export function IssueInspector({
    payload: p,
    diagnostics: d,
    base,
    exception,
    feedback,
    requestLink,
    ...reportContext
}: ReportContext & {
    payload: Payload;
    diagnostics: IssueContext;
    base: string;
    exception: boolean;
    feedback?: string;
    requestLink?: string;
}) {
    const displayZone = useDisplayZone();
    const [copied, setCopied] = useState('');
    const [expand, setExpand] = useState(false);
    const runtime = runtimeDetails(p);
    const name = runtime.name?.toLowerCase();
    const language =
        name === 'go' || name === 'rust' || name === 'php' ? name : 'text';
    const frames = Array.isArray(p.stack) ? p.stack : [];
    const first = frames.find(
        (f) => f.preview && Object.keys(f.preview).length,
    );
    const groups: Frame[][] = [];

    for (const f of frames) {
        const last = groups[groups.length - 1];

        if (f.vendor && last?.[0].vendor) {
            last.push(f);
        } else {
            groups.push([f]);
        }
    }

    const failure = !exception && reportContext.issue.type !== 'security';
    const req = d.request;
    const eventGroups = {
        All: d.events,
        Queries: d.events.filter((e) => e.type === 'query'),
        Cache: d.events.filter(
            (e) => e.type === 'cache' || e.type === 'cache-event',
        ),
        Exceptions: d.events.filter((e) => e.type === 'exception'),
    };
    const [filter, setFilter] = useState<keyof typeof eventGroups>('All');
    const selected = failure && eventGroups[filter].length ? filter : 'All';
    const events = eventGroups[selected];
    const requestFields = req && (
        <>
            <Fields title="Request headers" fields={req.headers} />
            <Fields title="Response headers" fields={req.response_headers} />
            <Fields title="Request fields" fields={req.input} />
        </>
    );
    const user = p.user || req?.user;
    const total = d.days.reduce((n, day) => n + day.count, 0);
    const copy = async () => {
        try {
            await navigator.clipboard.writeText(
                issueReport(reportContext, p, d),
            );
            setCopied('Copied');
        } catch {
            setCopied('Copy failed');
        }

        setTimeout(() => setCopied(''), 2500);
    };

    const copyButton = (
        <button
            type="button"
            className="inline-flex items-center gap-1.5 text-xs font-medium text-muted-foreground hover:text-primary"
            onClick={copy}
        >
            <Copy className="size-3.5" />
            <span aria-live="polite">{copied || 'Copy as Markdown'}</span>
        </button>
    );

    return (
        <>
            {reportContext.issue.type === 'security' ? (
                <>
                    {!!p._security_risk && (
                        <SecurityFinding
                            payload={p}
                            feedback={feedback}
                            request={req ? undefined : requestLink}
                        >
                            {copyButton}
                        </SecurityFinding>
                    )}
                    <SecurityActivity
                        key={base + '/' + reportContext.issue.issue_number}
                        base={base}
                        number={reportContext.issue.issue_number}
                    />
                </>
            ) : exception ? (
                <section className={surface} aria-label="Latest exception">
                    <div className="flex flex-wrap items-center justify-between gap-3 border-b px-5 py-4">
                        <div className="flex flex-wrap items-center gap-2">
                            <span
                                className={
                                    'rounded-md px-2 py-1 text-[11px] font-semibold ' +
                                    (p.handled === false
                                        ? 'bg-rose-500/15 text-rose-600 dark:text-rose-400'
                                        : 'bg-muted text-muted-foreground')
                                }
                            >
                                {p.handled === false
                                    ? 'Unhandled'
                                    : p.handled === true
                                      ? 'Handled'
                                      : 'Reported'}
                            </span>
                            <RuntimeBadges payload={p} />
                            {p.deploy && (
                                <span className="font-mono text-xs">
                                    {p.deploy}
                                </span>
                            )}
                        </div>
                        {copyButton}
                    </div>
                    <div className={heading}>
                        <h2 className="flex items-center gap-2">
                            <FileCode2 className="size-4 text-primary" />
                            Stack trace{' '}
                            <span className="text-xs font-normal text-muted-foreground">
                                {frames.length || ''}
                            </span>
                        </h2>
                        {first && (
                            <button
                                className="text-xs font-medium text-muted-foreground hover:text-foreground"
                                onClick={() => setExpand(!expand)}
                            >
                                {expand ? 'Reset frames' : 'Expand all'}
                            </button>
                        )}
                    </div>
                    {(p.file || p.service_name) && (
                        <div className="flex flex-wrap gap-x-3 gap-y-1 px-5 pb-4 font-mono text-xs [overflow-wrap:anywhere] text-muted-foreground">
                            {p.file && (
                                <span className="text-foreground">
                                    {location(p)}
                                </span>
                            )}
                            <span>{p.service_name}</span>
                            <span>{p.environment}</span>
                            {p.code != null && <span>Code {p.code}</span>}
                        </div>
                    )}
                    {frames.length > 0 && (
                        <div
                            className="mx-3 mb-3 divide-y overflow-hidden rounded-lg border"
                            key={String(expand)}
                        >
                            {groups.map((g, i) =>
                                g[0].vendor ? (
                                    <details
                                        key={i}
                                        open={expand}
                                        className="group/frame bg-muted/20"
                                    >
                                        <summary className={row}>
                                            <ChevronRight className={arrow} />
                                            <Layers className="size-3.5 text-muted-foreground" />
                                            {g.length} dependency{' '}
                                            {g.length === 1
                                                ? 'frame'
                                                : 'frames'}
                                        </summary>
                                        <div className="divide-y border-t">
                                            {g.map((f, j) => (
                                                <StackFrame
                                                    frame={f}
                                                    key={j}
                                                    language={language}
                                                    initial={expand}
                                                />
                                            ))}
                                        </div>
                                    </details>
                                ) : (
                                    <StackFrame
                                        frame={g[0]}
                                        key={i}
                                        language={language}
                                        initial={expand || first === g[0]}
                                    />
                                ),
                            )}
                        </div>
                    )}
                    {!first && (
                        <details className="border-t text-muted-foreground">
                            <summary className={row}>
                                <ShieldCheck className="size-4" />
                                {frames.length
                                    ? 'Source unavailable'
                                    : 'No stack captured'}{' '}
                                · SDK setup
                            </summary>
                            <p className="px-5 pb-4 text-xs leading-6">
                                For future errors, set
                                LARAOWL_CAPTURE_STACK=true and
                                LARAOWL_CAPTURE_SOURCE_CODE=true in your app. Go
                                and Rust require LARAOWL_SOURCE_ROOT pointing to
                                the matching source tree. Only enable this for
                                code you can share.
                            </p>
                        </details>
                    )}
                    <Fields title="Exception context" fields={p.input} />
                </section>
            ) : (
                <>
                    <FailureOverview
                        payload={p}
                        hasRequest={!!req}
                        traceException={eventGroups.Exceptions.length > 0}
                    >
                        {copyButton}
                    </FailureOverview>
                    {frames.length > 0 && (
                        <section className={surface}>
                            <h2 className={heading}>Stack trace</h2>
                            {frames.map((frame, index) => (
                                <StackFrame
                                    key={index}
                                    frame={frame}
                                    initial={frame === first}
                                    language={language}
                                />
                            ))}
                        </section>
                    )}
                </>
            )}
            {req && (
                <section className={surface}>
                    <div className={heading}>
                        <h2>Request</h2>
                        <Link
                            className="text-xs font-medium text-primary hover:underline"
                            href={base + '/records/' + req.id}
                        >
                            View request ↗
                        </Link>
                    </div>
                    <div className="flex flex-wrap items-center gap-3 px-5 pb-4 font-mono text-xs">
                        <span className="rounded bg-muted px-2 py-1">
                            {req.method || 'HTTP'}
                        </span>
                        <span className="min-w-0 [overflow-wrap:anywhere]">
                            {req.route_path
                                ? 'Route · ' + req.route_path
                                : 'Masked route'}
                        </span>
                        <span className="ml-auto">{req.status_code}</span>
                    </div>
                    <dl className="grid grid-cols-2 gap-4 border-t px-5 py-4 sm:grid-cols-3">
                        {[
                            ['Duration', ms(req.duration)],
                            ['Response size', bytes(req.response_size)],
                            [
                                'Peak memory' +
                                    (req.memory_scope === 'process'
                                        ? ' (process)'
                                        : ''),
                                bytes(req.peak_memory_usage),
                            ],
                            ['Request size', bytes(req.request_size)],
                            ['Server', req.server],
                            [
                                'User',
                                typeof user === 'string' && user
                                    ? user.slice(0, 12)
                                    : null,
                            ],
                        ].map(
                            ([k, v]) =>
                                v != null && (
                                    <div key={k}>
                                        <dt className="text-xs text-muted-foreground">
                                            {k}
                                        </dt>
                                        <dd className="mt-1 text-sm font-medium [overflow-wrap:anywhere]">
                                            {v}
                                        </dd>
                                    </div>
                                ),
                        )}
                    </dl>
                    {failure ? (
                        <details className="group border-t">
                            <summary className={row}>
                                <ChevronRight className="size-4 group-open:rotate-90" />
                                Headers and request fields
                            </summary>
                            {requestFields}
                            {![
                                req.headers,
                                req.response_headers,
                                req.input,
                            ].some(
                                (fields) =>
                                    fields && Object.keys(fields).length > 0,
                            ) && (
                                <p className="px-5 pb-3 text-xs text-muted-foreground">
                                    No fields captured.
                                </p>
                            )}
                        </details>
                    ) : (
                        requestFields
                    )}
                </section>
            )}
            {d.events.length > 0 && (
                <section className={surface}>
                    <div className={heading}>
                        <h2>Trace events</h2>
                        <span className="text-xs font-normal text-muted-foreground">
                            {d.events.length} events{' '}
                            {d.limited ? '· first 100 records' : ''}
                        </span>
                    </div>
                    {failure &&
                        Object.values(eventGroups).some(
                            (group) =>
                                group.length > 0 &&
                                group.length < d.events.length,
                        ) && (
                            <div
                                className="flex flex-wrap gap-2 px-5 pb-3"
                                role="group"
                                aria-label="Filter trace events"
                            >
                                {Object.entries(eventGroups).map(
                                    ([name, items]) =>
                                        items.length > 0 && (
                                            <button
                                                key={name}
                                                type="button"
                                                aria-pressed={selected === name}
                                                onClick={() =>
                                                    setFilter(
                                                        name as keyof typeof eventGroups,
                                                    )
                                                }
                                                className="rounded-md border px-2.5 py-1 text-xs text-muted-foreground hover:bg-muted aria-pressed:bg-muted aria-pressed:text-foreground"
                                            >
                                                {name} · {items.length}
                                            </button>
                                        ),
                                )}
                            </div>
                        )}
                    <div
                        key={selected}
                        className="max-h-80 divide-y overflow-y-auto border-t"
                    >
                        {events.map((e, i) => (
                            <div
                                key={i}
                                className={
                                    'flex flex-wrap items-baseline gap-3 px-5 py-3 text-xs ' +
                                    (e.current ? 'bg-rose-500/5' : '')
                                }
                            >
                                <time className="font-mono text-muted-foreground">
                                    {e.time
                                        ? displayTime(
                                              e.time * 1000,
                                              displayZone,
                                              'time',
                                          )
                                        : ''}
                                </time>
                                <span className="font-semibold capitalize">
                                    {e.type} {e.level}
                                </span>
                                <span className="min-w-24 flex-1 [overflow-wrap:anywhere]">
                                    {e.label}
                                </span>
                                <span>{ms(e.duration)}</span>
                            </div>
                        ))}
                    </div>
                </section>
            )}
            <section className={surface}>
                <div className={heading}>
                    <h2>
                        {total.toLocaleString()}{' '}
                        {total === 1 ? 'occurrence' : 'occurrences'}
                    </h2>
                    <span className="text-xs font-normal text-muted-foreground">
                        Last 14 days
                    </span>
                </div>
                <div className="h-40 px-4 pb-3">
                    <ActivityChart
                        rows={d.days}
                        metric="occurrences"
                        current={total}
                        title="No occurrences in 14 days"
                    />
                </div>
            </section>
            {failure && (
                <RawEvent
                    key={base + '/' + reportContext.issue.issue_number}
                    payload={p}
                />
            )}
        </>
    );
}

function RawEvent({ payload }: { payload: Payload }) {
    const [open, setOpen] = useState(false);

    return (
        <details
            className={surface + ' group'}
            onToggle={(e) => setOpen(e.currentTarget.open)}
        >
            <summary className={row}>
                <ChevronRight className="size-4 group-open:rotate-90" />
                Raw event JSON
            </summary>
            {open && (
                <pre className="max-h-72 overflow-auto border-t p-4 text-xs">
                    {JSON.stringify(payload, null, 2)}
                </pre>
            )}
        </details>
    );
}
