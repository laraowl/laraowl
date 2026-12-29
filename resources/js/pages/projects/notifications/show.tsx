import { displayTime, useDisplayZone } from '@/lib/display-time';
import { Head, Link, usePage } from '@inertiajs/react';
import { ArrowUpRight, Bell } from 'lucide-react';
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
import AppLayout from '@/layouts/app-layout';
import { show as showRecord } from '@/routes/records';

export default function NotificationShow({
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
    const teamSlug = props.current_team?.slug || props.currentTeam?.slug;
    const projectSlug =
        props.current_project?.slug || props.currentProject?.slug;

    const notificationClass =
        meta?.notification_class || 'Unknown Notification';
    const channel = meta?.channel || 'UNKNOWN';
    const recordHref = (record: number) =>
        showRecord.url(
            {
                current_team: teamSlug,
                project: projectSlug,
                record,
            },
            { mergeQuery: {} },
        );

    return (
        <>
            <Head title={`Notification - ${notificationClass}`} />

            <div className="min-w-0 space-y-8 wrap-anywhere">
                {/* Header Section */}
                <div className="relative flex items-center gap-4 overflow-hidden rounded-lg border border-border bg-card p-6 shadow-2xl">
                    <div className="mb-3 text-right font-mono text-[10px] break-all text-muted-foreground">
                        HASH: {hash}
                    </div>
                    <div className="rounded-lg border border-border bg-muted p-3">
                        <Bell className="h-6 w-6 text-foreground" />
                    </div>
                    <div className="min-w-0 flex-1">
                        <h1
                            className="max-w-4xl truncate font-mono text-xl font-bold text-foreground"
                            title={notificationClass}
                        >
                            {notificationClass}
                        </h1>
                        <div className="mt-1 flex items-center gap-2">
                            <Badge
                                variant="outline"
                                className="border-border bg-muted text-[10px] font-bold text-foreground uppercase"
                            >
                                CHANNEL: {channel}
                            </Badge>
                        </div>
                    </div>
                </div>

                <div className="overflow-hidden rounded-lg border border-border bg-card shadow-2xl">
                    <Table>
                        <TableHeader className="bg-muted/30">
                            <TableRow className="border-border text-[10px] font-bold text-muted-foreground uppercase hover:bg-transparent">
                                <TableHead>Sent At</TableHead>
                                <TableHead>Status</TableHead>
                                <TableHead>Recipient</TableHead>
                                <TableHead className="w-[50px]"></TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {!records.data.length && <EmptyRows />}
                            {records.data.map((record: any) => (
                                <TableRow
                                    key={record.id}
                                    className="group border-border transition-colors hover:bg-muted/30"
                                >
                                    <TableCell className="font-mono text-xs text-muted-foreground">
                                        {displayTime(
                                            record.created_at,
                                            displayZone,
                                            'full',
                                        )}
                                    </TableCell>
                                    <TableCell>
                                        <Badge
                                            className={`text-[10px] font-bold uppercase ${record.payload.status === 'sent' ? 'bg-emerald-500/10 text-emerald-500' : 'bg-red-500/10 text-red-500'} border-none`}
                                        >
                                            {record.payload.status || 'N/A'}
                                        </Badge>
                                    </TableCell>
                                    <TableCell className="font-mono text-xs text-foreground/70">
                                        {record.payload.notifiable_id
                                            ? `ID: ${record.payload.notifiable_id}`
                                            : 'Generic'}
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
        </>
    );
}

NotificationShow.layout = (page: any) => (
    <AppLayout
        children={page}
        breadcrumbs={[
            { title: 'Notifications', href: '#' },
            { title: 'Details', href: '#' },
        ]}
    />
);
