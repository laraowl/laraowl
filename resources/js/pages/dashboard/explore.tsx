import { Head, Link, router, usePage } from '@inertiajs/react';
import {
    AlertCircle,
    ArrowUpRight,
    ChevronLeft,
    ChevronRight,
    Clock,
    Database,
    FileText,
    HardDrive,
    Inbox,
    Layers,
    Search,
    Tags,
    X,
} from 'lucide-react';
import { NoticeList } from '@/components/alert-inbox';
import type { Notice } from '@/components/alert-inbox';
import { CloudPromotion } from '@/components/cloud-promotion';
import { EmptyState } from '@/components/empty-state';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { useHydrated } from '@/hooks/use-hydrated';
import { displayTime, useDisplayZone } from '@/lib/display-time';
import { appendMonitoringQuery } from '@/lib/monitoring-query';
import type { MonitoringQuery } from '@/lib/monitoring-query';
import { cn } from '@/lib/utils';

const titles = {
    search: 'Global search',
    storage: 'Storage analytics',
    events: 'Custom events',
    inbox: 'Alert inbox',
};
type Item = {
    id: number;
    type: string;
    title: string;
    time: string;
    trace?: string;
    properties?: Record<string, unknown>;
};
type StorageRow = {
    type: string;
    entries: number;
    bytes: number;
    largest: number;
};
type Page<T> = {
    data: T[];
    from: number | null;
    to: number | null;
    next_page_url: string | null;
    prev_page_url: string | null;
};
type Props =
    | {
          mode: 'inbox';
          results: Page<Notice>;
          unread: number;
          onlyUnread: boolean;
      }
    | { mode: 'storage'; storage: StorageRow[]; retention?: number }
    | {
          mode: 'events' | 'search';
          filters: MonitoringQuery & { q?: string };
          results?: Page<Item>;
          issues?: { issue_number: number; title: string; status: string }[];
      };

function size(value: number) {
    const unit = Math.min(4, Math.floor(Math.log2(Math.max(1, value)) / 10));

    return (
        (value / 1024 ** unit).toLocaleString('en-US', {
            maximumFractionDigits: 2,
        }) +
        ' ' +
        ['B', 'KiB', 'MiB', 'GiB', 'TiB'][unit]
    );
}

const panel = 'overflow-hidden rounded-lg border border-border bg-card';
const heading =
    'flex items-center gap-2 font-bold text-foreground [&_svg]:size-4 [&_svg]:text-muted-foreground';
const columns =
    'bg-muted/30 [&_th]:text-[10px] [&_th]:font-bold [&_th]:text-muted-foreground [&_th]:uppercase';
const rowStyle = 'group border-border font-mono text-xs hover:bg-muted/30';

function Pager({ page }: { page: Page<unknown> }) {
    if (!page.prev_page_url && !page.next_page_url) {
        return null;
    }

    return (
        <nav
            aria-label="Pagination"
            className="flex items-center justify-between gap-2 border-t border-border px-4 py-3"
        >
            <span className="text-[10px] font-bold tracking-widest text-muted-foreground uppercase">
                {page.from && 'Showing ' + page.from + ' – ' + page.to}
            </span>
            <div className="flex gap-1">
                {page.prev_page_url && (
                    <Button
                        asChild
                        size="sm"
                        variant="ghost"
                        className="text-xs"
                    >
                        <Link href={page.prev_page_url}>
                            <ChevronLeft /> Previous
                        </Link>
                    </Button>
                )}
                {page.next_page_url && (
                    <Button
                        asChild
                        size="sm"
                        variant="ghost"
                        className="text-xs"
                    >
                        <Link href={page.next_page_url}>
                            Next <ChevronRight />
                        </Link>
                    </Button>
                )}
            </div>
        </nav>
    );
}

