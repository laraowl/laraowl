import { router } from '@inertiajs/react';
import { RefreshCw } from 'lucide-react';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { useHydrated } from '@/hooks/use-hydrated';
import { cn } from '@/lib/utils';

export type Run = {
    id: number;
    run_key: string;
    environment: string;
    state: string;
    step: string | null;
    next_owner: string | null;
    start_ms: number | null;
    finish_ms: number | null;
};

export type FlowProps = {
    base: string;
    filters: {
        period: string;
        from?: string;
        to?: string;
        state?: string;
        page?: number;
    };
    nowMs: number;
    deadlineMinutes: number;
};

export function flowUrl(path: string, filters: FlowProps['filters']) {
    const params = new URLSearchParams();

    for (const [key, value] of Object.entries(filters)) {
        if (value) {
            params.set(key, String(value));
        }
    }

    return path + '?' + params.toString();
}

export const labels: Record<string, string> = {
    awaiting_start: 'Start not observed',
    waiting: 'In progress',
    overdue_unconfirmed: 'Overdue · unconfirmed',
    telemetry_gap: 'Telemetry gap',
    completed: 'Completed',
    completed_late: 'Completed late',
    reported_failed: 'Reported failure',
    conflicting_evidence: 'Conflicting reports',
    corrected_on_time: 'Corrected · completed on time',
};

export function Status({ state }: { state: string }) {
    const color =
        state === 'completed' || state === 'corrected_on_time'
            ? 'bg-emerald-500/10 text-emerald-500'
            : state === 'reported_failed' || state === 'conflicting_evidence'
              ? 'bg-red-500/10 text-red-500'
              : state === 'waiting' || state === 'awaiting_start'
                ? 'bg-blue-500/10 text-blue-500'
                : 'bg-amber-500/10 text-amber-500';

    return (
        <Badge
            variant="outline"
            className={cn(
                'h-auto min-h-5 border-none py-0.5 text-center font-sans text-[10px] font-bold whitespace-normal uppercase',
                color,
            )}
        >
            {labels[state] ?? state}
        </Badge>
    );
}

export function duration(run: Run, nowMs: number) {
    if (run.start_ms === null || run.state === 'conflicting_evidence') {
        return '—';
    }

    const ms = Math.max(0, (run.finish_ms ?? nowMs) - run.start_ms);

    if (ms < 1000) {
        return ms + 'ms';
    }

    if (ms < 60000) {
        return (ms / 1000).toFixed(1) + 's';
    }

    const minutes = Math.floor(ms / 60000);

    return minutes < 60
        ? minutes + 'm ' + (Math.floor(ms / 1000) % 60) + 's'
        : Math.floor(minutes / 60) + 'h ' + (minutes % 60) + 'm';
}

export function FlowTime({ ms }: { ms: number | null }) {
    const hydrated = useHydrated();

    if (ms === null) {
        return <>—</>;
    }

    const date = new Date(ms);
    const iso = date.toISOString();

    return (
        <time
            dateTime={iso}
            title={iso}
            className="font-mono text-[11px] text-muted-foreground"
        >
            {hydrated
                ? date.toLocaleString(undefined, {
                      hourCycle: 'h23',
                      month: 'short',
                      day: 'numeric',
                      hour: '2-digit',
                      minute: '2-digit',
                      second: '2-digit',
                  })
                : iso.slice(0, 10)}
        </time>
    );
}

export function RefreshFlows() {
    return (
        <Button
            variant="outline"
            size="icon-sm"
            aria-label="Refresh flows"
            title="Refresh flows"
            onClick={() => router.reload()}
        >
            <RefreshCw className="size-3.5" />
        </Button>
    );
}
