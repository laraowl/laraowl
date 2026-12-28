import { Head, usePage, router } from '@inertiajs/react';
import {
    Search,
    ChevronDown,
    CircleDashed,
    CircleSlash,
    X,
    ShieldAlert,
    TrendingUp,
    CheckCircle,
    Clock,
    AlertCircle,
    LayoutGrid,
} from 'lucide-react';
import { useState, useEffect, useCallback } from 'react';

import { ActivityChart } from '@/components/activity-chart';
import { EmptyState } from '@/components/empty-state';
import { IssueTable } from '@/components/issue-table';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import {
    DropdownMenu,
    DropdownMenuTrigger,
    DropdownMenuContent,
    DropdownMenuItem,
} from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import { useLiveReload } from '@/hooks/use-live-reload';
import AppLayout from '@/layouts/app-layout';
import { formatCompactNumber } from '@/lib/utils';

export default function Issues({
    issues,
    filters,
    counts,
    team_members,
    performance,
}: {
    issues: any;
    filters: any;
    counts: any;
    team_members: any;
    performance: any;
}) {
    const { props }: any = usePage();
    const teamSlug = props.currentTeam?.slug || props.current_team?.slug;
    const currentProject = props.current_project || props.currentProject;
    const projectSlug =
        props.currentProject?.slug || props.current_project?.slug;

    const [search, setSearch] = useState(filters.search || '');

    useLiveReload(currentProject?.id);
    const [view, setView] = useState('exceptions'); // 'exceptions' or 'performance'

    const data = issues.data || [];
    const scope = usePage().url;
    const [selection, setSelection] = useState<{
        scope: string;
        ids: number[];
    }>({ scope, ids: [] });
    const chosen = scope === selection.scope ? selection.ids : [];
    const choose = (ids: number[]) => setSelection({ scope, ids });
    const [busy, setBusy] = useState(false);

    const numbers = chosen.filter((n) =>
        data.some((i: any) => i.issue_number === n),
    );
    const apply = (status: string) => {
        if (
            !numbers.length ||
            busy ||
            !window.confirm(
                'Set ' + numbers.length + ' selected issues to ' + status + '?',
            )
        ) {
            return;
        }

        setBusy(true);
        router.patch(
            '/' + teamSlug + '/' + projectSlug + '/issues/bulk-status',
            { numbers, status },
            {
                preserveScroll: true,
                onSuccess: () => choose([]),
                onFinish: () => setBusy(false),
            },
        );
    };
    const security = filters.type === 'security';

    const updateFilter = useCallback(
        (newFilters: any) => {
            router.get(
                `/${teamSlug}/${projectSlug}/issues`,
                {
                    ...filters,
                    ...newFilters,
                },
                {
                    preserveState: true,
                    replace: true,
                },
            );
        },
        [teamSlug, projectSlug, filters],
    );

    useEffect(() => {
        const timer = setTimeout(() => {
            if (search !== (filters.search || '')) {
                updateFilter({ search });
            }
        }, 500);

        return () => clearTimeout(timer);
    }, [search, filters.search, updateFilter]);

    return (
        <>
            <Head title="Issues" />

            <div className="mb-6 space-y-4">
                <div className="flex flex-col justify-between gap-4 lg:flex-row lg:items-center">
                    <div className="scrollbar-hide flex w-fit max-w-full items-center gap-2 overflow-x-auto rounded-lg border border-border bg-muted p-1">
                        <button
                            onClick={() => setView('exceptions')}
                            className={`flex-1 rounded-md px-4 py-1.5 text-xs font-medium whitespace-nowrap transition-all sm:flex-none ${view === 'exceptions' ? 'border border-border bg-background text-foreground shadow-sm' : 'text-muted-foreground hover:bg-muted'}`}
                        >
                            Issues
                        </button>
                        <button
                            onClick={() => setView('performance')}
                            className={`flex-1 rounded-md px-4 py-1.5 text-xs font-medium whitespace-nowrap transition-all sm:flex-none ${view === 'performance' ? 'border border-border bg-background text-foreground shadow-sm' : 'text-muted-foreground hover:bg-muted'}`}
                        >
                            Trends
                        </button>
                    </div>

                    {view === 'exceptions' && (
                        <div className="flex min-w-0 flex-wrap items-center gap-2">
                            <select
                                className="rounded-md border bg-background px-2 py-1 text-xs"
                                aria-label="Filter priority"
                                value={filters.priority || ''}
                                onChange={(e) =>
                                    updateFilter({
                                        priority: e.target.value || undefined,
                                    })
                                }
                            >
                                <option value="">All priorities</option>
                                {[
                                    'critical',
                                    'high',
                                    'medium',
                                    'low',
                                    'none',
                                ].map((level) => (
                                    <option key={level}>{level}</option>
                                ))}
                            </select>
                            <button
                                type="button"
                                aria-pressed={security}
                                onClick={() =>
                                    updateFilter({
                                        type: security ? undefined : 'security',
                                    })
                                }
                                className="inline-flex h-9 items-center gap-1.5 rounded-lg border px-3 text-xs font-medium text-muted-foreground transition-colors hover:bg-muted aria-pressed:border-primary/50 aria-pressed:bg-primary/10 aria-pressed:text-foreground"
                            >
                                <ShieldAlert className="size-3.5" />
                                Security
                            </button>
                            <div className="relative min-w-0 min-w-36 flex-1 lg:w-52 lg:flex-none">
                                <Search className="absolute top-1/2 left-3 h-4 w-4 -translate-y-1/2 text-muted-foreground" />
                                <Input
                                    maxLength={250}
                                    placeholder={
                                        security
                                            ? 'Search security issues…'
                                            : 'Search issues...'
                                    }
                                    value={search}
                                    onChange={(e) => setSearch(e.target.value)}
                                    className="h-9 w-full border-input bg-muted pl-10 text-sm text-foreground focus-visible:ring-primary"
                                />
                            </div>
                        </div>
                    )}
                </div>

                {view === 'exceptions' && (
                    <div className="scrollbar-hide flex w-fit max-w-full items-center gap-1 overflow-x-auto rounded-lg border border-border bg-muted p-1">
                        {[
                            'open',
                            'all',
                            'unassigned',
                            'mine',
                            'resolved',
                            'ignored',
                        ].map((status) => (
                            <button
                                key={status}
                                aria-pressed={filters.status === status}
                                title={
                                    status === 'mine'
                                        ? 'Open issues assigned to you'
                                        : status === 'unassigned'
                                          ? 'Open issues without an assignee'
                                          : undefined
                                }
                                onClick={() => updateFilter({ status })}
                                className={`rounded-md px-4 py-1.5 text-[11px] font-medium whitespace-nowrap capitalize transition-all sm:text-xs ${filters.status === status ? 'border border-border bg-background text-foreground shadow-sm' : 'text-muted-foreground hover:bg-muted'}`}
                            >
                                {status}
                                {counts[status] !== undefined && (
                                    <span className="ml-1 text-[10px] opacity-50">
                                        {formatCompactNumber(counts[status])}
                                    </span>
                                )}
                            </button>
                        ))}
                    </div>
                )}
            </div>

            <div className="flex flex-col gap-6">
                {view === 'exceptions' ? (
                    <div className="overflow-hidden rounded-xl border border-border bg-card shadow-2xl">
                        {data.length > 0 ? (
                            <>
                                {props.canBulkEdit && numbers.length > 0 && (
                                    <div className="flex flex-wrap items-center justify-between gap-2 border-b bg-muted/30 px-4 py-2 text-xs font-medium">
                                        <div className="flex items-center gap-2">
                                            <span
                                                role="status"
                                                className="flex items-center gap-2"
                                            >
                                                <span className="min-w-6 rounded-md bg-primary px-1.5 py-1 text-center text-primary-foreground tabular-nums">
                                                    {numbers.length}
                                                </span>
                                                selected
                                            </span>
                                            <button
                                                type="button"
                                                aria-label="Clear selection"
                                                title="Clear selection"
                                                disabled={busy}
                                                onClick={() => choose([])}
                                                className="grid size-7 cursor-pointer place-items-center rounded-md text-muted-foreground hover:bg-muted hover:text-foreground focus-visible:ring-2 focus-visible:ring-ring"
                                            >
                                                <X className="size-3.5" />
                                            </button>
                                        </div>
                                        <DropdownMenu>
                                            <DropdownMenuTrigger asChild>
                                                <button
                                                    type="button"
                                                    disabled={busy}
                                                    className="inline-flex h-8 cursor-pointer items-center gap-2 rounded-lg border border-border bg-background/60 px-3 shadow-xs transition-colors hover:bg-muted focus-visible:ring-2 focus-visible:ring-ring disabled:opacity-60"
                                                >
                                                    {busy
                                                        ? 'Updating…'
                                                        : 'Change status'}
                                                    <ChevronDown className="size-3.5 text-muted-foreground" />
                                                </button>
                                            </DropdownMenuTrigger>
                                            <DropdownMenuContent
                                                align="end"
                                                className="w-40"
                                            >
                                                <DropdownMenuItem
                                                    onSelect={() =>
                                                        apply('resolved')
                                                    }
                                                >
                                                    <CheckCircle className="size-4 text-emerald-500" />
                                                    Resolve
                                                </DropdownMenuItem>
                                                <DropdownMenuItem
                                                    onSelect={() =>
                                                        apply('ignored')
                                                    }
                                                >
                                                    <CircleSlash className="size-4" />
                                                    Ignore
                                                </DropdownMenuItem>
                                                <DropdownMenuItem
                                                    onSelect={() =>
                                                        apply('open')
                                                    }
                                                >
                                                    <CircleDashed className="size-4" />
                                                    Set open
                                                </DropdownMenuItem>
                                            </DropdownMenuContent>
                                        </DropdownMenu>
                                    </div>
                                )}
                                <IssueTable
                                    selection={
                                        props.canBulkEdit
                                            ? {
                                                  numbers,
                                                  busy,
                                                  togglePage: () =>
                                                      choose(
                                                          numbers.length ===
                                                              data.length
                                                              ? []
                                                              : data.map(
                                                                    (issue: {
                                                                        issue_number: number;
                                                                    }) =>
                                                                        issue.issue_number,
                                                                ),
                                                      ),
                                                  toggle: (n: number) =>
                                                      choose(
                                                          numbers.includes(n)
                                                              ? numbers.filter(
                                                                    (x) =>
                                                                        x !== n,
                                                                )
                                                              : [...numbers, n],
                                                      ),
                                              }
                                            : undefined
                                    }
                                    issues={issues}
                                    team_members={team_members}
                                />
                            </>
                        ) : (
                            <div className="p-12">
                                <EmptyState
                                    title={
                                        filters.search
                                            ? 'No matching issues'
                                            : filters.status === 'open'
                                              ? 'No open issues'
                                              : 'No issues in this view'
                                    }
                                    description={
                                        counts.all > 0
                                            ? filters.status === 'open'
                                                ? counts.resolved +
                                                  ' resolved · ' +
                                                  counts.ignored +
                                                  ' ignored'
                                                : 'Switch to All to see issues in every status.'
                                            : filters.search
                                              ? 'Try a different message or issue number.'
                                              : security
                                                ? 'No security issues in this view.'
                                                : 'No issues have been recorded for this project.'
                                    }
                                    icon={LayoutGrid}
                                />
                                <div className="mt-4 flex justify-center gap-4 text-sm font-medium text-primary">
                                    {counts.all > 0 &&
                                        filters.status !== 'all' && (
                                            <button
                                                onClick={() =>
                                                    updateFilter({
                                                        status: 'all',
                                                    })
                                                }
                                            >
                                                View all {counts.all} issues
                                            </button>
                                        )}
                                    {security && (
                                        <button
                                            onClick={() =>
                                                updateFilter({
                                                    type: undefined,
                                                })
                                            }
                                        >
                                            Show all types
                                        </button>
                                    )}
                                    {filters.search && (
                                        <button
                                            onClick={() => {
                                                setSearch('');
                                                updateFilter({ search: '' });
                                            }}
                                        >
                                            Clear search
                                        </button>
                                    )}
                                    {issues.current_page > 1 && (
                                        <button
                                            onClick={() =>
                                                updateFilter({ page: 1 })
                                            }
                                        >
                                            First page
                                        </button>
                                    )}
                                </div>
                            </div>
                        )}
                    </div>
                ) : (
                    <div className="space-y-6">
                        <div className="grid gap-4 md:grid-cols-2 lg:grid-cols-4">
                            <Card className="border-border bg-card">
                                <CardContent className="p-6">
                                    <div className="mb-4 flex items-center justify-between">
                                        <TrendingUp className="h-5 w-5 text-blue-500" />
                                        <span className="rounded-full bg-blue-500/10 px-2 py-0.5 text-[10px] font-bold text-blue-500">
                                            EFFICIENCY
                                        </span>
                                    </div>
                                    <div className="text-3xl font-bold text-foreground">
                                        {performance.resolution_rate}%
                                    </div>
                                    <div className="mt-1 text-[10px] font-bold tracking-widest text-muted-foreground uppercase">
                                        Resolution Rate
                                    </div>
                                </CardContent>
                            </Card>

                            <Card className="border-border bg-card">
                                <CardContent className="p-6">
                                    <div className="mb-4 flex items-center justify-between">
                                        <Clock className="h-5 w-5 text-orange-500" />
                                    </div>
                                    <div className="text-3xl font-bold text-foreground">
                                        {performance.avg_resolution_time}h
                                    </div>
                                    <div className="mt-1 text-[10px] font-bold tracking-widest text-muted-foreground uppercase">
                                        Avg Time to Resolve
                                    </div>
                                </CardContent>
                            </Card>

                            <Card className="border-border bg-card">
                                <CardContent className="p-6">
                                    <div className="mb-4 flex items-center justify-between">
                                        <CheckCircle className="h-5 w-5 text-emerald-500" />
                                    </div>
                                    <div className="text-3xl font-bold text-foreground">
                                        {formatCompactNumber(
                                            performance.total_resolved,
                                        )}
                                    </div>
                                    <div className="mt-1 text-[10px] font-bold tracking-widest text-muted-foreground uppercase">
                                        Total Resolved
                                    </div>
                                </CardContent>
                            </Card>

                            <Card className="border-border bg-card">
                                <CardContent className="p-6">
                                    <div className="mb-4 flex items-center justify-between">
                                        <AlertCircle className="h-5 w-5 text-red-500" />
                                    </div>
                                    <div className="text-3xl font-bold text-foreground">
                                        {formatCompactNumber(
                                            performance.open_issues,
                                        )}
                                    </div>
                                    <div className="mt-1 text-[10px] font-bold tracking-widest text-muted-foreground uppercase">
                                        Currently Open
                                    </div>
                                </CardContent>
                            </Card>
                        </div>

                        <Card className="overflow-hidden border-border bg-card shadow-2xl">
                            <CardHeader className="p-6 pb-0">
                                <CardTitle className="flex items-center gap-2 text-sm font-bold tracking-widest text-foreground uppercase">
                                    <TrendingUp className="h-4 w-4 text-muted-foreground" />
                                    Issues by last seen date · all time
                                </CardTitle>
                            </CardHeader>
                            <CardContent className="p-0">
                                <div className="mt-6 h-[300px] w-full px-4">
                                    <ActivityChart
                                        metric="issues"
                                        rows={performance.daily_trend}
                                        title="No matching issues"
                                    />
                                </div>
                            </CardContent>
                        </Card>
                    </div>
                )}
            </div>
        </>
    );
}

Issues.layout = (page: any) => (
    <AppLayout children={page} breadcrumbs={[{ title: 'Issues', href: '#' }]} />
);