function Storage({
    rows,
    retention,
}: {
    rows: StorageRow[];
    retention?: number;
}) {
    const total = rows.reduce((sum, row) => sum + Number(row.bytes), 0);
    const count = rows.reduce((sum, row) => sum + Number(row.entries), 0);
    const cards = [
        {
            label: 'Payload size',
            value: size(total),
            icon: HardDrive,
            color: 'text-blue-500',
        },
        {
            label: 'Records',
            value: count.toLocaleString('en-US'),
            icon: Layers,
            color: 'text-emerald-500',
        },
        {
            label: 'Retention',
            value: retention ? retention + ' days' : 'No expiry',
            icon: Clock,
            color: 'text-orange-500',
        },
    ];

    return (
        <>
            <div className="grid grid-cols-2 gap-4 sm:grid-cols-3">
                {cards.map(({ label, value, icon: Icon, color }) => (
                    <Card
                        key={label}
                        className="border-border bg-card first:col-span-2 sm:first:col-span-1"
                    >
                        <CardContent className="space-y-2">
                            <div className="flex items-center gap-2 text-[10px] font-bold tracking-widest text-muted-foreground uppercase">
                                <Icon className={cn('size-4', color)} />
                                {label}
                            </div>
                            <div className="text-xl font-bold tracking-tight tabular-nums md:text-3xl">
                                {value}
                            </div>
                        </CardContent>
                    </Card>
                ))}
            </div>
            <CloudPromotion placement="storage" />
            <section className="space-y-4">
                <h2 className={heading}>
                    <Database />
                    {rows.length} Record Types
                </h2>
                {rows.length ? (
                    <div className={panel}>
                        <Table className="max-lg:table-fixed">
                            <TableHeader
                                className={cn(columns, 'max-lg:sr-only')}
                            >
                                <TableRow className="hover:bg-transparent">
                                    <TableHead className="pl-5">
                                        Record type
                                    </TableHead>
                                    <TableHead className="text-right">
                                        Records
                                    </TableHead>
                                    <TableHead className="text-right">
                                        Size
                                    </TableHead>
                                    <TableHead className="text-right">
                                        Average
                                    </TableHead>
                                    <TableHead className="text-right">
                                        Largest
                                    </TableHead>
                                    <TableHead className="w-1/4 pr-5 text-right">
                                        Share
                                    </TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {rows.map((row) => {
                                    const share =
                                        (100 * row.bytes) / (total || 1);

                                    return (
                                        <TableRow
                                            key={row.type}
                                            className={cn(
                                                rowStyle,
                                                'max-lg:grid max-lg:grid-cols-[minmax(0,1fr)_auto] max-lg:items-center max-lg:gap-y-2 max-lg:p-4 max-lg:[&_td]:p-0',
                                            )}
                                        >
                                            <TableCell className="pl-5 font-medium max-lg:truncate">
                                                {row.type}
                                            </TableCell>
                                            <TableCell className="text-right max-lg:col-span-2 max-lg:row-start-2 max-lg:text-left max-lg:text-[11px] max-lg:text-muted-foreground">
                                                {Number(
                                                    row.entries,
                                                ).toLocaleString('en-US')}
                                                <span className="lg:hidden">
                                                    {' '}
                                                    records
                                                </span>
                                            </TableCell>
                                            <TableCell className="text-right font-bold max-lg:col-start-2 max-lg:row-start-1">
                                                {size(row.bytes)}
                                            </TableCell>
                                            <TableCell className="text-right text-muted-foreground max-lg:col-span-2 max-lg:text-left max-lg:text-[11px]">
                                                <span className="lg:hidden">
                                                    Avg{' '}
                                                </span>
                                                {size(row.bytes / row.entries)}
                                                <span className="lg:hidden">
                                                    {' '}
                                                    · Max {size(row.largest)}
                                                </span>
                                            </TableCell>
                                            <TableCell className="hidden text-right text-muted-foreground lg:table-cell">
                                                {size(row.largest)}
                                            </TableCell>
                                            <TableCell className="pr-5 max-lg:col-span-2">
                                                <div className="flex items-center justify-end gap-3">
                                                    <div className="h-1.5 min-w-20 flex-1 overflow-hidden rounded-full bg-muted">
                                                        <div
                                                            className="h-full rounded-full bg-blue-500"
                                                            style={{
                                                                width:
                                                                    share + '%',
                                                            }}
                                                        />
                                                    </div>
                                                    <span className="w-14 text-right">
                                                        {share > 0 &&
                                                        share < 0.1
                                                            ? '<0.1'
                                                            : share.toFixed(1)}
                                                        %
                                                    </span>
                                                </div>
                                            </TableCell>
                                        </TableRow>
                                    );
                                })}
                            </TableBody>
                        </Table>
                        <p className="border-t border-border px-5 py-3 text-xs text-muted-foreground">
                            Sizes include JSON payloads only. Indexes and
                            database overhead are excluded.
                        </p>
                    </div>
                ) : (
                    <EmptyState
                        icon={Database}
                        title="No stored records"
                        description="Select a longer time range to check for activity."
                    />
                )}
            </section>
        </>
    );
}

