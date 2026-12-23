import { Head, Link } from '@inertiajs/react';
import {
    AlertCircle,
    ArrowUpRight,
    Check,
    CheckCircle,
    ChevronDown,
    Clock,
    Workflow,
} from 'lucide-react';
import { EmptyState } from '@/components/empty-state';
import {
    duration,
    flowUrl,
    FlowTime,
    labels,
    RefreshFlows,
    Status,
} from '@/components/flow-run';
import type { FlowProps, Run } from '@/components/flow-run';
import { Pagination } from '@/components/pagination';
import { Card, CardContent } from '@/components/ui/card';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { cn } from '@/lib/utils';

type Props = FlowProps & {
    runs: { data: Run[]; total: number };
    counts: Record<string, number>;
};

function Summary({
    counts,
    total,
}: {
    counts: Props['counts'];
    total: number;
}) {
    const completed =
        Number(counts.completed ?? 0) + Number(counts.completed_late ?? 0);
    const active =
        Number(counts.waiting ?? 0) + Number(counts.awaiting_start ?? 0);
    const stats = [
        {
            title: 'Total runs',
            value: total,
            icon: Workflow,
            color: 'text-blue-500',
        },
        {
            title: 'Completed',
            value: completed,
            icon: CheckCircle,
            color: 'text-emerald-500',
        },
        {
            title: 'Pending',
            value: active,
            icon: Clock,
            color: 'text-violet-500',
        },
        {
            title: 'Needs review',
            value: total - completed - active,
            icon: AlertCircle,
            color: 'text-amber-500',
        },
    ];

    return (
        <div className="grid grid-cols-2 gap-3 sm:gap-4 lg:grid-cols-4">
            {stats.map(({ title, value, icon: Icon, color }) => (
                <Card
                    key={title}
                    className="border-border bg-card max-sm:rounded-2xl max-sm:py-4"
                >
                    <CardContent className="space-y-2 max-sm:px-4">
                        <div className="flex items-center gap-2 text-[10px] font-bold tracking-widest text-muted-foreground uppercase max-sm:tracking-wide">
                            <Icon className={cn('size-4 shrink-0', color)} />
                            {title}
                        </div>
                        <div className="text-2xl font-bold tabular-nums md:text-3xl">
                            {value.toLocaleString('en-US')}
                            {title === 'Completed' &&
                                Number(counts.completed_late) > 0 && (
                                    <span className="ml-2 text-xs font-medium text-amber-500">
                                        {counts.completed_late} late
                                    </span>
                                )}
                        </div>
                    </CardContent>
                </Card>
            ))}
        </div>
    );
}

