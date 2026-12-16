import { Head, Link, router, usePage } from '@inertiajs/react';
import { ArrowUpRight, Pause, Play, Radio, Search } from 'lucide-react';
import { useCallback, useEffect, useState } from 'react';
import { EmptyState } from '@/components/empty-state';
import { RequestsNav } from '@/components/requests-nav';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import {
    MAX_ROWS,
    POLL_INTERVAL_MS,
    useLiveRequests,
} from '@/hooks/use-live-requests';
import type {
    LiveRequest,
    LiveRequestFilters,
} from '@/hooks/use-live-requests';
import AppLayout from '@/layouts/app-layout';
import { cn, formatCompactNumber, formatMicroSeconds } from '@/lib/utils';
import { show as showRecord } from '@/routes/records';
import { live } from '@/routes/requests';
import { feed } from '@/routes/requests/live';

type LiveRequestsProps = {
    requests: LiveRequest[];
    next_cursor: string | null;
    filters: LiveRequestFilters;
    period?: string | null;
    from?: string | null;
    to?: string | null;
};

const STATUS_FILTERS = [null, '2xx', '3xx', '4xx', '5xx'];
const METHOD_FILTERS = [null, 'GET', 'POST', 'PUT', 'PATCH', 'DELETE'];

const segmentClass = (active: boolean) =>
    cn(
        'rounded-md px-3 py-1 text-[11px] font-medium whitespace-nowrap transition-all',
        active
            ? 'border border-border bg-background text-foreground shadow-sm'
            : 'text-muted-foreground hover:bg-muted',
    );

function methodClass(method: string): string {
    switch (method) {
        case 'GET':
            return 'text-blue-400';
        case 'POST':
            return 'text-emerald-400';
        case 'PUT':
        case 'PATCH':
            return 'text-yellow-400';
        case 'DELETE':
            return 'text-red-400';
        default:
            return 'text-muted-foreground';
    }
}

function statusClass(status: number | null): string {
    if (status === null) {
        return 'bg-muted text-muted-foreground';
    }

    if (status >= 500) {
        return 'bg-red-500/15 text-red-400 ring-red-500/30';
    }

    if (status >= 400) {
        return 'bg-orange-500/15 text-orange-400 ring-orange-500/30';
    }

    if (status >= 300) {
        return 'bg-sky-500/15 text-sky-400 ring-sky-500/30';
    }

    return 'bg-emerald-500/15 text-emerald-400 ring-emerald-500/30';
}

export default function LiveRequests({
    requests: initialRequests,
    next_cursor,
    filters,
    period,
    from,
    to,
}: LiveRequestsProps) {
    const { props }: any = usePage();
    const teamSlug = props.currentTeam?.slug || props.current_team?.slug;
    const currentProject = props.currentProject || props.current_project;
    const projectSlug = currentProject?.slug;
    const routeArgs = { current_team: teamSlug, project: projectSlug };

    const [search, setSearch] = useState(filters.search ?? '');

    const applyFilters = useCallback(
        (changes: Partial<LiveRequestFilters>) => {
            router.visit(
                live.url(
                    { current_team: teamSlug, project: projectSlug },
                    {
                        query: { period, from, to, ...filters, ...changes },
                    },
                ),
                { preserveState: true, preserveScroll: true, replace: true },
            );
        },
        [teamSlug, projectSlug, period, from, to, filters],
    );

    useEffect(() => {
        const timer = setTimeout(() => {
            if (search.trim() !== (filters.search ?? '')) {
                applyFilters({ search: search.trim() || null });
            }
        }, 500);

        return () => clearTimeout(timer);
    }, [search, filters.search, applyFilters]);

    const hasFilters = Boolean(
        filters.status || filters.method || filters.search,
    );

    return (
        <>
            <Head title="Live Requests" />

            <div className="space-y-6">
                <RequestsNav
                    teamSlug={teamSlug}
                    projectSlug={projectSlug}
                    period={period}
                    from={from}
                    to={to}
                />

                <div className="flex flex-col justify-between gap-4 lg:flex-row lg:items-center">
                    <div className="flex flex-wrap items-center gap-2">
                        <div className="flex w-fit items-center gap-1 rounded-lg border border-border bg-muted p-1">
                            {STATUS_FILTERS.map((status) => (
                                <button
                                    key={status ?? 'all'}
                                    type="button"
                                    onClick={() => applyFilters({ status })}
                                    className={segmentClass(
                                        filters.status === status,
                                    )}
                                >
                                    {status ?? 'All statuses'}
                                </button>
                            ))}
                        </div>

                        <div className="flex w-fit items-center gap-1 rounded-lg border border-border bg-muted p-1">
                            {METHOD_FILTERS.map((method) => (
                                <button
                                    key={method ?? 'all'}
                                    type="button"
                                    onClick={() => applyFilters({ method })}
                                    className={segmentClass(
                                        filters.method === method,
                                    )}
                                >
                                    {method ?? 'All methods'}
                                </button>
                            ))}
                        </div>
                    </div>

                    <div className="flex items-center gap-2">
                        <div className="relative w-full sm:w-72">
                            <Search className="absolute top-1/2 left-3 h-4 w-4 -translate-y-1/2 text-muted-foreground" />
                            <Input
                                placeholder="Search path, route, IP or user ID..."
                                value={search}
                                onChange={(e) => setSearch(e.target.value)}
                                className="h-9 w-full border-input bg-muted pl-10 text-sm text-foreground focus-visible:ring-primary"
                            />
                        </div>
                    </div>
                </div>

                {/* Remounting on a new filter set starts the feed over from the server's rows. */}
                <LiveRequestFeed
                    key={JSON.stringify([filters, period, from, to])}
                    projectId={currentProject?.id}
                    teamSlug={teamSlug}
                    projectSlug={projectSlug}
                    feedUrl={feed.url(routeArgs, {
                        query: { period, from, to, ...filters },
                    })}
                    initialRequests={initialRequests}
                    initialCursor={next_cursor}
                    hasFilters={hasFilters}
                />
            </div>
        </>
    );
}