function Records({
    page,
    events,
    base,
    filters,
}: {
    page: Page<Item>;
    events: boolean;
    base: string;
    filters: MonitoringQuery;
}) {
    const displayZone = useDisplayZone();
    const hydrated = useHydrated();

    return (
        <section className="space-y-4">
            <h2 className={heading}>
                {events ? (
                    <>
                        <Tags />
                        Events
                    </>
                ) : (
                    <>
                        <FileText />
                        Matching records
                    </>
                )}
            </h2>
            <div className={panel}>
                {page.data.length ? (
                    <Table className="table-fixed">
                        <TableHeader className={columns}>
                            <TableRow className="hover:bg-transparent">
                                <TableHead className="pl-5">
                                    {events ? 'Event name' : 'Record'}
                                </TableHead>
                                <TableHead className="hidden w-[22%] lg:table-cell">
                                    Trace ID
                                </TableHead>
                                <TableHead className="hidden w-48 md:table-cell">
                                    Date
                                </TableHead>
                                <TableHead className="w-12">
                                    <span className="sr-only">Open</span>
                                </TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {page.data.map((item) => {
                                const href = appendMonitoringQuery(
                                    base + '/records/' + item.id,
                                    filters,
                                );
                                const trace = item.trace && (
                                    <Link
                                        className="block truncate font-mono text-[11px] text-muted-foreground hover:text-foreground hover:underline"
                                        href={
                                            base +
                                            '/insights?trace=' +
                                            encodeURIComponent(item.trace) +
                                            '#timeline'
                                        }
                                        title={item.trace}
                                    >
                                        {item.trace}
                                    </Link>
                                );
                                const time = (
                                    <time
                                        dateTime={item.time}
                                        className="text-[11px] text-muted-foreground"
                                    >
                                        {hydrated
                                            ? displayTime(
                                                  item.time,
                                                  displayZone,
                                                  'full',
                                              )
                                            : item.time.slice(0, 10)}
                                    </time>
                                );

                                return (
                                    <TableRow
                                        key={item.id}
                                        className={rowStyle}
                                    >
                                        <TableCell className="space-y-1 pl-5">
                                            <div className="flex items-center gap-2">
                                                {!events && (
                                                    <Badge
                                                        variant="secondary"
                                                        className="max-w-[40%] truncate font-sans text-[10px] uppercase"
                                                    >
                                                        {item.type}
                                                    </Badge>
                                                )}
                                                <Link
                                                    className="truncate font-medium hover:underline"
                                                    href={href}
                                                    title={item.title}
                                                >
                                                    {item.title}
                                                </Link>
                                            </div>
                                            <div className="md:hidden">
                                                {time}
                                            </div>
                                            {trace && (
                                                <div className="lg:hidden">
                                                    {trace}
                                                </div>
                                            )}
                                            {item.properties && (
                                                <details>
                                                    <summary className="w-fit cursor-pointer font-sans text-[11px] text-muted-foreground hover:text-foreground">
                                                        Properties (
                                                        {
                                                            Object.keys(
                                                                item.properties,
                                                            ).length
                                                        }
                                                        )
                                                    </summary>
                                                    <pre className="mt-2 max-h-60 overflow-auto rounded-md border border-border bg-muted/50 p-3 text-xs wrap-anywhere whitespace-pre-wrap">
                                                        {JSON.stringify(
                                                            item.properties,
                                                            null,
                                                            2,
                                                        )}
                                                    </pre>
                                                </details>
                                            )}
                                        </TableCell>
                                        <TableCell className="hidden lg:table-cell">
                                            {trace || '—'}
                                        </TableCell>
                                        <TableCell className="hidden md:table-cell">
                                            {time}
                                        </TableCell>
                                        <TableCell className="pr-5">
                                            <Link
                                                href={href}
                                                aria-label={
                                                    'Open record ' + item.id
                                                }
                                                className="inline-flex rounded border border-border bg-muted p-1"
                                            >
                                                <ArrowUpRight className="size-3" />
                                            </Link>
                                        </TableCell>
                                    </TableRow>
                                );
                            })}
                        </TableBody>
                    </Table>
                ) : (
                    <EmptyState
                        title={
                            events ? 'No events found' : 'No matching records'
                        }
                        icon={events ? Tags : Search}
                        description={
                            events
                                ? 'Adjust the filter or send a custom event with LaraowlClient::event().'
                                : 'Try a different search or a longer time range.'
                        }
                    />
                )}
                <Pager page={page} />
            </div>
        </section>
    );
}

