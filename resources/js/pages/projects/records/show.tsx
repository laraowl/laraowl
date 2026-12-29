import { displayTime, useDisplayZone } from '@/lib/display-time';
import { Head } from '@inertiajs/react';
import { Activity, Globe, ChevronDown, ChevronRight } from 'lucide-react';
import { useState } from 'react';
import { vscDarkPlus } from 'react-syntax-highlighter/dist/esm/styles/prism';
import { CodeBlock } from '@/components/code-block';
import { RequestAnalysis } from '@/components/request-analysis';
import { RuntimeBadges } from '@/components/runtime-badges';
import { SecurityFinding } from '@/components/security-finding';
import { Badge } from '@/components/ui/badge';
import { Card } from '@/components/ui/card';
import {
    Collapsible,
    CollapsibleContent,
    CollapsibleTrigger,
} from '@/components/ui/collapsible';
import AppLayout from '@/layouts/app-layout';
import {
    byteSize,
    durationLabel,
    eventCount,
    headerFields,
    localEvents,
    textField,
} from '@/lib/telemetry-details';

export default function RecordShow({
    record,
    relatedRecords = [],
    highlight_record_id,
}: {
    record: any;
    relatedRecords?: any[];
    highlight_record_id?: number;
}) {
    const displayZone = useDisplayZone();
    const payload = record.payload || {};
    const [expandedHeaders, setExpandedHeaders] = useState(false);
    const [expandedPayload, setExpandedPayload] = useState(false);

    const getStatusColor = (status: number) => {
        if (status >= 500) {
            return 'text-red-500 border-red-500/20 bg-red-500/5';
        }

        if (status >= 400) {
            return 'text-orange-500 border-orange-500/20 bg-orange-500/5';
        }

        return 'text-emerald-500 border-emerald-500/20 bg-emerald-500/5';
    };

    const local = localEvents(record, relatedRecords);
    const events = [
        {
            label: 'Queries',
            count: eventCount(payload.queries, local, ['query']),
        },
        { label: 'Mail', count: eventCount(payload.mail, local, ['mail']) },
        {
            label: 'Cache',
            count: eventCount(payload.cache_events, local, [
                'cache-event',
                'cache',
            ]),
        },
        {
            label: 'Outgoing requests',
            count: eventCount(payload.outgoing_requests, local, [
                'outgoing-request',
            ]),
        },
        {
            label: 'Notifications',
            count: eventCount(payload.notifications, local, ['notification']),
        },
        {
            label: 'Queued jobs',
            count: eventCount(payload.jobs_queued, local, ['queued-job']),
        },
        {
            label: 'Exceptions',
            count: eventCount(payload.exceptions, local, ['exception']),
        },
        { label: 'Logs', count: eventCount(payload.logs, local, ['log']) },
        {
            label: 'Custom events',
            count: eventCount(payload.custom_events, local, ['custom-event']),
        },
    ];
    const requestHeaders = headerFields(payload.headers);
    const responseHeaders = headerFields(payload.response_headers);
    const service =
        textField(payload.service_name) || textField(record.service_name);
    const server = textField(payload.server) || textField(payload.server?.name);
    const user =
        textField(payload.user?.id ?? payload.user) ||
        (typeof payload.user === 'number' ? String(payload.user) : null);
    const duration = durationLabel(payload);
    const stages = [
        ['bootstrap', 'Bootstrap'],
        ['before_middleware', 'Before middleware'],
        ['action', 'Controller'],
        ['render', 'Render'],
        ['after_middleware', 'After middleware'],
        ['sending', 'Sending'],
        ['terminating', 'Terminating'],
    ].filter(([key]) => payload[key] != null);

    const totalEvents = events.reduce((acc, event) => acc + event.count, 0);

    const subLabel = (sub: any) => {
        const p = sub.payload || {};

        switch (sub.type) {
            case 'query':
                return p.sql;
            case 'outgoing-request':
                return p.url || p.host;
            case 'mail':
                return p.subject || p.class;
            case 'notification':
                return p.class;
            case 'request':
                return p.route_path || p.method;
            case 'cache':
            case 'cache-event':
                return `${p.type || 'cache'} ${p.key || ''}`.trim();
            default:
                return p.name || p.class || p.message || 'Event';
        }
    };

    const isRequest = record.type === 'request';
    const isJob = ['job-attempt', 'queued-job'].includes(record.type);
    const isCommand = ['command', 'scheduled-task'].includes(record.type);
    const isQuery = record.type === 'query';

    const traceId = record.trace_hex || record.trace_id || payload.trace_id;
    const url = textField(payload.url);

    const title =
        record.type === 'span'
            ? payload.name || 'Span'
            : isJob
              ? payload.name || payload.job || 'Job Execution'
              : isCommand
                ? payload.command || 'Command Execution'
                : isQuery
                  ? 'Database Query'
                  : payload.route_path || record.type.toUpperCase();

    const subTitle = isRequest
        ? url || ''
        : record.type === 'span'
          ? payload.service_name
          : isJob
            ? `${payload.connection || 'default'} @ ${payload.queue || 'default'}`
            : isCommand
              ? payload.arguments || 'No arguments'
              : '';

    return (
        <>
            <Head title={`${record.type.toUpperCase()} Details - ${title}`} />

            <div className="mb-8 space-y-4">
                <div className="flex flex-wrap items-center justify-between gap-4">
                    <div className="space-y-1">
                        <h1 className="text-2xl font-bold tracking-tight text-foreground">
                            {title}
                        </h1>
                        {subTitle && subTitle !== title && (
                            <p className="text-sm text-muted-foreground">
                                {subTitle}
                            </p>
                        )}
                    </div>

                    <Badge
                        variant="outline"
                        className="rounded border-border bg-muted px-3 py-1 text-xs font-bold text-foreground uppercase"
                    >
                        {payload.method ||
                            record.type.replace('-', ' ').toUpperCase()}
                    </Badge>
                </div>
            </div>

            <div className="max-w-7xl space-y-6">
                {typeof payload._security_risk === 'string' && (
                    <SecurityFinding payload={payload} />
                )}
                {/* Main Info Card */}
                <Card className="border-border bg-card p-8 shadow-2xl">
                    <div className="space-y-6">
                        <div className="flex flex-wrap items-center justify-between gap-3">
                            <RuntimeBadges payload={payload} />
                            {service && (
                                <Badge variant="outline">{service}</Badge>
                            )}
                        </div>
                        {traceId && (
                            <div className="flex items-center gap-3 font-mono text-sm text-emerald-500">
                                <Activity className="size-4 shrink-0" />
                                <span className="break-all">
                                    Trace · {traceId}
                                </span>
                            </div>
                        )}
                        {!traceId && url && (
                            <div className="flex items-center gap-3 font-mono text-sm">
                                <Globe className="size-4" />
                                {url}
                            </div>
                        )}

                        <div className="grid grid-cols-1 gap-x-12 gap-y-4 md:grid-cols-2">
                            <div className="flex items-center justify-between border-b border-border py-2">
                                <span className="text-[10px] font-bold tracking-widest text-muted-foreground uppercase">
                                    Date
                                </span>
                                <span className="font-mono text-sm text-foreground/90">
                                    {displayTime(
                                        record.created_at,
                                        displayZone,
                                        'full',
                                    )}{' '}
                                    {displayZone}
                                </span>
                            </div>

                            {isRequest && (
                                <>
                                    <div className="flex items-center justify-between border-b border-border py-2">
                                        <span className="text-[10px] font-bold tracking-widest text-muted-foreground uppercase">
                                            Status Code
                                        </span>
                                        <Badge
                                            className={getStatusColor(
                                                payload.status_code,
                                            )}
                                        >
                                            {payload.status_code ||
                                                'Not captured'}
                                        </Badge>
                                    </div>
                                    {[
                                        [
                                            'Request size',
                                            byteSize(payload.request_size),
                                        ],
                                        [
                                            'Response size',
                                            byteSize(payload.response_size),
                                        ],
                                        [
                                            'Duration',
                                            duration || 'Not captured',
                                        ],
                                        [
                                            'Environment',
                                            textField(payload.environment),
                                        ],
                                        ['Release', textField(payload.deploy)],
                                        [
                                            'Route name',
                                            textField(payload.route_name),
                                        ],
                                        [
                                            'Route action',
                                            textField(payload.route_action),
                                        ],
                                    ].map(
                                        ([key, value]) =>
                                            value && (
                                                <div
                                                    key={key}
                                                    className="flex items-center justify-between gap-4 border-b border-border py-2"
                                                >
                                                    <span className="text-[10px] font-bold tracking-widest text-muted-foreground uppercase">
                                                        {key}
                                                    </span>
                                                    <span className="text-right font-mono text-sm break-all text-foreground/90">
                                                        {value}
                                                    </span>
                                                </div>
                                            ),
                                    )}
                                </>
                            )}

                            {isJob && (
                                <>
                                    <div className="flex items-center justify-between border-b border-border py-2">
                                        <span className="text-[10px] font-bold tracking-widest text-muted-foreground uppercase">
                                            Status
                                        </span>
                                        <Badge
                                            className={
                                                payload.status === 'processed'
                                                    ? 'bg-emerald-500/10 text-emerald-500'
                                                    : 'bg-red-500/10 text-red-500'
                                            }
                                        >
                                            {payload.status || 'STARTED'}
                                        </Badge>
                                    </div>
                                    <div className="flex items-center justify-between border-b border-border py-2">
                                        <span className="text-[10px] font-bold tracking-widest text-muted-foreground uppercase">
                                            Tries
                                        </span>
                                        <span className="font-mono text-sm text-foreground/90">
                                            {payload.tries || 1}
                                        </span>
                                    </div>
                                </>
                            )}

                            {isCommand && (
                                <div className="flex items-center justify-between border-b border-border py-2">
                                    <span className="text-[10px] font-bold tracking-widest text-muted-foreground uppercase">
                                        Exit Code
                                    </span>
                                    <Badge
                                        className={
                                            payload.exit_code === 0
                                                ? 'bg-emerald-500/10 text-emerald-500'
                                                : 'bg-red-500/10 text-red-500'
                                        }
                                    >
                                        {payload.exit_code ?? 'N/A'}
                                    </Badge>
                                </div>
                            )}

                            <div className="flex items-center justify-between border-b border-border py-2">
                                <span className="text-[10px] font-bold tracking-widest text-muted-foreground uppercase">
                                    Server
                                </span>
                                <span className="font-mono text-sm text-foreground/90">
                                    {server || 'Not captured'}
                                </span>
                            </div>

                            <div className="flex items-center justify-between py-2">
                                <span className="text-[10px] font-bold tracking-widest text-muted-foreground uppercase">
                                    {payload.memory_scope === 'process'
                                        ? 'Peak memory (process RSS)'
                                        : 'Peak memory'}
                                </span>
                                <span className="font-mono text-sm text-foreground/90">
                                    {byteSize(payload.peak_memory_usage)}
                                </span>
                            </div>
                        </div>

                        {isRequest && (
                            <div className="grid grid-cols-1 gap-x-12 md:grid-cols-2">
                                {[
                                    ['User ID', user],
                                    ['IP', textField(payload.ip)],
                                ].map(([key, value]) => (
                                    <div
                                        key={key}
                                        className="flex items-center justify-between gap-4 border-b border-border py-2"
                                    >
                                        <span className="text-[10px] font-bold tracking-widest text-muted-foreground uppercase">
                                            {key}
                                        </span>
                                        <span className="font-mono text-sm break-all">
                                            {value || 'Not captured'}
                                        </span>
                                    </div>
                                ))}
                            </div>
                        )}

                        {isRequest && (
                            <RequestAnalysis root={payload} events={local} />
                        )}
                        <div className="pt-6">
                            <div className="mb-4 flex items-center justify-between">
                                <h3 className="text-xs font-bold text-foreground uppercase">
                                    Events
                                </h3>
                                <div className="flex gap-4 rounded bg-muted px-2 py-1 text-[9px] font-bold uppercase">
                                    <span>
                                        Total{' '}
                                        <span className="ml-1 text-foreground">
                                            {totalEvents}
                                            {relatedRecords.length >= 200
                                                ? '+'
                                                : ''}
                                        </span>
                                    </span>
                                    <span>
                                        Duration{' '}
                                        <span className="ml-1 text-foreground">
                                            {duration || '—'}
                                        </span>
                                    </span>
                                </div>
                            </div>
                            {relatedRecords.length >= 200 && (
                                <p className="text-xs text-muted-foreground">
                                    The timeline is limited to 200 records.
                                    Counts from linked events may be incomplete.
                                </p>
                            )}
                            <div className="grid grid-cols-1 gap-x-12 md:grid-cols-2">
                                {events.map((event, i) => (
                                    <div
                                        key={i}
                                        className="flex items-center justify-between border-b border-border py-2"
                                    >
                                        <span className="text-[10px] font-bold tracking-widest text-muted-foreground uppercase">
                                            {event.label}
                                        </span>
                                        <div className="flex items-center gap-2">
                                            <span className="font-mono text-sm text-foreground/90">
                                                {event.count}{' '}
                                                {event.count === 1
                                                    ? 'event'
                                                    : 'events'}
                                            </span>
                                        </div>
                                    </div>
                                ))}
                            </div>
                        </div>
                    </div>
                </Card>

                {isRequest && (
                    <Card className="border-border bg-card shadow-2xl">
                        <Collapsible
                            open={expandedHeaders}
                            onOpenChange={setExpandedHeaders}
                        >
                            <CollapsibleTrigger className="flex w-full items-center justify-between p-4 hover:bg-muted/30">
                                <span className="text-xs font-bold uppercase">
                                    Headers
                                </span>
                                <span className="flex items-center gap-2 text-xs text-muted-foreground">
                                    {Object.keys(requestHeaders).length} request
                                    · {Object.keys(responseHeaders).length}{' '}
                                    response
                                    {expandedHeaders ? (
                                        <ChevronDown className="size-4" />
                                    ) : (
                                        <ChevronRight className="size-4" />
                                    )}
                                </span>
                            </CollapsibleTrigger>
                            <CollapsibleContent className="grid gap-4 border-t border-border p-4 md:grid-cols-2">
                                {[
                                    {
                                        label: 'Request headers',
                                        fields: requestHeaders,
                                    },
                                    {
                                        label: 'Response headers',
                                        fields: responseHeaders,
                                    },
                                ].map(({ label, fields }) => (
                                    <section
                                        className="min-w-0 space-y-2"
                                        key={label}
                                    >
                                        <h3 className="text-xs font-semibold">
                                            {label}
                                        </h3>
                                        {Object.keys(fields).length ? (
                                            <pre className="rounded-md bg-muted p-3 font-mono text-xs break-all whitespace-pre-wrap">
                                                {JSON.stringify(
                                                    fields,
                                                    null,
                                                    2,
                                                )}
                                            </pre>
                                        ) : (
                                            <p className="text-xs text-muted-foreground">
                                                No headers captured
                                            </p>
                                        )}
                                    </section>
                                ))}
                            </CollapsibleContent>
                        </Collapsible>
                    </Card>
                )}

                {/* Request Payload Card */}
                {(() => {
                    let body = payload.payload;

                    if (typeof body === 'string') {
                        try {
                            body = JSON.parse(body);
                        } catch {
                            // Leave non-JSON bodies as their raw string.
                        }
                    }

                    const isEmpty =
                        body === null ||
                        body === undefined ||
                        body === '' ||
                        (typeof body === 'object' &&
                            Object.keys(body).length === 0);

                    if (isEmpty) {
                        return null;
                    }

                    return (
                        <Card className="border-border bg-card shadow-2xl">
                            <Collapsible
                                open={expandedPayload}
                                onOpenChange={setExpandedPayload}
                            >
                                <CollapsibleTrigger asChild>
                                    <div className="flex cursor-pointer items-center justify-between p-4 transition-colors hover:bg-muted/30">
                                        <h3 className="text-xs font-bold text-foreground uppercase">
                                            Request Payload
                                        </h3>
                                        <div className="flex h-5 w-5 items-center justify-center rounded bg-muted">
                                            {expandedPayload ? (
                                                <ChevronDown className="h-3 w-3" />
                                            ) : (
                                                <ChevronRight className="h-3 w-3" />
                                            )}
                                        </div>
                                    </div>
                                </CollapsibleTrigger>
                                <CollapsibleContent>
                                    <div className="border-t border-border p-6 text-xs">
                                        <CodeBlock
                                            language="json"
                                            style={vscDarkPlus}
                                            customStyle={{
                                                margin: 0,
                                                borderRadius: '0.5rem',
                                                border: '1px solid hsl(var(--border))',
                                            }}
                                            wrapLines={true}
                                            wrapLongLines={true}
                                        >
                                            {typeof body === 'string'
                                                ? body
                                                : JSON.stringify(body, null, 4)}
                                        </CodeBlock>
                                    </div>
                                </CollapsibleContent>
                            </Collapsible>
                        </Card>
                    );
                })()}

                {/* Timeline Card */}
                <Card className="border-border bg-card p-8 shadow-2xl">
                    <div className="mb-8 flex items-center justify-between">
                        <h3 className="text-xs font-bold text-foreground uppercase">
                            Timeline
                        </h3>
                        <div className="flex gap-12 text-[10px] font-bold text-muted-foreground uppercase">
                            <span>0ms</span>
                            <span>{duration || '—'}</span>
                        </div>
                    </div>

                    <div className="space-y-4">
                        <div className="relative border-l border-border pl-4">
                            <div className="mb-2 flex items-center justify-between">
                                <div className="flex items-center gap-2">
                                    <ChevronDown className="h-3 w-3 text-muted-foreground" />
                                    <span className="text-[10px] font-bold tracking-widest uppercase">
                                        {isRequest
                                            ? 'Request ' +
                                              (payload.route_path ?? '')
                                            : record.type}
                                    </span>
                                </div>
                                <div className="flex h-5 items-center gap-2 rounded border border-emerald-500/30 bg-emerald-500/20 px-2">
                                    <span className="text-[9px] font-bold text-emerald-400 uppercase">
                                        {record.type.toUpperCase()}
                                    </span>
                                    {isRequest && (
                                        <Badge className="h-3 rounded-sm border-none bg-emerald-500 px-1 text-[9px]">
                                            {payload.status_code ||
                                                'Not captured'}
                                        </Badge>
                                    )}
                                    <span className="font-mono text-[10px] text-foreground">
                                        {duration || '—'}
                                    </span>
                                    <span className="font-mono text-[10px] text-muted-foreground">
                                        {title}
                                    </span>
                                </div>
                            </div>

                            {/* Sub-items (Dynamic from relatedRecords) */}
                            <div className="mt-4 ml-4 space-y-3">
                                {isRequest && (
                                    <>
                                        {stages.map(([key, label]) => (
                                            <div
                                                key={key}
                                                className="flex items-center justify-between border-b border-border py-1 text-xs text-muted-foreground"
                                            >
                                                <span>{label}</span>
                                                <span className="font-mono">
                                                    {durationLabel({
                                                        duration: payload[key],
                                                    })}
                                                </span>
                                            </div>
                                        ))}
                                        {relatedRecords.length > 0 && (
                                            <h3 className="pt-3 text-xs font-bold uppercase">
                                                Trace events
                                            </h3>
                                        )}
                                        {relatedRecords.map((sub, i) => (
                                            <div
                                                key={sub.id ?? i}
                                                className={
                                                    sub.id ===
                                                    highlight_record_id
                                                        ? 'rounded ring-1 ring-primary'
                                                        : ''
                                                }
                                            >
                                                <div className="flex flex-wrap items-center gap-2 text-xs">
                                                    <Badge variant="outline">
                                                        {sub.type}
                                                    </Badge>
                                                    <span className="min-w-0 flex-1 truncate font-mono text-muted-foreground">
                                                        {textField(
                                                            subLabel(sub),
                                                        ) || sub.type}
                                                    </span>
                                                    <span className="text-muted-foreground">
                                                        {sub.service_name ||
                                                            sub.payload
                                                                ?.service_name}
                                                    </span>
                                                    <span className="font-mono">
                                                        {durationLabel(
                                                            sub.payload || {},
                                                        )}
                                                    </span>
                                                </div>
                                            </div>
                                        ))}
                                        {!stages.length &&
                                            !relatedRecords.length && (
                                                <p className="text-xs text-muted-foreground">
                                                    No linked events captured
                                                </p>
                                            )}
                                    </>
                                )}

                                {!isRequest && (
                                    <div className="flex items-center justify-center p-8 text-xs text-muted-foreground italic">
                                        Detailed timeline not available for this
                                        record type.
                                    </div>
                                )}
                            </div>
                        </div>
                    </div>
                </Card>
            </div>
        </>
    );
}

RecordShow.layout = (page: any) => (
    <AppLayout
        children={page}
        breadcrumbs={[
            { title: 'Records', href: '#' },
            { title: 'Details', href: '#' },
        ]}
    />
);
