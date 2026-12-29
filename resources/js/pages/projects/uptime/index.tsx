import { displayTime, instant, useDisplayZone } from '@/lib/display-time';
import { Head, Link, usePage } from '@inertiajs/react';
import {
    Activity as ActivityIcon,
    Clock,
    Globe,
    CheckCircle2,
    Timer,
    History,
    ChevronLeft,
    ChevronRight,
    RefreshCw,
} from 'lucide-react';

import { ActivityChart } from '@/components/activity-chart';
import { Pagination } from '@/components/pagination';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import {
    Table,
    TableHeader,
    TableHead,
    TableRow,
    TableBody,
    TableCell,
} from '@/components/ui/table';
import { useLiveReload } from '@/hooks/use-live-reload';
import AppLayout from '@/layouts/app-layout';

export default function UptimeIndex({ checks, uptime_stats, period }: any) {
    const displayZone = useDisplayZone();
    const { props }: any = usePage();
    const incidents: { start: number; end: number | null }[] = [];

    for (const check of [...(checks?.data ?? [])].reverse()) {
        const previous = incidents.at(-1);
        const at = instant(check.checked_at).getTime();

        if (check.status === 'down' && (!previous || previous.end !== null)) {
            incidents.push({ start: at, end: null });
        }

        if (check.status === 'up' && previous?.end === null) {
            previous.end = at;
        }
    }

    const currentProject = props.current_project || props.currentProject;

    useLiveReload(currentProject?.id);

    if (currentProject && !currentProject.uptime_monitoring_enabled) {
        return (
            <>
                <Head title={`Uptime - ${currentProject?.name}`} />

                <Card className="border-border bg-card p-12 shadow-2xl">
                    <div className="flex flex-col items-center justify-center gap-4 text-center">
                        <Globe className="size-12 text-muted-foreground/30" />
                        <div className="text-2xl font-black tracking-tighter text-foreground">
                            Uptime Monitoring Disabled
                        </div>
                        <p className="max-w-md text-[10px] font-black tracking-widest text-muted-foreground uppercase opacity-50">
                            Enable it under the project's general settings to
                            start checking availability again.
                        </p>
                    </div>
                </Card>
            </>
        );
    }

    return (
        <>
            <Head title={`Uptime - ${currentProject?.name}`} />

            {/* Stats Overview */}
            <div className="grid grid-cols-2 gap-3 md:grid-cols-3">
                <Card className="group relative gap-2 overflow-hidden border-border bg-card p-4 shadow-2xl md:p-5">
                    <div className="absolute top-0 right-0 p-4 opacity-5 transition-opacity group-hover:opacity-10">
                        <CheckCircle2 className="size-16 text-emerald-500" />
                    </div>
                    <div className="text-[10px] font-black tracking-widest text-muted-foreground uppercase opacity-50">
                        Availability
                    </div>
                    <div className="text-2xl font-black tracking-tighter text-foreground md:text-3xl">
                        {uptime_stats.total_checks
                            ? uptime_stats.uptime_percentage + '%'
                            : '—'}
                    </div>
                    <div className="flex items-center gap-2">
                        <div
                            className={`size-2 rounded-full ${uptime_stats.uptime_percentage > 99 ? 'animate-pulse bg-emerald-500' : 'bg-orange-500'}`}
                        ></div>
                        <span className="text-[10px] font-black tracking-widest text-muted-foreground uppercase">
                            {uptime_stats.total_checks
                                ? 'Checks in selected period'
                                : 'No checks in this period'}
                        </span>
                    </div>
                </Card>

                <Card className="group relative gap-2 overflow-hidden border-border bg-card p-4 shadow-2xl md:p-5">
                    <div className="absolute top-0 right-0 p-4 opacity-5 transition-opacity group-hover:opacity-10">
                        <Timer className="size-16 text-blue-500" />
                    </div>
                    <div className="text-[10px] font-black tracking-widest text-muted-foreground uppercase opacity-50">
                        Avg Response Time
                    </div>
                    <div className="text-2xl font-black tracking-tighter text-foreground md:text-3xl">
                        {uptime_stats.total_checks
                            ? Math.round(uptime_stats.avg_response_time) + 'ms'
                            : '—'}
                    </div>
                    <div className="flex items-center gap-2">
                        <Clock className="size-3 text-muted-foreground/50" />
                        <span className="text-[10px] font-black tracking-widest text-muted-foreground uppercase">
                            {period === 'custom'
                                ? 'Selected dates'
                                : 'Last ' + period}
                        </span>
                    </div>
                </Card>

                <Card className="group relative col-span-2 gap-2 overflow-hidden border-border bg-card p-4 shadow-2xl md:col-span-1 md:p-5">
                    <div className="absolute top-0 right-0 p-4 opacity-5 transition-opacity group-hover:opacity-10">
                        <RefreshCw className="size-16 text-primary" />
                    </div>
                    <div className="text-[10px] font-black tracking-widest text-muted-foreground uppercase opacity-50">
                        Last Check
                    </div>
                    <div className="text-xl font-black tracking-tight text-foreground">
                        {uptime_stats.last_check
                            ? displayTime(
                                  uptime_stats.last_check.checked_at,
                                  displayZone,
                                  'time',
                              )
                            : 'Never'}
                    </div>
                    <div className="flex items-center gap-2">
                        <Globe className="size-3 text-muted-foreground/50" />
                        <span className="text-[10px] font-black tracking-widest text-muted-foreground uppercase">
                            Global Node
                        </span>
                    </div>
                </Card>
            </div>

            {incidents.length > 0 && (
                <details className="max-h-36 overflow-auto rounded-lg border bg-card p-3 text-sm">
                    <summary className="cursor-pointer">
                        Observed interruptions on this page ({incidents.length})
                    </summary>
                    {incidents.map(({ start, end }) => (
                        <p key={start} className="mt-2 text-muted-foreground">
                            {displayTime(start, displayZone, 'full')} ·{' '}
                            {end
                                ? Math.round((end - start) / 1000) +
                                  's to next healthy check'
                                : 'No recovery in these checks'}
                        </p>
                    ))}
                </details>
            )}
            {/* History Chart */}
            <Card className="gap-0 overflow-hidden border-border bg-card py-0 shadow-2xl">
                <div className="border-b border-border/50 px-5 py-3">
                    <div className="flex items-center gap-2 text-xs font-black tracking-widest text-foreground uppercase">
                        <ActivityIcon className="size-3.5 text-muted-foreground" />
                        Response Time History · Current page
                    </div>
                </div>
                <CardContent className="p-4">
                    <div className="h-32 w-full md:h-40">
                        <ActivityChart
                            metric="response"
                            rows={checks.data.slice().reverse()}
                            title="No response times recorded"
                            current={uptime_stats.avg_response_time}
                        />
                    </div>
                </CardContent>
            </Card>

            <CheckHistory checks={checks} />
        </>
    );
}