export default function Flows({
    base,
    runs,
    counts,
    filters,
    deadlineMinutes,
    nowMs,
}: Props) {
    const total = Object.values(counts).reduce((sum, n) => sum + Number(n), 0);
    const state = filters.state ?? '';
    const statusUrl = (key: string) =>
        flowUrl(base, { ...filters, state: key, page: undefined });

    return (
        <>
            <Head title="Flows" />
            <Summary counts={counts} total={total} />
            <section className="space-y-4">
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <div className="space-y-1">
                        <h2 className="flex items-center gap-2 font-bold">
                            <Workflow className="size-4 text-muted-foreground" />
                            Fulfilment
                        </h2>
                        <p className="text-xs text-muted-foreground">
                            {runs.total.toLocaleString('en-US')}{' '}
                            {runs.total === 1 ? 'run' : 'runs'} ·{' '}
                            {deadlineMinutes} min deadline
                        </p>
                    </div>
                    <div className="flex items-center gap-2">
                        <DropdownMenu>
                            <DropdownMenuTrigger
                                aria-label="Filter by run status"
                                className="inline-flex h-8 items-center gap-2 rounded-full border border-border bg-muted px-3 text-xs font-semibold hover:bg-muted/70"
                            >
                                {state ? (labels[state] ?? state) : 'All runs'}
                                <ChevronDown className="size-3.5 text-muted-foreground" />
                            </DropdownMenuTrigger>
                            <DropdownMenuContent
                                align="end"
                                className="w-64 rounded-xl border border-border bg-card"
                            >
                                {['', ...Object.keys(counts).sort()].map(
                                    (key) => (
                                        <DropdownMenuItem asChild key={key}>
                                            <Link
                                                href={statusUrl(key)}
                                                preserveScroll
                                                className="flex items-center gap-2 rounded-md text-xs"
                                            >
                                                <Check
                                                    className={cn(
                                                        'size-3.5',
                                                        state !== key &&
                                                            'invisible',
                                                    )}
                                                />
                                                {key
                                                    ? (labels[key] ?? key)
                                                    : 'All runs'}
                                                <span className="ml-auto font-mono text-muted-foreground">
                                                    {key ? counts[key] : total}
                                                </span>
                                            </Link>
                                        </DropdownMenuItem>
                                    ),
                                )}
                            </DropdownMenuContent>
                        </DropdownMenu>
                        <RefreshFlows />
                    </div>
                </div>
                {!runs.data.length ? (
                    <EmptyState
                        icon={Workflow}
                        title="No runs in this view"
                        description={
                            state
                                ? 'Choose a different run status or time range.'
                                : 'Try a longer time range or send a fulfilment event to /api/flows/events.'
                        }
                        action={
                            state || filters.page
                                ? { label: 'All runs', href: statusUrl('') }
                                : undefined
                        }
                    />
                ) : (
                    <div className="overflow-hidden rounded-lg border border-border bg-card">
                        <Table className="table-fixed">
                            <TableHeader className="bg-muted/30 [&_th]:text-[10px] [&_th]:font-bold [&_th]:text-muted-foreground [&_th]:uppercase">
                                <TableRow className="hover:bg-transparent">
                                    <TableHead className="pl-4 sm:pl-6">
                                        Run ID
                                    </TableHead>
                                    <TableHead className="w-[42%] md:w-[25%] xl:w-[21%]">
                                        Status
                                    </TableHead>
                                    <TableHead className="hidden w-[16%] md:table-cell">
                                        Last step
                                    </TableHead>
                                    <TableHead className="hidden w-[14%] xl:table-cell">
                                        Next owner
                                    </TableHead>
                                    <TableHead className="hidden w-28 text-right sm:table-cell">
                                        Duration
                                    </TableHead>
                                    <TableHead className="hidden w-48 text-right lg:table-cell">
                                        Started
                                    </TableHead>
                                    <TableHead className="w-11 sm:w-14">
                                        <span className="sr-only">Details</span>
                                    </TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {runs.data.map((run) => {
                                    const href = flowUrl(
                                        base + '/' + run.id,
                                        filters,
                                    );

                                    return (
                                        <TableRow
                                            key={run.id}
                                            className="group border-border font-mono text-xs hover:bg-muted/30"
                                        >
                                            <TableCell className="pl-4 sm:pl-6">
                                                <Link
                                                    href={href}
                                                    className="block truncate font-medium hover:underline"
                                                    title={run.run_key}
                                                >
                                                    {run.run_key}
                                                </Link>
                                                <div className="mt-1 truncate font-sans text-[10px] tracking-wide text-muted-foreground uppercase">
                                                    {run.environment}
                                                </div>
                                                <div className="mt-1 whitespace-normal lg:hidden">
                                                    <FlowTime
                                                        ms={run.start_ms}
                                                    />
                                                </div>
                                            </TableCell>
                                            <TableCell className="max-sm:px-0">
                                                <Status state={run.state} />
                                                <div className="mt-1 text-[11px] text-muted-foreground sm:hidden">
                                                    {duration(run, nowMs)}
                                                </div>
                                            </TableCell>
                                            <TableCell className="hidden truncate capitalize md:table-cell">
                                                {run.step ?? '—'}
                                            </TableCell>
                                            <TableCell className="hidden truncate text-muted-foreground xl:table-cell">
                                                {run.next_owner ?? '—'}
                                            </TableCell>
                                            <TableCell className="hidden text-right sm:table-cell">
                                                {duration(run, nowMs)}
                                            </TableCell>
                                            <TableCell className="hidden text-right lg:table-cell">
                                                <FlowTime ms={run.start_ms} />
                                            </TableCell>
                                            <TableCell className="pl-1 sm:pr-6">
                                                <Link
                                                    href={href}
                                                    aria-label={
                                                        'View run ' +
                                                        run.run_key
                                                    }
                                                    className="inline-flex rounded border border-border bg-muted p-1 transition-colors group-hover:text-foreground"
                                                >
                                                    <ArrowUpRight className="size-3" />
                                                </Link>
                                            </TableCell>
                                        </TableRow>
                                    );
                                })}
                            </TableBody>
                        </Table>
                        <div className="overflow-x-auto">
                            <Pagination meta={runs} />
                        </div>
                    </div>
                )}
            </section>
        </>
    );
}
Flows.layout = { breadcrumbs: [{ title: 'Flows', href: '#' }] };