function ExploreContent(props: Props) {
    const path = usePage().url.split(/[?#]/)[0];
    const base = path.slice(0, path.lastIndexOf('/'));

    if (props.mode === 'storage') {
        return <Storage rows={props.storage} retention={props.retention} />;
    }

    if (props.mode === 'inbox') {
        const { results, onlyUnread, unread } = props;

        return (
            <section className="space-y-4">
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <h2 className={heading}>
                        <Inbox />
                        {unread} unread
                    </h2>
                    <div className="flex gap-1 rounded-lg border border-border bg-muted p-1">
                        {[false, true].map((value) => (
                            <Link
                                key={String(value)}
                                href={value ? path + '?unread=1' : path}
                                className={cn(
                                    'rounded-md px-4 py-1.5 text-xs font-medium',
                                    value === onlyUnread
                                        ? 'border border-border bg-background shadow-sm'
                                        : 'text-muted-foreground',
                                )}
                            >
                                {value ? 'Unread' : 'All'}
                            </Link>
                        ))}
                    </div>
                </div>
                <div className={panel}>
                    {results.data.length ? (
                        <NoticeList
                            path={path}
                            items={results.data}
                            onRead={(item) =>
                                router.patch(
                                    path + '/' + item.id,
                                    { read: true },
                                    { preserveScroll: true },
                                )
                            }
                        />
                    ) : (
                        <EmptyState
                            icon={Inbox}
                            title={
                                onlyUnread ? 'All caught up' : 'No alerts yet'
                            }
                            description="Alerts from your project rules appear here. Read status is personal."
                        />
                    )}
                    <Pager page={results} />
                </div>
            </section>
        );
    }

    const { filters, issues, results } = props;
    const events = props.mode === 'events';
    const clean = appendMonitoringQuery(path, filters);

    return (
        <>
            <form
                className="flex items-center gap-2"
                key={filters.q}
                onSubmit={(e) => {
                    e.preventDefault();
                    const q = String(
                        new FormData(e.currentTarget).get('q') ?? '',
                    ).trim();
                    router.get(clean, q ? { q } : {});
                }}
            >
                <div className="relative min-w-0 flex-1">
                    <Search className="absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground" />
                    <Input
                        name="q"
                        aria-label={
                            events ? 'Filter by event name' : 'Search records'
                        }
                        className="border-input bg-muted pr-10 pl-10 text-sm"
                        maxLength={120}
                        required={!events}
                        defaultValue={filters.q ?? ''}
                        placeholder={
                            events
                                ? 'Filter by event name…'
                                : 'Search routes, SQL, messages, traces or users…'
                        }
                    />
                    {filters.q && (
                        <Link
                            href={clean}
                            aria-label="Clear search"
                            className="absolute top-1/2 right-3 -translate-y-1/2 text-muted-foreground"
                        >
                            <X className="size-4" />
                        </Link>
                    )}
                </div>
                <Button className="px-5 text-[11px] font-bold uppercase">
                    {events ? 'Filter' : 'Search'}
                </Button>
            </form>
            {!results && (
                <EmptyState
                    title="Search this project"
                    icon={Search}
                    description="Find records and issues by route, SQL or message. Use the full ID for a trace or user."
                />
            )}
            {!!issues?.length && (
                <section className="space-y-4">
                    <h2 className={heading}>
                        <AlertCircle />
                        Matching issues
                    </h2>
                    <div className={cn(panel, 'divide-y divide-border')}>
                        {issues.map((issue) => (
                            <Link
                                key={issue.issue_number}
                                className="flex items-center gap-3 px-5 py-3 text-xs hover:bg-muted/30"
                                href={appendMonitoringQuery(
                                    base + '/issues/' + issue.issue_number,
                                    filters,
                                )}
                            >
                                <Badge
                                    variant="secondary"
                                    className="text-[10px] uppercase"
                                >
                                    {issue.status}
                                </Badge>
                                <span className="min-w-0 flex-1 truncate font-mono">
                                    #{issue.issue_number} {issue.title}
                                </span>
                                <ArrowUpRight className="size-3.5" />
                            </Link>
                        ))}
                    </div>
                </section>
            )}
            {results && (
                <Records
                    page={results}
                    events={events}
                    base={base}
                    filters={filters}
                />
            )}
        </>
    );
}

export default function Explore(props: Props) {
    return (
        <>
            <Head title={titles[props.mode]} />
            <ExploreContent {...props} />
        </>
    );
}
Explore.layout = ({ mode }: Props) => ({
    breadcrumbs: [{ title: titles[mode], href: '#' }],
});
