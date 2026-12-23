import { Head, Link } from '@inertiajs/react';
import {
    AlertCircle,
    ArrowLeft,
    ArrowUpRight,
    History,
    ListTree,
    Workflow,
} from 'lucide-react';
import {
    duration,
    flowUrl,
    FlowTime,
    RefreshFlows,
    Status,
} from '@/components/flow-run';
import type { FlowProps, Run } from '@/components/flow-run';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { appendMonitoringQuery } from '@/lib/monitoring-query';

type Step = {
    id: number;
    service: string;
    step: string;
    occurred_ms: number;
    attempt: number;
    record_id: number | null;
    trace_hex: string | null;
    release_name: string | null;
};
type Props = FlowProps & {
    selected: Run & {
        definition: string;
        deadline_ms: number | null;
        attempt: number;
    };
    events: Step[];
    observations: { kind: string; time: number }[];
};

const heading =
    'flex items-center gap-2 font-bold text-foreground [&_svg]:size-4 [&_svg]:text-muted-foreground';

export default function FlowDetails({
    base,
    filters,
    selected: run,
    events,
    observations,
    nowMs,
    deadlineMinutes,
}: Props) {
    const project = base.slice(0, base.lastIndexOf('/'));
    const fields = [
        ['Duration', duration(run, nowMs)],
        ['Next owner', run.next_owner ?? '—'],
        ['Highest attempt', run.attempt],
        ['Deadline', <FlowTime key="deadline" ms={run.deadline_ms} />],
    ] as const;

    return (
        <>
            <Head title={run.run_key + ' · Flows'} />
            <div className="space-y-4">
                <div className="flex items-center justify-between gap-3">
                    <Button
                        asChild
                        variant="outline"
                        size="sm"
                        className="text-xs"
                    >
                        <Link href={flowUrl(base, filters)}>
                            <ArrowLeft />
                            Back to runs
                        </Link>
                    </Button>
                    <RefreshFlows />
                </div>
                <Card className="border-border bg-card">
                    <CardContent className="space-y-5">
                        <div className="flex flex-wrap items-center justify-between gap-3">
                            <div className="min-w-0 space-y-1">
                                <div className="flex flex-wrap items-center gap-2 text-[10px] font-bold tracking-widest text-muted-foreground uppercase">
                                    <Workflow className="size-4" />
                                    {run.definition} · {run.environment} ·{' '}
                                    {deadlineMinutes} min deadline
                                </div>
                                <h1 className="font-mono text-lg font-bold break-all">
                                    {run.run_key}
                                </h1>
                            </div>
                            <Status state={run.state} />
                        </div>
                        <dl className="grid grid-cols-2 gap-5 border-t border-border pt-5 lg:grid-cols-4">
                            {fields.map(([label, value]) => (
                                <div key={label} className="space-y-1">
                                    <dt className="text-[10px] font-bold tracking-wider text-muted-foreground uppercase">
                                        {label}
                                    </dt>
                                    <dd className="font-mono text-xs wrap-anywhere">
                                        {value}
                                    </dd>
                                </div>
                            ))}
                        </dl>
                        {run.state === 'telemetry_gap' && (
                            <p className="flex items-start gap-2 rounded-lg bg-amber-500/10 p-3 text-xs leading-relaxed text-amber-500">
                                <AlertCircle className="mt-0.5 size-4 shrink-0" />
                                No recent healthy signal from the next service.
                                The business outcome is unknown.
                            </p>
                        )}
                    </CardContent>
                </Card>
            </div>
            <section className="space-y-4">
                <h2 className={heading}>
                    <ListTree />
                    Run history{' '}
                    <span className="text-xs font-medium text-muted-foreground">
                        ({events.length})
                    </span>
                </h2>
                <div className="overflow-hidden rounded-lg border border-border bg-card">
                    <Table>
                        <TableHeader className="bg-muted/30 [&_th]:text-[10px] [&_th]:font-bold [&_th]:text-muted-foreground [&_th]:uppercase">
                            <TableRow className="hover:bg-transparent">
                                <TableHead className="pl-4 sm:pl-6">
                                    Step
                                </TableHead>
                                <TableHead className="hidden md:table-cell">
                                    Service
                                </TableHead>
                                <TableHead className="hidden text-center md:table-cell">
                                    Attempt
                                </TableHead>
                                <TableHead className="hidden lg:table-cell">
                                    Time
                                </TableHead>
                                <TableHead className="pr-4 text-right sm:pr-6">
                                    Trace
                                </TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {events.map((event) => (
                                <TableRow
                                    key={event.id}
                                    className="border-border text-xs hover:bg-muted/30"
                                >
                                    <TableCell className="space-y-1 pl-4 whitespace-normal sm:pl-6">
                                        <div className="font-medium capitalize">
                                            {event.step}
                                        </div>
                                        <div className="text-[11px] wrap-anywhere text-muted-foreground md:hidden">
                                            {event.service} · Attempt{' '}
                                            {event.attempt}
                                            {event.release_name &&
                                                ' · ' + event.release_name}
                                        </div>
                                        <div className="lg:hidden">
                                            <FlowTime ms={event.occurred_ms} />
                                        </div>
                                    </TableCell>
                                    <TableCell className="hidden max-w-52 font-mono wrap-anywhere whitespace-normal md:table-cell">
                                        {event.service}
                                        {event.release_name && (
                                            <div className="mt-1 text-[11px] text-muted-foreground">
                                                {event.release_name}
                                            </div>
                                        )}
                                    </TableCell>
                                    <TableCell className="hidden text-center font-mono md:table-cell">
                                        {event.attempt}
                                    </TableCell>
                                    <TableCell className="hidden lg:table-cell">
                                        <FlowTime ms={event.occurred_ms} />
                                    </TableCell>
                                    <TableCell className="pr-4 text-right sm:pr-6">
                                        {event.record_id ? (
                                            <Link
                                                className="inline-flex items-center gap-1 rounded-md border border-border bg-muted px-2 py-1.5 text-[11px] font-semibold hover:bg-muted/60"
                                                href={appendMonitoringQuery(
                                                    project +
                                                        '/records/' +
                                                        event.record_id,
                                                    filters,
                                                )}
                                            >
                                                View trace
                                                <ArrowUpRight className="size-3" />
                                            </Link>
                                        ) : (
                                            <span className="inline-block max-w-28 text-[11px] whitespace-normal text-muted-foreground sm:max-w-none">
                                                {event.trace_hex
                                                    ? 'Trace unavailable or expired'
                                                    : 'No trace supplied'}
                                            </span>
                                        )}
                                    </TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                </div>
            </section>
            {observations.length > 0 && (
                <section className="space-y-4">
                    <h2 className={heading}>
                        <History />
                        Observation history
                    </h2>
                    <ol className="divide-y divide-border rounded-lg border border-border bg-card">
                        {observations.map((o) => (
                            <li
                                key={o.kind}
                                className="flex flex-wrap items-center justify-between gap-2 px-4 py-3 sm:px-6"
                            >
                                <Status state={o.kind} />
                                <FlowTime ms={o.time} />
                            </li>
                        ))}
                    </ol>
                </section>
            )}
        </>
    );
}
FlowDetails.layout = ({ base, filters, selected }: Props) => ({
    breadcrumbs: [
        { title: 'Flows', href: flowUrl(base, filters) },
        { title: selected.run_key, href: '#' },
    ],
});