type Check = {
    id: number | string;
    checked_at: string;
    status: string;
    status_code: number | string | null;
    response_time: number | string | null;
    error?: string | null;
};

type CheckPage = {
    data: Check[];
    total: number;
    current_page: number;
    last_page: number;
    prev_page_url: string | null;
    next_page_url: string | null;
};

function resultLabel(check: Check) {
    const code = Number(check.status_code);

    if (code >= 500) {
        return 'Server error';
    }

    if (code === 429) {
        return 'Rate limited';
    }

    if (code === 404) {
        return 'Not found';
    }

    if (code === 403) {
        return 'Forbidden';
    }

    if (code >= 400) {
        return 'Client error';
    }

    if (code >= 300) {
        return 'Redirect';
    }

    if (code >= 200) {
        return 'Success';
    }

    const error = check.error ?? '';

    if (/timed? ?out|curl error 28\b/i.test(error)) {
        return 'Timeout';
    }

    if (/resolve host|curl error 6\b/i.test(error)) {
        return 'DNS failure';
    }

    if (/certificate|ssl|tls/i.test(error)) {
        return 'TLS error';
    }

    return check.status === 'down' ? 'No response' : '—';
}

function CheckHistory({ checks }: { checks: CheckPage }) {
    const displayZone = useDisplayZone();
    const peak = Math.max(
        1,
        ...checks.data.map((c) => Number(c.response_time) || 0),
    );
    const day = new Intl.DateTimeFormat('en-US', {
        timeZone: displayZone,
        month: 'short',
        day: 'numeric',
        year: 'numeric',
    });

    return (
        <section className="@container overflow-hidden rounded-lg border border-border bg-card shadow-2xl">
            <div className="flex flex-wrap items-center justify-between gap-2 border-b px-4 py-3">
                <h2 className="flex items-center gap-2 text-sm font-semibold tracking-tight">
                    <History className="size-4 text-muted-foreground" />
                    Check History
                    <span className="rounded-full bg-muted px-2 py-0.5 text-xs font-medium text-muted-foreground tabular-nums">
                        {checks.total.toLocaleString()}
                    </span>
                </h2>
                <span className="text-xs text-muted-foreground">
                    {day.resolvedOptions().timeZone}
                </span>
            </div>
            {checks.data.length === 0 ? (
                <div className="px-4 py-10 text-center">
                    <History className="mx-auto mb-3 size-6 text-muted-foreground" />
                    <p className="font-medium">
                        {checks.total
                            ? 'No checks on this page'
                            : 'No checks in this period'}
                    </p>
                    <p className="mt-1 text-xs text-muted-foreground">
                        {checks.total
                            ? 'Go back to an earlier page.'
                            : 'Try a wider time range or wait for the next check.'}
                    </p>
                </div>
            ) : (
                <div
                    key={checks.current_page}
                    role="region"
                    aria-label="Check history"
                    className="[&>[data-slot=table-container]]:max-h-[clamp(14rem,38dvh,23rem)]"
                >
                    <Table className="w-full text-left text-xs tabular-nums @lg:text-sm">
                        <caption className="sr-only">
                            Availability checks, newest first. Bars compare
                            response times on this page.
                        </caption>
                        <TableHeader className="sticky top-0 z-10 bg-card text-xs text-muted-foreground">
                            <TableRow className="border-border bg-muted/30 text-[10px] font-bold text-muted-foreground uppercase hover:bg-transparent [&>th]:h-10 [&>th]:px-2 @lg:[&>th]:px-3">
                                <TableHead scope="col">Checked at</TableHead>
                                <TableHead scope="col">Status</TableHead>
                                <TableHead
                                    scope="col"
                                    className="hidden @lg:table-cell"
                                >
                                    HTTP result
                                </TableHead>
                                <TableHead scope="col" className="text-right">
                                    Response
                                    <span className="hidden @lg:inline">
                                        {' '}
                                        time
                                    </span>
                                </TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody className="divide-y divide-border/60">
                            {checks.data.map((check) => {
                                const at = instant(check.checked_at);
                                const up = check.status === 'up';
                                const ms =
                                    check.response_time == null
                                        ? null
                                        : Number(check.response_time);
                                const code = Number(check.status_code) || null;
                                const result = resultLabel(check);

                                return (
                                    <TableRow
                                        key={check.id}
                                        className="border-border hover:bg-muted/30 [&>td]:p-2 @lg:[&>td]:px-3"
                                    >
                                        <TableCell>
                                            <time
                                                dateTime={check.checked_at}
                                                className="flex flex-col gap-0.5 @2xl:flex-row @2xl:items-center @2xl:gap-3"
                                            >
                                                <span className="font-mono font-medium">
                                                    {displayTime(
                                                        at,
                                                        displayZone,
                                                        'time',
                                                    )}
                                                </span>
                                                <span className="text-[11px] text-muted-foreground @lg:text-xs">
                                                    {day.format(at)}
                                                </span>
                                            </time>
                                        </TableCell>
                                        <TableCell>
                                            <span
                                                className={`inline-flex items-center gap-1.5 rounded-full px-2 py-0.5 text-xs font-medium ${up ? 'bg-emerald-500/10 text-emerald-700 dark:text-emerald-400' : 'bg-red-500/10 text-red-700 dark:text-red-400'}`}
                                            >
                                                <span className="size-1.5 rounded-full bg-current" />
                                                {up ? 'Up' : 'Down'}
                                            </span>
                                            <span className="mt-1 block text-[11px] text-muted-foreground @lg:hidden">
                                                {code ? 'HTTP ' + code : result}
                                            </span>
                                        </TableCell>
                                        <TableCell className="hidden @lg:table-cell">
                                            {code && (
                                                <span className="mr-2 font-mono">
                                                    {code}
                                                </span>
                                            )}
                                            <span className="text-xs text-muted-foreground">
                                                {result}
                                            </span>
                                        </TableCell>
                                        <TableCell className="text-right">
                                            {ms === null ? (
                                                '—'
                                            ) : (
                                                <div className="flex items-center justify-end gap-3">
                                                    <div
                                                        aria-hidden="true"
                                                        className="hidden h-1.5 w-24 overflow-hidden rounded-full bg-muted @2xl:block"
                                                    >
                                                        <div
                                                            className={`h-full rounded-full ${up ? 'bg-blue-500' : 'bg-red-500'}`}
                                                            style={{
                                                                width:
                                                                    (ms /
                                                                        peak) *
                                                                        100 +
                                                                    '%',
                                                            }}
                                                        />
                                                    </div>
                                                    <span className="min-w-16 font-mono whitespace-nowrap">
                                                        {ms.toLocaleString()}{' '}
                                                        <span className="text-xs text-muted-foreground">
                                                            ms
                                                        </span>
                                                    </span>
                                                </div>
                                            )}
                                        </TableCell>
                                    </TableRow>
                                );
                            })}
                        </TableBody>
                    </Table>
                </div>
            )}
            {checks.last_page > 1 && checks.data.length > 0 && (
                <div className="hidden @3xl:block">
                    <Pagination meta={checks} />
                </div>
            )}
            {checks.last_page > 1 && (
                <nav
                    aria-label="Check history pages"
                    className={`flex flex-wrap items-center justify-between gap-2 border-t px-3 py-2 text-xs text-muted-foreground ${checks.data.length ? '@3xl:hidden' : ''}`}
                >
                    <span className="tabular-nums">
                        Page {checks.current_page} of {checks.last_page}
                    </span>
                    <div className="flex gap-2">
                        {(
                            [
                                [checks.prev_page_url, 'Newer', ChevronLeft],
                                [checks.next_page_url, 'Older', ChevronRight],
                            ] as const
                        ).map(([url, label, Icon]) => (
                            <Button
                                key={label}
                                variant="outline"
                                size="sm"
                                disabled={!url}
                                asChild={!!url}
                            >
                                {url ? (
                                    <Link href={url} preserveScroll>
                                        <Icon />
                                        {label}
                                    </Link>
                                ) : (
                                    <span className="flex items-center gap-2">
                                        <Icon />
                                        {label}
                                    </span>
                                )}
                            </Button>
                        ))}
                    </div>
                </nav>
            )}
        </section>
    );
}

UptimeIndex.layout = (page: any) => {
    return (
        <AppLayout
            children={page}
            breadcrumbs={[{ title: 'Uptime Monitoring', href: '#' }]}
        />
    );
};
