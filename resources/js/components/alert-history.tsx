import { displayTime, useDisplayZone } from '@/lib/display-time';
import { router, useForm } from '@inertiajs/react';
import { RefreshCw } from 'lucide-react';
import { useState } from 'react';
import { toast } from 'sonner';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { cn } from '@/lib/utils';

type Entry = {
    id: number;
    title: string | null;
    channel: string;
    result: string;
    created_at: string;
};
export type Center = {
    events: Entry[];
    page: number;
    more: boolean;
    schedule: {
        quiet_from: string | null;
        quiet_to: string | null;
        timezone: string;
        maintenance_until: string | null;
    } | null;
};
const select = 'h-9 max-w-full rounded-xl border bg-background px-3 text-xs';
const panel = 'rounded-2xl border bg-card';
const muted = 'text-xs text-muted-foreground';
const future = (value?: string | null) =>
    value && Date.parse(value.replace(' ', 'T') + 'Z') > Date.now();

export function AlertSchedule({
    base,
    center,
}: {
    base: string;
    center: Center;
}) {
    const displayZone = useDisplayZone();
    const schedule = center.schedule;
    const [minutes, setMinutes] = useState(60);
    const active = future(schedule?.maintenance_until);
    const form = useForm({
        quiet_from: schedule?.quiet_from ?? '',
        quiet_to: schedule?.quiet_to ?? '',
        timezone:
            schedule?.timezone ??
            Intl.DateTimeFormat().resolvedOptions().timeZone ??
            'UTC',
    });
    const zones = Array.from(
        new Set([
            'UTC',
            form.data.timezone,
            ...(Intl.supportedValuesOf?.('timeZone') ?? []),
        ]),
    );
    const maintain = () =>
        router.put(
            base + '/schedule',
            { maintenance: active ? 0 : minutes },
            {
                preserveScroll: true,
                onSuccess: () =>
                    toast.success(
                        active ? 'Maintenance ended' : 'Maintenance started',
                    ),
            },
        );

    return (
        <section className="grid gap-4 lg:grid-cols-2">
            <div className={cn(panel, 'space-y-4 p-5')}>
                <h2 className="font-semibold">Maintenance mode</h2>
                <p className={muted}>
                    Pause project alerts across channels. Monitoring and alert
                    tracking continue. Suppressed notifications are not
                    replayed.
                </p>
                {active && schedule?.maintenance_until ? (
                    <p className="text-sm text-amber-600">
                        Paused until{' '}
                        {displayTime(schedule.maintenance_until, displayZone)}
                    </p>
                ) : (
                    <select
                        aria-label="Maintenance duration"
                        value={minutes}
                        className={select}
                        onChange={(e) => setMinutes(Number(e.target.value))}
                    >
                        {[
                            [15, '15 minutes'],
                            [60, '1 hour'],
                            [240, '4 hours'],
                            [1440, '1 day'],
                        ].map(([value, label]) => (
                            <option key={value} value={value}>
                                {label}
                            </option>
                        ))}
                    </select>
                )}
                <div>
                    <Button size="sm" onClick={maintain}>
                        {active ? 'End maintenance' : 'Start maintenance'}
                    </Button>
                </div>
            </div>
            <form
                className={cn(panel, 'space-y-4 p-5')}
                onSubmit={(e) => {
                    e.preventDefault();
                    form.put(base + '/schedule', {
                        preserveScroll: true,
                        onSuccess: () => toast.success('Schedule saved'),
                    });
                }}
            >
                <h2 className="font-semibold">Quiet hours</h2>
                <p className={muted}>
                    Mute project alerts every day, including overnight. Clear
                    both times to turn off.
                </p>
                <div className="grid grid-cols-2 gap-3">
                    {(['quiet_from', 'quiet_to'] as const).map((key) => (
                        <label className="grid min-w-0 gap-1 text-xs" key={key}>
                            {key === 'quiet_from' ? 'From' : 'Until'}
                            <Input
                                type="time"
                                value={form.data[key]}
                                onChange={(e) =>
                                    form.setData(key, e.target.value)
                                }
                            />
                        </label>
                    ))}
                </div>
                <label className="grid gap-1 text-xs">
                    Time zone
                    <select
                        className={select}
                        value={form.data.timezone}
                        onChange={(e) =>
                            form.setData('timezone', e.target.value)
                        }
                    >
                        {zones.map((z) => (
                            <option key={z}>{z}</option>
                        ))}
                    </select>
                </label>
                {Object.values(form.errors)[0] && (
                    <p role="alert" className="text-xs text-destructive">
                        {Object.values(form.errors)[0]}
                    </p>
                )}
                <div className="flex gap-2">
                    <Button size="sm" disabled={form.processing}>
                        Save schedule
                    </Button>
                    <Button
                        variant="ghost"
                        size="sm"
                        type="button"
                        onClick={() =>
                            form.setData({
                                ...form.data,
                                quiet_from: '',
                                quiet_to: '',
                            })
                        }
                    >
                        Clear times
                    </Button>
                </div>
            </form>
        </section>
    );
}

export function AlertHistory({
    base,
    center,
}: {
    base: string;
    center: Center;
}) {
    const displayZone = useDisplayZone();
    const visit = (n: number) =>
        router.get(
            base.slice(0, -7) + '/settings',
            { tab: 'alerts', section: 'history', history: n },
            { preserveScroll: true, preserveState: true },
        );

    return (
        <section className="space-y-4">
            <div className="flex flex-wrap items-center justify-between gap-2">
                <p className={muted}>Recent deliveries by channel and status</p>
                <Button
                    size="sm"
                    variant="outline"
                    onClick={() => router.reload({ only: ['center'] })}
                >
                    <RefreshCw />
                    Refresh
                </Button>
            </div>
            <div className={cn(panel, 'divide-y')}>
                {!center.events.length && (
                    <p className="p-6 text-sm text-muted-foreground">
                        No alerts delivered yet.
                    </p>
                )}
                {center.events.map((e) => (
                    <div
                        key={e.id}
                        className="flex flex-wrap items-center gap-3 p-4"
                    >
                        <div className="min-w-0 flex-1 basis-52">
                            <div className="text-sm font-medium wrap-anywhere">
                                {e.title || 'Project alerts'}
                            </div>
                            <p className={muted}>
                                {e.channel} ·{' '}
                                {displayTime(e.created_at, displayZone)}
                            </p>
                        </div>
                        <span
                            className={cn(
                                'text-xs',
                                e.result === 'Failed'
                                    ? 'text-destructive'
                                    : 'text-muted-foreground',
                            )}
                        >
                            {e.result}
                        </span>
                    </div>
                ))}
            </div>
            {center.more || center.page > 1 ? (
                <div className="flex items-center justify-between">
                    <Button
                        size="sm"
                        variant="outline"
                        disabled={center.page <= 1}
                        onClick={() => visit(center.page - 1)}
                    >
                        Previous
                    </Button>
                    <span className={muted}>
                        Page {center.page} · 30-day history
                    </span>
                    <Button
                        size="sm"
                        variant="outline"
                        disabled={!center.more}
                        onClick={() => visit(center.page + 1)}
                    >
                        Next
                    </Button>
                </div>
            ) : null}
        </section>
    );
}
