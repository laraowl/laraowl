import { displayTime, useDisplayZone } from '@/lib/display-time';
import { Head, Link, usePage } from '@inertiajs/react';
import { Search, Globe, ArrowUpRight } from 'lucide-react';
import { EmptyRows } from '@/components/empty-state';
import { Pagination } from '@/components/pagination';
import { Badge } from '@/components/ui/badge';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { useHistoryFilter } from '@/hooks/use-history-filter';
import AppLayout from '@/layouts/app-layout';
import { formatMicroSeconds, formatCompactNumber } from '@/lib/utils';
import { show as showRecord } from '@/routes/records';

export default function RequestDetails({
    hash,
    meta,
    records,
}: {
    hash: string;
    meta: any;
    records: any;
}) {
    const displayZone = useDisplayZone();
    const { props }: any = usePage();
    const { search, setSearch, term, visible } = useHistoryFilter(records.data);
    const teamSlug = props.current_team?.slug || props.currentTeam?.slug;
    const projectSlug =
        props.current_project?.slug || props.currentProject?.slug;

    const path = meta?.route_path || meta?.path || '/';
    const method = meta?.method || 'GET';
    const recordHref = (record: number) =>
        showRecord.url(
            {
                current_team: teamSlug,
                project: projectSlug,
                record,
            },
            { mergeQuery: {} },
        );

    const getStatusColor = (status: number) => {
        if (status >= 500) {
            return 'bg-red-500 text-foreground font-bold px-2 py-0.5 rounded text-[10px]';
        }

        if (status >= 400) {
            return 'bg-orange-500 text-foreground font-bold px-2 py-0.5 rounded text-[10px]';
        }

        return 'bg-emerald-500 text-foreground font-bold px-2 py-0.5 rounded text-[10px]';
    };

    const getMethodColor = (m: string) => {
        switch (m?.toUpperCase()) {
            case 'POST':
                return 'bg-emerald-500/20 text-emerald-400 border-emerald-500/30';
            case 'GET':
                return 'bg-blue-500/20 text-blue-400 border-blue-500/30';
            default:
                return 'bg-muted text-foreground border-border';
        }
    };

    return (
        <>
            <Head title={`Details: ${method} ${path}`} />

            <div className="min-w-0 space-y-8 wrap-anywhere">
                {/* Endpoint Info Banner */}
                <div className="flex flex-wrap items-center gap-3 rounded-lg border border-border bg-card p-4">
                    <Badge
                        variant="outline"
                        className={`text-[10px] font-bold uppercase ${getMethodColor(method)} border`}
                    >
                        {method}
                    </Badge>
                    <h1 className="font-mono text-lg font-bold tracking-tight text-foreground">
                        {path}
                    </h1>
                    <div className="ml-auto max-w-full rounded bg-muted px-2 py-1 font-mono text-[10px] break-all text-muted-foreground">
                        HASH: {hash}
                    </div>
                </div>

                {/* Individual Logs Table */}
                <div className="space-y-4">
                    <div className="flex flex-wrap items-center justify-between gap-3">
                        <div className="flex items-center gap-2 font-bold text-foreground">
                            <Globe className="h-4 w-4 text-muted-foreground" />
                            <span>
                                {formatCompactNumber(records.total)} Occurrences
                            </span>
                        </div>
                        <div className="relative w-full sm:w-64">
                            <Search className="absolute top-2.5 left-2.5 h-4 w-4 text-muted-foreground" />
                            <input
                                className="w-full rounded-md border border-border bg-muted py-1.5 pl-8 text-sm"
                                type="search"
                                aria-label="Filter this page"
                                placeholder="Filter this page"
                                value={search}
                                onChange={(event) =>
                                    setSearch(event.target.value)
                                }
                            />
                        </div>
                    </div>

                    <div className="overflow-hidden rounded-lg border border-border bg-card shadow-2xl">
                        <Table>
                            <TableHeader className="bg-muted/30">
                                <TableRow className="border-border hover:bg-transparent">
                                    <TableHead className="text-[10px] font-bold text-muted-foreground uppercase">
                                        Date
                                    </TableHead>
                                    <TableHead className="text-right text-[10px] font-bold text-muted-foreground uppercase">
                                        Status
                                    </TableHead>
                                    <TableHead className="text-right text-[10px] font-bold text-muted-foreground uppercase">
                                        Duration
                                    </TableHead>
                                    <TableHead className="w-[50px]"></TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {!visible.length && (
                                    <EmptyRows filtered={!!term} />
                                )}
                                {visible.map((record: any) => (
                                    <TableRow
                                        key={record.id}
                                        className="group border-border transition-colors hover:bg-muted/30"
                                    >
                                        <TableCell className="font-mono text-xs text-muted-foreground">
                                            {displayTime(
                                                record.created_at,
                                                displayZone,
                                                'full',
                                            )}{' '}
                                            {displayZone}
                                        </TableCell>
                                        <TableCell className="text-right">
                                            <span
                                                className={getStatusColor(
                                                    record.payload
                                                        .status_code ||
                                                        record.payload.status,
                                                )}
                                            >
                                                {record.payload.status_code ||
                                                    record.payload.status}
                                            </span>
                                        </TableCell>
                                        <TableCell className="text-right font-mono text-xs text-foreground/90">
                                            {formatMicroSeconds(
                                                record.payload.duration,
                                            )}
                                        </TableCell>
                                        <TableCell>
                                            <Link href={recordHref(record.id)}>
                                                <div className="rounded border border-border bg-muted p-1 transition-all group-hover:border-border">
                                                    <ArrowUpRight className="h-3 w-3" />
                                                </div>
                                            </Link>
                                        </TableCell>
                                    </TableRow>
                                ))}
                            </TableBody>
                        </Table>
                        <Pagination links={records.links} meta={records} />
                    </div>
                </div>
            </div>
        </>
    );
}

RequestDetails.layout = (page: any) => (
    <AppLayout
        children={page}
        breadcrumbs={[
            { title: 'Requests', href: '#' },
            { title: 'Details', href: '#' },
        ]}
    />
);