function LiveRequestFeed({
    projectId,
    teamSlug,
    projectSlug,
    feedUrl,
    initialRequests,
    initialCursor,
    hasFilters,
}: {
    projectId?: number | string;
    teamSlug: string;
    projectSlug: string;
    feedUrl: string;
    initialRequests: LiveRequest[];
    initialCursor: string | null;
    hasFilters: boolean;
}) {
    const {
        requests,
        freshIds,
        canLoadOlder,
        loadOlder,
        loadingOlder,
        paused,
        setPaused,
        transport,
        failing,
    } = useLiveRequests({
        projectId,
        feedUrl,
        initialRequests,
        initialCursor,
    });

    const recordHref = (record: number) =>
        showRecord.url({
            current_team: teamSlug,
            project: projectSlug,
            record,
        });

    return (
        <div className="overflow-hidden rounded-lg border border-border bg-card shadow-2xl">
            <div className="flex flex-wrap items-center justify-between gap-3 border-b border-border bg-muted/30 px-4 py-3">
                <LiveStatus
                    paused={paused}
                    failing={failing}
                    transport={transport}
                    count={requests.length}
                />

                <Button
                    variant="outline"
                    size="sm"
                    onClick={() => setPaused(!paused)}
                >
                    {paused ? (
                        <>
                            <Play className="h-4 w-4" /> Resume
                        </>
                    ) : (
                        <>
                            <Pause className="h-4 w-4" /> Pause
                        </>
                    )}
                </Button>
            </div>

            {requests.length === 0 ? (
                <div className="p-12">
                    <EmptyState
                        title={
                            hasFilters
                                ? 'No Matching Requests'
                                : 'Waiting For Requests'
                        }
                        description={
                            hasFilters
                                ? 'Nothing in this period matches the filters yet. New matches will appear here as they arrive.'
                                : 'Every request your application handles will appear here the moment it is reported.'
                        }
                        icon={Radio}
                    />
                </div>
            ) : (
                <>
                    <Table>
                        <TableHeader className="bg-muted/30">
                            <TableRow className="border-border text-[10px] font-bold text-muted-foreground uppercase hover:bg-transparent">
                                <TableHead>Time</TableHead>
                                <TableHead>Method</TableHead>
                                <TableHead>Status</TableHead>
                                <TableHead>Path</TableHead>
                                <TableHead className="text-right">
                                    Duration
                                </TableHead>
                                <TableHead>User</TableHead>
                                <TableHead>IP</TableHead>
                                <TableHead className="w-[50px]"></TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {requests.map((request) => (
                                <TableRow
                                    key={request.id}
                                    onClick={() =>
                                        router.visit(recordHref(request.id))
                                    }
                                    className={cn(
                                        'group cursor-pointer border-border transition-colors duration-1000 hover:bg-muted/30',
                                        freshIds.has(request.id) &&
                                            'animate-in bg-emerald-500/10 duration-500 fade-in slide-in-from-top-1',
                                    )}
                                >
                                    <TableCell
                                        // Rendered in the viewer's timezone, which SSR cannot know.
                                        suppressHydrationWarning
                                        className="font-mono text-xs whitespace-nowrap text-muted-foreground"
                                        title={new Date(
                                            request.created_at,
                                        ).toLocaleString()}
                                    >
                                        {new Date(
                                            request.created_at,
                                        ).toLocaleTimeString()}
                                    </TableCell>
                                    <TableCell
                                        className={cn(
                                            'text-[10px] font-bold uppercase',
                                            methodClass(request.method),
                                        )}
                                    >
                                        {request.method}
                                    </TableCell>
                                    <TableCell>
                                        <span
                                            className={cn(
                                                'inline-flex min-w-10 justify-center rounded px-1.5 py-0.5 font-mono text-[10px] font-bold ring-1 ring-transparent',
                                                statusClass(
                                                    request.status_code,
                                                ),
                                            )}
                                        >
                                            {request.status_code ?? '—'}
                                        </span>
                                    </TableCell>
                                    <TableCell className="max-w-[420px]">
                                        <div
                                            className="truncate font-mono text-xs text-foreground/90"
                                            title={request.path}
                                        >
                                            {request.path}
                                        </div>
                                        {request.route &&
                                            request.route !== request.path && (
                                                <div className="truncate font-mono text-[10px] text-muted-foreground">
                                                    {request.route}
                                                </div>
                                            )}
                                    </TableCell>
                                    <TableCell
                                        className={cn(
                                            'text-right font-mono text-xs',
                                            (request.duration ?? 0) >= 1_000_000
                                                ? 'font-bold text-orange-400'
                                                : 'text-foreground/90',
                                        )}
                                    >
                                        {request.duration === null
                                            ? '—'
                                            : formatMicroSeconds(
                                                  request.duration,
                                              )}
                                    </TableCell>
                                    <TableCell className="max-w-[180px] truncate text-xs">
                                        {request.user ? (
                                            <span
                                                className="text-foreground/90"
                                                title={`User ID ${request.user.id}`}
                                            >
                                                {request.user.name ??
                                                    `#${request.user.id}`}
                                            </span>
                                        ) : (
                                            <span className="text-muted-foreground">
                                                Guest
                                            </span>
                                        )}
                                    </TableCell>
                                    <TableCell className="font-mono text-xs whitespace-nowrap text-muted-foreground">
                                        {request.ip ?? '—'}
                                    </TableCell>
                                    <TableCell>
                                        <Link
                                            href={recordHref(request.id)}
                                            onClick={(e) => e.stopPropagation()}
                                        >
                                            <div className="rounded border border-border bg-muted p-1 transition-all group-hover:border-border">
                                                <ArrowUpRight className="h-3 w-3" />
                                            </div>
                                        </Link>
                                    </TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>

                    <div className="flex items-center justify-center border-t border-border p-4">
                        {canLoadOlder ? (
                            <Button
                                variant="outline"
                                size="sm"
                                onClick={loadOlder}
                                disabled={loadingOlder}
                            >
                                {loadingOlder && <Spinner />}
                                Load older requests
                            </Button>
                        ) : (
                            <span className="text-xs text-muted-foreground">
                                {requests.length >= MAX_ROWS
                                    ? `Showing the latest ${MAX_ROWS.toLocaleString('en-US')} requests. Narrow the filters or period to see older ones.`
                                    : 'No older requests in the selected period.'}
                            </span>
                        )}
                    </div>
                </>
            )}
        </div>
    );
}

function LiveStatus({
    paused,
    failing,
    transport,
    count,
}: {
    paused: boolean;
    failing: boolean;
    transport: 'websocket' | 'polling';
    count: number;
}) {
    const [label, detail, dotClass, pulsing] = failing
        ? [
              'Reconnecting',
              'The last update failed, retrying',
              'bg-red-500',
              false,
          ]
        : paused
          ? [
                'Paused',
                'New requests resume when you press play',
                'bg-amber-500',
                false,
            ]
          : transport === 'websocket'
            ? [
                  'Live',
                  'Streaming every request as it arrives',
                  'bg-emerald-500',
                  true,
              ]
            : [
                  'Live',
                  `Checking for new requests every ${POLL_INTERVAL_MS / 1000}s`,
                  'bg-sky-500',
                  true,
              ];

    return (
        <div className="flex items-center gap-3">
            <span className="relative flex h-2.5 w-2.5">
                {pulsing && (
                    <span
                        className={cn(
                            'absolute inline-flex h-full w-full animate-ping rounded-full opacity-60',
                            dotClass,
                        )}
                    />
                )}
                <span
                    className={cn(
                        'relative inline-flex h-2.5 w-2.5 rounded-full',
                        dotClass,
                    )}
                />
            </span>
            <span className="text-xs font-bold tracking-widest text-foreground uppercase">
                {label}
            </span>
            <span className="text-xs text-muted-foreground">
                {detail} · {formatCompactNumber(count)} shown
            </span>
        </div>
    );
}

LiveRequests.layout = (page: any) => (
    <AppLayout
        children={page}
        breadcrumbs={[
            { title: 'Requests', href: '#' },
            { title: 'Live', href: '#' },
        ]}
    />
);
