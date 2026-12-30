import { Head, usePage, Link } from '@inertiajs/react';

import {
    Activity as ActivityIcon,
    ArrowUpRight,
    AlertCircle,
    LayoutGrid,
    Users as UsersIcon,
    Plus,
    Settings2,
} from 'lucide-react';

import { ActivityChart } from '@/components/activity-chart';
import { ApplicationHealth } from '@/components/application-health';
import { CloudPromotion } from '@/components/cloud-promotion';
import { DependencyBanner } from '@/components/dependency-health';
import { SdkSetup, SdkSetupCard } from '@/components/sdk-setup';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { useLiveReload } from '@/hooks/use-live-reload';
import AppLayout from '@/layouts/app-layout';
import { displayTime, useDisplayZone } from '@/lib/display-time';
import { appendMonitoringQuery } from '@/lib/monitoring-query';
import { userMetadata } from '@/lib/user-metadata';
import { cn, formatMicroSeconds, formatCompactNumber } from '@/lib/utils';

type DashboardUser = {
    user_id?: string | number | null;
    user_identifier?: string | null;
    user_email?: string | null;
};

function UserIdentity({
    user,
    avatar = false,
}: {
    user: DashboardUser;
    avatar?: boolean;
}) {
    const id = String(user.user_id ?? '');
    const name = String(
        user.user_identifier || id || user.user_email || 'Guest',
    );
    const detail = userMetadata(name, user.user_email, id);
    const label =
        name === id && id.length > 18
            ? id.slice(0, 6) + '…' + id.slice(-4)
            : name;

    return (
        <>
            {avatar && (
                <div
                    aria-hidden="true"
                    className="flex size-10 shrink-0 items-center justify-center rounded-lg border border-border bg-muted text-xs font-black text-foreground uppercase"
                >
                    {name.slice(0, 1)}
                </div>
            )}
            <div className="min-w-0 flex-1">
                <div
                    title={name}
                    className="truncate text-sm font-black text-foreground"
                >
                    {label}
                </div>
                {detail && detail !== name && (
                    <div
                        title={detail}
                        className="truncate text-[11px] text-muted-foreground"
                    >
                        {detail}
                    </div>
                )}
            </div>
        </>
    );
}

export default function Dashboard({
    healthInsights,
    total_requests,
    request_breakdown,
    duration_stats,
    total_exceptions,
    timeSeries,
    exceptionTimeSeries,
    job_stats,
    impacted_users,
    active_users,
    auth_users_count,
    impacted_count,
    canManageProject,
    sdkSetup,
    uptime_status,
    period,
    from,
    to,
}: any) {
    const displayZone = useDisplayZone();
    const { props }: any = usePage();
    const currentProject = props.current_project || props.currentProject;
    const teamSlug = props.current_team?.slug || props.currentTeam?.slug;
    const projectSlug = currentProject?.slug;
    const monitoringHref = (path: string) =>
        appendMonitoringQuery(`/${teamSlug}/${projectSlug}/${path}`, {
            period,
            from,
            to,
        });

    const rangeLabel =
        period === 'custom'
            ? 'from ' + from + ' to ' + to
            : 'in the last ' + period;
    const uptimeEnabled = currentProject?.uptime_monitoring_enabled ?? true;

    useLiveReload(currentProject?.id);

    return (
        <>
            <Head title={`Dashboard - ${currentProject?.name}`} />

            <div className="animate-in space-y-12 duration-700 fade-in">
                <DependencyBanner
                    count={props.dependencyCount}
                    path={'/' + teamSlug + '/' + projectSlug}
                />
                <CloudPromotion placement="dashboard" />
                <section
                    aria-label="Service overview"
                    className={cn(
                        'grid grid-cols-1 items-stretch gap-6 lg:grid-cols-12',
                        total_requests > 0 && 'auto-rows-fr',
                    )}
                >
                    {/* Uptime Status */}
                    <Card className="relative overflow-hidden border-border bg-card shadow-2xl lg:col-span-4">
                        <div
                            className={`absolute top-0 right-0 h-24 w-24 translate-x-8 -translate-y-8 rounded-full opacity-20 blur-3xl ${
                                !uptimeEnabled
                                    ? 'bg-muted-foreground'
                                    : uptime_status?.current === 'up'
                                      ? 'bg-emerald-500'
                                      : 'bg-red-500'
                            }`}
                        />
                        <CardContent className="p-8">
                            <div className="mb-6 flex items-center justify-between">
                                <div className="text-[10px] font-black tracking-widest text-muted-foreground uppercase opacity-50">
                                    Availability
                                </div>
                                <Badge
                                    className={`h-5 gap-1.5 border-none px-2 text-[9px] font-black uppercase ${
                                        !uptimeEnabled
                                            ? 'bg-muted text-muted-foreground'
                                            : uptime_status?.current === 'up'
                                              ? 'bg-emerald-500/10 text-emerald-500'
                                              : uptime_status?.current ===
                                                  'down'
                                                ? 'bg-red-500/10 text-red-500'
                                                : 'bg-muted text-muted-foreground'
                                    }`}
                                >
                                    <span
                                        className={`size-1.5 rounded-full ${
                                            !uptimeEnabled
                                                ? 'bg-muted-foreground'
                                                : uptime_status?.current ===
                                                    'up'
                                                  ? 'animate-pulse bg-emerald-500'
                                                  : 'bg-red-500'
                                        }`}
                                    />
                                    {!uptimeEnabled
                                        ? 'Disabled'
                                        : uptime_status?.current ||
                                          'Monitoring...'}
                                </Badge>
                            </div>
                            <div className="mb-2 text-3xl font-black tracking-tighter text-foreground">
                                {!uptimeEnabled
                                    ? 'Monitoring Disabled'
                                    : uptime_status?.current === 'up'
                                      ? 'All Systems Operational'
                                      : uptime_status?.current === 'down'
                                        ? 'Service Disruption'
                                        : 'Awaiting Data'}
                            </div>
                            <p className="text-[10px] font-medium tracking-tight text-muted-foreground uppercase">
                                {!uptimeEnabled
                                    ? 'Enable uptime monitoring in project settings'
                                    : uptime_status?.last_check
                                      ? `Last check: ${displayTime(uptime_status.last_check, displayZone, 'time')}`
                                      : 'Configuring monitor...'}
                            </p>
                        </CardContent>
                    </Card>

                    {/* Dynamic Guide or Insights */}
                    {canManageProject && sdkSetup && total_requests === 0 ? (
                        <SdkSetupCard
                            hasKey={sdkSetup.hasKey}
                            serverUrl={sdkSetup.serverUrl}
                            settings={`/${teamSlug}/${projectSlug}/settings?tab=api`}
                        />
                    ) : total_requests === 0 ? (
                        <Card className="min-w-0 justify-center border-border bg-card/40 py-0 shadow-2xl lg:col-span-8">
                            <CardContent className="space-y-3 p-6">
                                <h3 className="text-sm font-bold">
                                    No requests in this time range
                                </h3>
                                {period !== '30d' && (
                                    <Link
                                        className="text-sm underline"
                                        href={`/${teamSlug}/${projectSlug}/dashboard?period=30d`}
                                    >
                                        View last 30 days
                                    </Link>
                                )}
                                {canManageProject && (
                                    <details className="text-sm">
                                        <summary className="cursor-pointer">
                                            Connect a service
                                        </summary>
                                        <SdkSetup />
                                        <Link
                                            className="underline"
                                            href={`/${teamSlug}/${projectSlug}/settings?tab=api`}
                                        >
                                            Manage ingest keys
                                        </Link>
                                    </details>
                                )}
                            </CardContent>
                        </Card>
                    ) : (
                        <Card className="min-w-0 justify-center overflow-hidden border-border bg-card py-0 shadow-2xl lg:col-span-8">
                            <ApplicationHealth
                                requests={Number(total_requests)}
                                insights={healthInsights}
                                errors={Number(request_breakdown.server_error)}
                                timed={Number(duration_stats.samples)}
                                p95={Number(duration_stats.p95)}
                                jobs={
                                    Number(job_stats?.processed ?? 0) +
                                    Number(job_stats?.failed ?? 0) +
                                    Number(job_stats?.released ?? 0)
                                }
                                failed={Number(job_stats?.failed)}
                                href={monitoringHref}
                                base={`/${teamSlug}/${projectSlug}`}
                                range={
                                    period === 'custom'
                                        ? from + ' – ' + to
                                        : 'Last ' + period
                                }
                            />
                        </Card>
                    )}
                </section>
                {/* Section: Activity */}
                <section className="space-y-4">
                    <div className="flex items-center justify-between">
                        <div className="flex items-center gap-2 text-xs font-black tracking-widest text-foreground uppercase">
                            <div className="rounded-md border border-border bg-muted p-1.5">
                                <ActivityIcon className="size-3.5 text-muted-foreground" />
                            </div>
                            Activity
                        </div>
                        <Button
                            asChild
                            variant="ghost"
                            size="sm"
                            className="h-8 gap-2 bg-muted text-[10px] font-black tracking-widest uppercase hover:bg-muted/80"
                        >
                            <Link href={monitoringHref('requests')}>
                                Requests <ArrowUpRight className="size-3" />
                            </Link>
                        </Button>
                    </div>

                    <div className="grid grid-cols-1 gap-6 lg:grid-cols-2">
                        {/* Requests Card */}
                        <Card className="group overflow-hidden border-border bg-card shadow-2xl">
                            <CardContent className="p-8">
                                <div className="mb-3 flex flex-wrap items-start justify-between gap-2">
                                    <div>
                                        <div className="mb-1 text-[10px] font-black tracking-widest text-muted-foreground uppercase opacity-50">
                                            Requests
                                        </div>
                                        <div className="text-4xl font-black tracking-tighter text-foreground">
                                            {formatCompactNumber(
                                                total_requests,
                                            )}
                                        </div>
                                    </div>
                                </div>
                                <div className="h-[190px] w-full">
                                    <ActivityChart
                                        metric="http"
                                        rows={timeSeries}
                                        title="No requests recorded"
                                        current={total_requests}
                                    />
                                </div>
                            </CardContent>
                        </Card>

                        {/* Duration Card */}
                        <Card className="group overflow-hidden border-border bg-card shadow-2xl">
                            <CardContent className="p-8">
                                <div className="mb-3 flex flex-wrap items-start justify-between gap-2">
                                    <div>
                                        <div className="mb-1 text-[10px] font-black tracking-widest text-muted-foreground uppercase opacity-50">
                                            Duration
                                        </div>
                                        <div className="text-4xl font-black tracking-tighter text-foreground">
                                            {formatMicroSeconds(
                                                duration_stats?.min,
                                            )}{' '}
                                            -{' '}
                                            {formatMicroSeconds(
                                                duration_stats?.max,
                                            )}
                                        </div>
                                    </div>
                                    <div className="flex gap-6">
                                        <div className="text-right">
                                            <div className="flex items-center justify-end gap-1.5">
                                                <span className="h-2 w-2 rounded-full bg-muted-foreground/30"></span>{' '}
                                                <span className="text-[10px] font-black tracking-tighter text-muted-foreground uppercase">
                                                    Avg
                                                </span>
                                            </div>
                                            <div className="text-lg font-black text-foreground">
                                                {formatMicroSeconds(
                                                    duration_stats?.avg,
                                                )}
                                            </div>
                                        </div>
                                        <div className="text-right">
                                            <div className="flex items-center justify-end gap-1.5">
                                                <span className="h-2 w-2 rounded-full bg-orange-500"></span>{' '}
                                                <span className="text-[10px] font-black tracking-tighter text-muted-foreground uppercase">
                                                    P95 ≈
                                                </span>
                                            </div>
                                            <div className="text-lg font-black text-foreground">
                                                {formatMicroSeconds(
                                                    duration_stats?.p95,
                                                )}
                                            </div>
                                        </div>
                                    </div>
                                </div>
                                <div className="h-[166px] w-full">
                                    <ActivityChart
                                        metric="duration"
                                        rows={timeSeries}
                                        title="No duration measurements"
                                        color="#f97316"
                                        current={duration_stats.avg / 1000}
                                    />
                                </div>
                            </CardContent>
                        </Card>
                    </div>
                </section>

                {/* Section: Application */}
                <section className="space-y-4">
                    <div className="flex items-center justify-between">
                        <div className="flex items-center gap-2 text-xs font-black tracking-widest text-foreground uppercase">
                            <div className="rounded-md border border-border bg-muted p-1.5">
                                <LayoutGrid className="size-3.5 text-muted-foreground" />
                            </div>
                            Application
                        </div>
                        <Button
                            asChild
                            variant="ghost"
                            size="sm"
                            className="h-8 gap-2 bg-muted text-[10px] font-black tracking-widest uppercase hover:bg-muted/80"
                        >
                            <Link href={monitoringHref('jobs')}>
                                Jobs <ArrowUpRight className="size-3" />
                            </Link>
                        </Button>
                    </div>

                    <div className="grid grid-cols-1 gap-6 lg:grid-cols-12">
                        {/* Exceptions Overview */}
                        <Card className="relative flex flex-col overflow-hidden border-border bg-card p-6 shadow-2xl lg:col-span-4">
                            <Badge className="mb-6 w-fit border-border bg-muted text-[9px] font-black tracking-widest text-muted-foreground">
                                EXCEPTIONS
                            </Badge>
                            <h3 className="mb-2 text-xl leading-tight font-black tracking-tight text-foreground">
                                {total_exceptions} exceptions reported{' '}
                                {rangeLabel}.
                            </h3>
                            <p className="text-xs font-medium text-muted-foreground">
                                Errors have impacted {impacted_count} users.
                            </p>

                            <div className="mt-auto pt-8">
                                <div className="mb-6 h-[165px] w-full">
                                    <ActivityChart
                                        metric="exceptions"
                                        current={total_exceptions}
                                        rows={exceptionTimeSeries ?? []}
                                        title="No exceptions recorded"
                                    />
                                </div>
                                <div className="mb-6 flex items-center gap-4 text-[9px] font-black tracking-widest text-muted-foreground/60 uppercase">
                                    <div className="flex items-center gap-1.5">
                                        <span className="size-1.5 rounded-full bg-muted-foreground/20"></span>{' '}
                                        {total_exceptions > 0
                                            ? 'Analyzing'
                                            : 'None recorded'}
                                    </div>
                                    <div className="flex items-center gap-1.5">
                                        <span className="size-1.5 rounded-full bg-red-500"></span>{' '}
                                        {total_exceptions} Unhandled
                                    </div>
                                </div>
                                <Button
                                    asChild
                                    variant="outline"
                                    className="ml-auto h-8 w-fit self-end border-border bg-muted px-4 text-[10px] font-black tracking-widest uppercase hover:bg-muted/50"
                                >
                                    <Link href={monitoringHref('exceptions')}>
                                        View
                                    </Link>
                                </Button>
                            </div>
                        </Card>

                        {/* Setup Thresholds */}
                        <Card className="group flex flex-col items-center justify-center border-dashed border-border bg-card p-6 text-center shadow-2xl transition-all hover:border-primary/50 lg:col-span-4">
                            <div className="mb-6 flex size-12 items-center justify-center rounded-xl border border-border bg-muted transition-transform group-hover:scale-110">
                                <Settings2 className="size-6 text-muted-foreground" />
                            </div>
                            <h3 className="mb-2 text-xl font-black tracking-tight text-foreground">
                                Setup thresholds
                            </h3>
                            <p className="mb-8 max-w-[200px] text-xs leading-relaxed text-muted-foreground">
                                Configure your performance thresholds to start
                                monitoring.
                            </p>
                            {canManageProject ? (
                                <Button asChild size="sm">
                                    <Link
                                        href={`/${teamSlug}/${projectSlug}/settings?tab=thresholds`}
                                    >
                                        <Plus className="size-3.5" /> Add
                                        Threshold
                                    </Link>
                                </Button>
                            ) : (
                                <span className="text-xs text-muted-foreground">
                                    Ask a project manager to configure
                                    thresholds.
                                </span>
                            )}
                        </Card>

                        {/* Jobs & Durations */}
                        <Card className="flex flex-col divide-y divide-border border-border bg-card shadow-2xl lg:col-span-4">
                            <div className="flex-1 p-6">
                                <div className="mb-6 flex items-center justify-between">
                                    <div className="text-[10px] font-black tracking-widest text-muted-foreground uppercase opacity-50">
                                        Jobs
                                    </div>
                                    <div className="flex flex-wrap justify-end gap-x-4 gap-y-2 text-[9px] font-black tracking-widest uppercase">
                                        <div className="flex items-center gap-1.5">
                                            <span className="size-1.5 rounded-full bg-red-500"></span>{' '}
                                            Failed{' '}
                                            <span className="ml-1 text-foreground">
                                                {job_stats?.failed || 0}
                                            </span>
                                        </div>
                                        <div className="flex items-center gap-1.5">
                                            <span className="size-1.5 rounded-full bg-emerald-500"></span>{' '}
                                            Processed{' '}
                                            <span className="ml-1 text-foreground">
                                                {job_stats?.processed || 0}
                                            </span>
                                        </div>
                                    </div>
                                </div>
                                <div className="text-3xl font-black tracking-tighter text-foreground">
                                    {job_stats?.total || 0}
                                </div>
                            </div>
                            <div className="flex-1 p-6">
                                <div className="mb-6 flex items-center justify-between">
                                    <div className="text-[10px] font-black tracking-widest text-muted-foreground uppercase opacity-50">
                                        Job Duration
                                    </div>
                                    <div className="flex gap-4 text-[9px] font-black tracking-widest uppercase">
                                        <div className="flex items-center gap-1.5">
                                            <span className="size-1.5 rounded-full bg-muted-foreground/30"></span>{' '}
                                            Avg{' '}
                                            <span className="ml-1 text-foreground">
                                                {formatMicroSeconds(
                                                    (job_stats?.avg_duration ||
                                                        0) * 1000,
                                                )}
                                            </span>
                                        </div>
                                    </div>
                                </div>
                                <div className="text-3xl font-black tracking-tighter text-foreground">
                                    {formatMicroSeconds(
                                        (job_stats?.avg_duration || 0) * 1000,
                                    )}
                                </div>
                            </div>
                        </Card>
                    </div>
                </section>

                {/* Section: Users */}
                <section className="@container space-y-4">
                    <div className="flex items-center justify-between">
                        <div className="flex items-center gap-2 text-xs font-black tracking-widest text-foreground uppercase">
                            <div className="rounded-md border border-border bg-muted p-1.5">
                                <UsersIcon className="size-3.5 text-muted-foreground" />
                            </div>
                            Users
                        </div>
                        <Button
                            asChild
                            variant="ghost"
                            size="sm"
                            className="h-8 gap-2 bg-muted text-[10px] font-black tracking-widest uppercase hover:bg-muted/80"
                        >
                            <Link href={monitoringHref('users')}>
                                Users <ArrowUpRight className="size-3" />
                            </Link>
                        </Button>
                    </div>

                    <div className="grid grid-cols-1 gap-6 @4xl:grid-cols-12">
                        {/* Impacted by Exceptions */}
                        <Card className="flex min-w-0 flex-col border-border bg-card p-6 shadow-2xl @4xl:col-span-4">
                            <Badge className="mb-6 w-fit border-border bg-muted text-[9px] font-black tracking-widest text-muted-foreground">
                                EXCEPTIONS
                            </Badge>
                            <h3 className="mb-8 text-xl leading-tight font-black tracking-tight text-foreground">
                                {impacted_count}{' '}
                                {impacted_count === 1 ? 'user' : 'users'}{' '}
                                impacted by exceptions {rangeLabel}.
                            </h3>

                            <div className="mb-8 space-y-2">
                                {impacted_users
                                    ?.slice(0, 1)
                                    .map((u: any, i: number) => (
                                        <div
                                            key={i}
                                            className="flex items-center gap-3 rounded-xl border border-border bg-muted/30 p-3 transition-colors hover:border-primary/30"
                                        >
                                            <UserIdentity user={u} avatar />
                                            <Badge className="gap-1 border-none bg-destructive/10 px-1.5 text-xs font-bold text-destructive tabular-nums">
                                                <AlertCircle className="size-2.5" />{' '}
                                                {formatCompactNumber(
                                                    u.error_count,
                                                )}
                                            </Badge>
                                        </div>
                                    ))}
                            </div>

                            <Button
                                asChild
                                variant="outline"
                                className="mt-auto ml-auto h-8 w-fit border-border bg-muted px-4 text-[10px] font-black tracking-widest uppercase hover:bg-muted/50"
                            >
                                <Link href={monitoringHref('users')}>View</Link>
                            </Button>
                        </Card>

                        {/* Most Active Users */}
                        <Card className="flex min-w-0 flex-col border-border bg-card p-6 shadow-2xl @4xl:col-span-4">
                            <Badge className="mb-6 w-fit border-border bg-muted text-[9px] font-black tracking-widest text-muted-foreground">
                                REQUESTS
                            </Badge>
                            <h3 className="mb-8 text-xl leading-tight font-black tracking-tight text-foreground">
                                Most active users {rangeLabel}.
                            </h3>

                            <div className="mb-8 space-y-2">
                                {active_users
                                    ?.slice(0, 3)
                                    .map((u: any, i: number) => (
                                        <div
                                            key={i}
                                            className="flex items-center gap-3 rounded-xl border-b border-border/50 p-3 transition-all last:border-none hover:bg-muted/30"
                                        >
                                            <UserIdentity user={u} />
                                            <div className="shrink-0 text-xs font-bold text-foreground tabular-nums">
                                                {formatCompactNumber(
                                                    u.request_count,
                                                )}
                                            </div>
                                        </div>
                                    ))}
                            </div>

                            <Button
                                asChild
                                variant="outline"
                                className="mt-auto ml-auto h-8 w-fit border-border bg-muted px-4 text-[10px] font-black tracking-widest uppercase hover:bg-muted/50"
                            >
                                <Link href={monitoringHref('users')}>View</Link>
                            </Button>
                        </Card>

                        {/* Auth vs Guest Charts */}
                        <div className="min-w-0 space-y-6 @4xl:col-span-4">
                            <Card className="border-border bg-card p-6 shadow-2xl">
                                <div className="mb-3 flex flex-wrap items-start justify-between gap-2">
                                    <div>
                                        <div className="mb-1 text-[9px] font-black tracking-widest text-muted-foreground uppercase opacity-50">
                                            Authenticated Users
                                        </div>
                                        <div className="text-2xl font-black tracking-tighter text-foreground">
                                            {formatCompactNumber(
                                                auth_users_count,
                                            )}
                                        </div>
                                    </div>
                                </div>
                                <div className="h-[166px] w-full">
                                    <ActivityChart
                                        metric="users"
                                        rows={timeSeries}
                                        title="No active users"
                                        current={auth_users_count}
                                    />
                                </div>
                            </Card>

                            <Card className="border-border bg-card p-6 shadow-2xl">
                                <div className="mb-3 flex flex-wrap items-start justify-between gap-2">
                                    <div>
                                        <div className="mb-1 text-[9px] font-black tracking-widest text-muted-foreground uppercase opacity-50">
                                            Requests
                                        </div>
                                        <div className="text-2xl font-black tracking-tighter text-foreground">
                                            {formatCompactNumber(
                                                total_requests,
                                            )}
                                        </div>
                                    </div>
                                </div>
                                <div className="h-[190px] w-full">
                                    <ActivityChart
                                        metric="audience"
                                        rows={timeSeries}
                                        title="No requests recorded"
                                        current={total_requests}
                                    />
                                </div>
                            </Card>
                        </div>
                    </div>
                </section>
            </div>
        </>
    );
}

Dashboard.layout = (page: any) => (
    <AppLayout
        children={page}
        breadcrumbs={[{ title: 'Dashboard', href: '#' }]}
    />
);
