import { Link, router, useForm } from '@inertiajs/react';
import {
    Activity,
    Bell,
    BellRing,
    Check,
    Clock,
    Globe,
    History,
    CalendarClock,
    Inbox,
    Mail,
    MessageSquare,
    Pencil,
    Plus,
    Radio,
    Send,
    Settings2,
    ShieldAlert,
    Trash2,
    TriangleAlert,
    Workflow,
    Zap,
} from 'lucide-react';
import { useEffect, useState } from 'react';
import type { ReactNode } from 'react';
import { toast } from 'sonner';
import { AlertHistory, AlertSchedule } from '@/components/alert-history';
import type { Center } from '@/components/alert-history';
import type { Channel, Driver } from '@/components/project-integrations';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Switch } from '@/components/ui/switch';
import { displayTime, useDisplayZone } from '@/lib/display-time';
import { cn } from '@/lib/utils';

type Settings = {
    min_users: number;
    min_priority: string;
    environment: string | null;
    spike_window: number;
    spike_threshold: number;
    admin_escalation: boolean;
    inbox_enabled: boolean;
    email_enabled: boolean;
    occurrence_threshold: number;
    time_window: number;
    throttle_period: number;
    escalate_after: number;
};
type Rule = {
    id: number;
    name: string;
    event_type: string;
    settings: Partial<Settings>;
    is_enabled: boolean;
    integrations: Pick<Channel, 'id' | 'name'>[];
};
type Preferences = {
    address: string;
    verified: boolean;
    preview: boolean;
    flags: Record<string, boolean>;
    labels: Record<string, string>;
    latest: null | { category: string; status: string; created_at: string };
};
type Props = {
    center?: Center;
    base: string;
    manage: boolean;
    managed_mail: boolean;
    smtp_ready: boolean;
    integrations?: Channel[];
    integrations_base?: string;
    alert_rules?: Rule[];
    available_types?: Driver[];
    event_types?: Record<string, string>;
    preferences: Preferences;
};
const icons: Record<string, typeof Bell> = {
    new_exception: Zap,
    security: ShieldAlert,
    vulnerable_dependency: ShieldAlert,
    high_latency: Clock,
    error_spike: TriangleAlert,
    performance_anomaly: Activity,
    uptime_down: Globe,
    heartbeat_failed: Radio,
    flow_observation: Workflow,
    slack: MessageSquare,
    discord: MessageSquare,
    webhook: Globe,
    email: Mail,
    telegram: Send,
    gotify: Bell,
};
const selectStyle =
    'block h-10 w-full rounded-xl border bg-background px-3 text-sm disabled:opacity-70';
const panel = 'divide-y overflow-hidden rounded-2xl border bg-card';
const row = 'flex flex-wrap items-center gap-3 px-4 py-4 sm:px-5';
const hint = 'text-xs leading-5 text-muted-foreground';
const tag =
    'inline-flex items-center gap-1.5 rounded-lg border bg-muted/40 px-2 py-1 text-xs';
const defaults: Settings = {
    min_users: 0,
    min_priority: 'low',
    environment: '',
    spike_window: 5,
    spike_threshold: 50,
    admin_escalation: false,
    inbox_enabled: true,
    email_enabled: true,
    occurrence_threshold: 1,
    time_window: 0,
    throttle_period: 3600,
    escalate_after: 15,
};

function LeadingIcon({ name }: { name: string }) {
    const Icon = icons[name] ?? BellRing;

    return (
        <span className="grid size-10 shrink-0 place-items-center rounded-xl border bg-muted/50">
            <Icon className="size-4.5" />
        </span>
    );
}

function Toggle({
    label,
    detail,
    checked,
    change,
    disabled = false,
}: {
    label: string;
    detail?: string;
    checked: boolean;
    change: (v: boolean) => void;
    disabled?: boolean;
}) {
    return (
        <div className="flex items-center justify-between gap-4 py-3">
            <div className="min-w-0">
                <div className="text-sm font-medium wrap-anywhere">{label}</div>
                {detail && <p className={hint}>{detail}</p>}
            </div>
            <Switch
                aria-label={label}
                disabled={disabled}
                checked={checked}
                onCheckedChange={change}
            />
        </div>
    );
}
function Actions({
    name,
    edit,
    remove,
    children,
}: {
    name: string;
    edit: () => void;
    remove: () => void;
    children?: ReactNode;
}) {
    return (
        <div className="ml-auto flex items-center gap-1">
            {children}
            <Button
                size="icon-sm"
                variant="ghost"
                aria-label={'Edit ' + name}
                title="Edit"
                onClick={edit}
            >
                <Pencil />
            </Button>
            <Button
                size="icon-sm"
                variant="ghost"
                className="text-muted-foreground hover:text-destructive"
                aria-label={'Delete ' + name}
                title="Delete"
                onClick={() => {
                    if (window.confirm('Delete “' + name + '”?')) {
                        remove();
                    }
                }}
            >
                <Trash2 />
            </Button>
        </div>
    );
}
function EditPanel({
    title,
    description,
    close,
    submit,
    error,
    busy,
    children,
}: {
    title: string;
    description: string;
    close: () => void;
    submit: () => void;
    error?: string;
    busy: boolean;
    children: ReactNode;
}) {
    return (
        <Dialog
            open
            onOpenChange={(open) => {
                if (!open && !busy) {
                    close();
                }
            }}
        >
            <DialogContent className="max-h-[90dvh] gap-4 overflow-y-auto rounded-2xl sm:max-w-lg">
                <DialogHeader>
                    <DialogTitle>{title}</DialogTitle>
                    <DialogDescription>{description}</DialogDescription>
                </DialogHeader>
                <form
                    className="space-y-4"
                    onSubmit={(e) => {
                        e.preventDefault();
                        submit();
                    }}
                >
                    {children}
                    {error && (
                        <p role="alert" className="text-sm text-destructive">
                            {error}
                        </p>
                    )}
                    <div className="flex justify-end gap-2 border-t pt-4">
                        <Button
                            type="button"
                            variant="outline"
                            disabled={busy}
                            onClick={close}
                        >
                            Cancel
                        </Button>
                        <Button disabled={busy} type="submit">
                            Save changes
                        </Button>
                    </div>
                </form>
            </DialogContent>
        </Dialog>
    );
}
function RuleEditor({
    page,
    rule,
    close,
}: {
    page: Props;
    rule: Rule | null;
    close: () => void;
}) {
    const form = useForm({
        name: rule?.name ?? '',
        event_type: rule?.event_type ?? 'new_exception',
        is_enabled: rule?.is_enabled ?? true,
        settings: { ...defaults, ...rule?.settings },
        integration_ids: rule?.integrations.map((i) => i.id) ?? [],
    });
    const { settings, event_type: eventType, integration_ids: ids } = form.data;
    const set = (value: Partial<Settings>) =>
        form.setData('settings', { ...settings, ...value });
    const issue = ['new_exception', 'high_latency', 'security'].includes(
        eventType,
    );
    const dependency = eventType === 'vulnerable_dependency';
    const spike = eventType === 'error_spike';
    const scoped =
        dependency ||
        issue ||
        spike ||
        ['flow_observation', 'job_failed', 'deployment_error'].includes(
            eventType,
        );
    const [sample, setSample] = useState({
        environment: 'production',
        count: 10,
        users: 3,
        priority: 'high',
    });
    const [result, setResult] = useState('');
    const [testing, setTesting] = useState(false);
    const levels = ['low', 'medium', 'high', 'critical'];
    const templates = [
        {
            name: 'Critical exceptions',
            event: 'new_exception',
            settings: { min_priority: 'critical' },
        },
        {
            name: 'Production exception burst',
            event: 'new_exception',
            settings: {
                occurrence_threshold: 10,
                min_users: 3,
                time_window: 5,
                environment: 'production',
            },
        },
        {
            name: 'Error spike',
            event: 'error_spike',
            settings: { spike_threshold: 50, spike_window: 5 },
        },
        {
            name: 'Failed jobs',
            event: 'job_failed',
            settings: { throttle_period: 900 },
        },
        {
            name: 'Release exceptions',
            event: 'deployment_error',
            settings: { environment: 'production' },
        },
        { name: 'Site outage', event: 'uptime_down', settings: {} },
        { name: 'Missed heartbeat', event: 'heartbeat_failed', settings: {} },
    ];
    const preview = async () => {
        setTesting(true);

        try {
            const response = await fetch(page.base + '/preview', {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-CSRF-TOKEN':
                        document.querySelector<HTMLMetaElement>(
                            'meta[name="csrf-token"]',
                        )?.content ?? '',
                },
                body: JSON.stringify({ ...form.data, sample }),
            });
            const data = await response.json();
            setResult(
                response.ok
                    ? !data.matches
                        ? 'Sample did not match'
                        : data.paused
                          ? 'Matched · ' + data.paused
                          : 'Matched · ' +
                            (data.channels.join(' · ') || 'No active channels')
                    : (data.message ?? 'Invalid sample'),
            );
        } catch {
            setResult('Test unavailable. Try again.');
        } finally {
            setTesting(false);
        }
    };
    const numbers = (
        key:
            | 'min_users'
            | 'spike_window'
            | 'spike_threshold'
            | 'occurrence_threshold'
            | 'time_window'
            | 'throttle_period'
            | 'escalate_after',
        label: string,
        max: number,
    ) => (
        <label className="grid gap-1.5 text-xs font-medium">
            {label}
            <Input
                required
                type="number"
                min={
                    key === 'occurrence_threshold' || key.startsWith('spike_')
                        ? 1
                        : 0
                }
                max={max}
                value={Number.isFinite(settings[key]) ? settings[key] : ''}
                onChange={(e) => set({ [key]: e.target.valueAsNumber })}
            />
        </label>
    );
    const submit = () => {
        const options = {
            preserveScroll: true,
            onSuccess: () => {
                close();
                toast.success('Rule saved');
            },
        };

        if (rule) {
            form.patch(page.base + '/' + rule.id, options);
        } else {
            form.post(page.base, options);
        }
    };

    return (
        <EditPanel
            title={rule ? 'Edit rule' : 'New rule'}
            description="Choose when to notify your team and where alerts should go."
            close={close}
            submit={submit}
            busy={form.processing}
            error={Object.values(form.errors)[0]}
        >
            {!rule && (
                <label className="grid gap-1.5 font-medium">
                    Start with a template
                    <select
                        className={selectStyle}
                        defaultValue=""
                        onChange={(e) => {
                            const t = templates[Number(e.target.value)];
                            form.setData({
                                ...form.data,
                                name: t.name,
                                event_type: t.event,
                                settings: { ...defaults, ...t.settings },
                            });
                            setResult('');
                        }}
                    >
                        <option value="" disabled>
                            Custom rule
                        </option>
                        {templates.map((t, i) => (
                            <option key={t.event + i} value={i}>
                                {t.name}
                            </option>
                        ))}
                    </select>
                </label>
            )}
            <label className="grid gap-1.5 font-medium">
                Rule name
                <Input
                    required
                    maxLength={255}
                    placeholder="Checkout errors"
                    value={form.data.name}
                    onChange={(e) => form.setData('name', e.target.value)}
                />
            </label>
            <label className="grid gap-1.5 font-medium">
                Event
                <select
                    className={selectStyle}
                    disabled={!!rule}
                    value={eventType}
                    onChange={(e) => {
                        form.setData({
                            ...form.data,
                            event_type: e.target.value,
                            settings: {
                                ...defaults,
                                email_enabled: settings.email_enabled,
                                inbox_enabled: settings.inbox_enabled,
                            },
                        });
                        setResult('');
                    }}
                >
                    {Object.entries(page.event_types ?? {}).map(
                        ([key, value]) => (
                            <option key={key} value={key}>
                                {value}
                            </option>
                        ),
                    )}
                </select>
            </label>
            {scoped && (
                <label className="grid gap-1.5 text-xs font-medium">
                    Environment
                    <Input
                        maxLength={64}
                        value={settings.environment ?? ''}
                        placeholder="All environments"
                        onChange={(e) => set({ environment: e.target.value })}
                    />
                    <span className={hint}>
                        {page.managed_mail
                            ? 'Production, staging, test, local or development. Leave blank for all.'
                            : 'Match the environment tag sent by your app. Leave blank for all.'}
                    </span>
                </label>
            )}
            {dependency && (
                <p className={hint}>
                    Set the minimum severity in Project settings → Dependencies.
                    Each new finding can alert even when it does not open an
                    issue.
                </p>
            )}
            {eventType === 'deployment_error' && (
                <p className={hint}>
                    First occurrence of an exception on each release, once per
                    24 hours. Requires a deploy ID.
                </p>
            )}
            {eventType !== 'flow_observation' && (
                <div className="space-y-2 rounded-xl bg-muted/40 p-3">
                    <div className="grid grid-cols-2 gap-3">
                        {spike &&
                            numbers(
                                'spike_threshold',
                                'Exception count',
                                10000000,
                            )}
                        {spike &&
                            numbers('spike_window', 'Window (minutes)', 1440)}
                        {issue && (
                            <label className="grid gap-1.5 text-xs font-medium">
                                Minimum priority
                                <select
                                    className={selectStyle}
                                    value={settings.min_priority}
                                    onChange={(e) =>
                                        set({ min_priority: e.target.value })
                                    }
                                >
                                    {levels.map((l) => (
                                        <option key={l} value={l}>
                                            {l}
                                        </option>
                                    ))}
                                </select>
                            </label>
                        )}
                        {issue &&
                            numbers(
                                'min_users',
                                'Affected users (min)',
                                1000000,
                            )}
                        {issue &&
                            numbers(
                                'occurrence_threshold',
                                'Occurrences',
                                1000000,
                            )}
                        {issue &&
                            numbers('time_window', 'Window (minutes)', 525600)}
                        {numbers(
                            'throttle_period',
                            'Cooldown (seconds)',
                            31536000,
                        )}
                        {issue &&
                            numbers(
                                'escalate_after',
                                'Escalate after (minutes)',
                                10080,
                            )}
                    </div>
                    {issue && (
                        <p className={hint}>
                            Set the window to 0 to count the entire incident.
                            Set escalation to 0 to turn it off.
                        </p>
                    )}
                </div>
            )}
            {issue && settings.escalate_after > 0 && settings.email_enabled && (
                <Toggle
                    label="Admin-only escalation emails"
                    detail="Only subscribed owners and admins receive follow-up emails for ongoing issues."
                    checked={settings.admin_escalation}
                    change={(v) => set({ admin_escalation: v })}
                />
            )}
            <fieldset>
                <legend className="font-semibold">Notification channels</legend>
                <div className="divide-y">
                    <Toggle
                        label="Alert inbox"
                        detail="Show in the project bell."
                        checked={settings.inbox_enabled}
                        change={(v) => set({ inbox_enabled: v })}
                    />
                    <Toggle
                        label="Email"
                        detail={
                            page.smtp_ready
                                ? 'Respects each member’s email preferences.'
                                : 'Email delivery requires SMTP setup.'
                        }
                        checked={settings.email_enabled}
                        change={(v) => set({ email_enabled: v })}
                    />
                    {page.integrations
                        ?.filter(
                            (i) => i.type !== 'email' || settings.email_enabled,
                        )
                        .map((i) => (
                            <Toggle
                                key={i.id}
                                label={i.name}
                                detail={
                                    i.type +
                                    (i.is_enabled
                                        ? ''
                                        : ' · Integration disabled')
                                }
                                checked={ids.includes(i.id)}
                                change={(v) =>
                                    form.setData(
                                        'integration_ids',
                                        v
                                            ? [...ids, i.id]
                                            : ids.filter((id) => id !== i.id),
                                    )
                                }
                            />
                        ))}
                </div>
                {!page.integrations?.length && (
                    <p className={hint}>
                        Connect a channel in Project Settings → Integrations to
                        add it here.
                    </p>
                )}
            </fieldset>
            <details
                className="space-y-3 rounded-xl border p-3"
                onToggle={() => setResult('')}
            >
                <summary className="cursor-pointer font-medium">
                    Test rule
                </summary>
                <p className={hint}>
                    Simulate a fresh event inside the configured window. No
                    messages will be sent.
                </p>
                <div className="grid grid-cols-2 gap-3 text-xs">
                    {scoped && (
                        <label>
                            Environment
                            <Input
                                value={sample.environment}
                                onChange={(e) =>
                                    setSample({
                                        ...sample,
                                        environment: e.target.value,
                                    })
                                }
                            />
                        </label>
                    )}
                    {(issue || spike) && (
                        <label>
                            Sample count
                            <Input
                                type="number"
                                min={0}
                                value={sample.count}
                                onChange={(e) =>
                                    setSample({
                                        ...sample,
                                        count: Number(e.target.value),
                                    })
                                }
                            />
                        </label>
                    )}
                    {(issue || dependency) && (
                        <>
                            {issue && (
                                <label>
                                    Sample users
                                    <Input
                                        min={0}
                                        type="number"
                                        value={sample.users}
                                        onChange={(e) =>
                                            setSample({
                                                ...sample,
                                                users: Number(e.target.value),
                                            })
                                        }
                                    />
                                </label>
                            )}
                            <label>
                                Sample priority
                                <select
                                    className={selectStyle}
                                    value={sample.priority}
                                    onChange={(e) =>
                                        setSample({
                                            ...sample,
                                            priority: e.target.value,
                                        })
                                    }
                                >
                                    {levels.map((l) => (
                                        <option key={l}>{l}</option>
                                    ))}
                                </select>
                            </label>
                        </>
                    )}
                </div>
                <Button
                    type="button"
                    size="sm"
                    variant="outline"
                    disabled={testing}
                    onClick={preview}
                >
                    Run simulation
                </Button>
                {result && (
                    <p role="status" className="text-sm">
                        {result}
                    </p>
                )}
            </details>
            <div className="border-t">
                <Toggle
                    label="Rule enabled"
                    checked={form.data.is_enabled}
                    change={(v) => form.setData('is_enabled', v)}
                />
            </div>
        </EditPanel>
    );
}
function Rules({ page }: { page: Props }) {
    const [editor, setEditor] = useState<Rule | null | undefined>();
    const rules = page.alert_rules ?? [];

    return (
        <section className="space-y-4">
            <div className="flex items-center justify-between gap-3">
                <div>
                    <h2 className="font-semibold">Project rules</h2>
                    <p className={hint}>
                        Set triggers and delivery channels for everyone on this
                        project.
                    </p>
                </div>
                <Button onClick={() => setEditor(null)}>
                    <Plus /> New rule
                </Button>
            </div>
            <div className={panel}>
                {rules.length === 0 && (
                    <p className="p-8 text-center text-sm text-muted-foreground">
                        Create a rule to start receiving alerts.
                    </p>
                )}
                {rules.map((rule) => {
                    const s = { ...defaults, ...rule.settings };

                    return (
                        <div key={rule.id} className={row}>
                            <LeadingIcon name={rule.event_type} />
                            <div className="min-w-0 flex-1 basis-44">
                                <div className="flex flex-wrap items-center gap-2">
                                    <span className="text-sm font-semibold wrap-anywhere">
                                        {rule.name}
                                    </span>
                                    <span
                                        className={cn(
                                            'inline-flex items-center gap-1 text-[11px]',
                                            rule.is_enabled
                                                ? 'text-emerald-600 dark:text-emerald-400'
                                                : 'text-muted-foreground',
                                        )}
                                    >
                                        <span className="size-1.5 rounded-full bg-current" />
                                        {rule.is_enabled ? 'Active' : 'Paused'}
                                    </span>
                                </div>
                                <p className={hint}>
                                    {page.event_types?.[rule.event_type] ??
                                        rule.event_type}
                                    {s.occurrence_threshold > 1 &&
                                    [
                                        'new_exception',
                                        'high_latency',
                                        'security',
                                    ].includes(rule.event_type)
                                        ? ' · ' +
                                          s.occurrence_threshold +
                                          ' occurrences'
                                        : ''}
                                    {rule.event_type === 'error_spike' &&
                                        ' · ' +
                                            s.spike_threshold +
                                            ' in ' +
                                            s.spike_window +
                                            ' min'}
                                    {s.environment && ' · ' + s.environment}
                                    {s.min_priority !== 'low' &&
                                        ' · ' + s.min_priority + ' or higher'}
                                    {s.min_users > 0 &&
                                        ' · ' + s.min_users + '+ users'}
                                </p>
                            </div>
                            <div className="order-last flex w-full flex-wrap gap-1.5 sm:order-none sm:w-auto sm:max-w-[42%]">
                                {s.inbox_enabled && (
                                    <span className={tag}>
                                        <Inbox className="size-3" />
                                        Inbox
                                    </span>
                                )}
                                {s.email_enabled && (
                                    <span className={tag}>
                                        <Mail className="size-3" />
                                        Email
                                    </span>
                                )}
                                {rule.integrations.map((i) => (
                                    <span
                                        key={i.id}
                                        className={cn(
                                            tag,
                                            'max-w-full truncate',
                                        )}
                                    >
                                        {i.name}
                                    </span>
                                ))}
                            </div>
                            <Actions
                                name={rule.name}
                                edit={() => setEditor(rule)}
                                remove={() =>
                                    router.delete(page.base + '/' + rule.id, {
                                        preserveScroll: true,
                                    })
                                }
                            />
                        </div>
                    );
                })}
            </div>
            {editor !== undefined && (
                <RuleEditor
                    page={page}
                    rule={editor}
                    close={() => setEditor(undefined)}
                />
            )}
        </section>
    );
}
const statuses: Record<string, string> = {
    queued: 'Queued',
    retry: 'Waiting to retry',
    skipped: 'Skipped',
    failed: 'Delivery failed',
    accepted: 'Accepted by SMTP',
    captured: 'Accepted by the test mailbox',
};
function Personal({ page }: { page: Props }) {
    const displayZone = useDisplayZone();
    const { flags, labels, address, verified, preview, latest } =
        page.preferences;
    const form = useForm({ flags });
    const [testing, setTesting] = useState(false);
    const pending = latest?.status === 'queued' || latest?.status === 'retry';
    const ready = page.smtp_ready || preview;
    const path = page.base + '/preferences';
    useEffect(() => {
        if (!pending) {
            return;
        }

        const timer = window.setInterval(
            () => router.reload({ only: ['preferences'] }),
            5000,
        );
        const stop = window.setTimeout(
            () => window.clearInterval(timer),
            90000,
        );

        return () => {
            window.clearInterval(timer);
            window.clearTimeout(stop);
        };
    }, [pending, path]);

    return (
        <section className="space-y-5">
            <div>
                <h2 className="font-semibold">My email alerts</h2>
                <p className={hint}>
                    These choices apply only to your email for this project.
                    They do not change the team inbox or other members’
                    preferences.
                </p>
            </div>
            <div className={cn(row, 'rounded-2xl border bg-card')}>
                <LeadingIcon name="email" />
                <div className="min-w-0 flex-1 basis-48">
                    <p className="truncate text-sm font-medium">{address}</p>
                    <p aria-live="polite" className={hint}>
                        {!verified
                            ? 'Verify your email to receive alerts.'
                            : preview
                              ? 'Internal test mailbox'
                              : latest
                                ? (labels[latest.category] ?? 'Test email') +
                                  ' · ' +
                                  statuses[latest.status] +
                                  ' · ' +
                                  displayTime(latest.created_at, displayZone) +
                                  ' ' +
                                  displayZone
                                : page.managed_mail
                                  ? 'Delivery managed by LaraOwl'
                                  : 'Delivery through your SMTP server'}
                    </p>
                </div>
                {verified ? (
                    <Button
                        size="sm"
                        variant="outline"
                        disabled={testing || pending || !ready}
                        onClick={() => {
                            setTesting(true);
                            router.post(
                                path + '/test',
                                {},
                                {
                                    preserveScroll: true,
                                    onFinish: () => setTesting(false),
                                    onError: () =>
                                        toast.error(
                                            'Test email could not be queued.',
                                        ),
                                },
                            );
                        }}
                    >
                        <Send />
                        Send test
                    </Button>
                ) : (
                    <Button
                        size="sm"
                        variant="outline"
                        disabled={!ready}
                        onClick={() =>
                            router.post(
                                '/email/verification-notification',
                                {},
                                {
                                    onSuccess: () =>
                                        toast.success(
                                            'Verification email sent',
                                        ),
                                },
                            )
                        }
                    >
                        Verify email
                    </Button>
                )}
            </div>
            <form
                className="space-y-3"
                onSubmit={(event) => {
                    event.preventDefault();
                    form.put(path, { preserveScroll: true });
                }}
            >
                <div className="flex items-center justify-between gap-2">
                    <p className="text-sm font-medium">Email notifications</p>
                    <Button
                        type="button"
                        variant="ghost"
                        size="sm"
                        disabled={!verified}
                        onClick={() =>
                            form.setData(
                                'flags',
                                Object.fromEntries(
                                    Object.keys(labels).map((key) => [
                                        key,
                                        false,
                                    ]),
                                ),
                            )
                        }
                    >
                        Turn off all
                    </Button>
                </div>
                <div className="grid gap-3 md:grid-cols-2">
                    {[
                        {
                            name: 'Issues',
                            keys: [
                                'new_exception',
                                'security',
                                'vulnerable_dependency',
                                'regression',
                                'deployment_error',
                                'escalation',
                                'resolved',
                            ],
                        },
                        {
                            name: 'Availability',
                            keys: [
                                'uptime_down',
                                'heartbeat_failed',
                                'job_failed',
                                'recovered',
                            ],
                        },
                        {
                            name: 'Performance & flows',
                            keys: [
                                'error_spike',
                                'high_latency',
                                'performance_anomaly',
                                'flow_observation',
                            ],
                        },
                        {
                            name: 'Reports & usage',
                            keys: ['daily', 'storage', 'weekly'],
                        },
                    ].map((group) => {
                        const keys = group.keys.filter((k) => k in labels);

                        return keys.length ? (
                            <div key={group.name} className={cn(panel, 'px-4')}>
                                <h3 className="py-3 text-sm font-semibold">
                                    {group.name}
                                </h3>
                                {keys.map((key) => (
                                    <Toggle
                                        key={key}
                                        label={labels[key]}
                                        checked={form.data.flags[key]}
                                        disabled={!verified}
                                        detail={
                                            key === 'daily'
                                                ? 'Daily at 08:00 UTC when incidents were active'
                                                : key === 'weekly'
                                                  ? 'Mondays at 08:00 UTC'
                                                  : undefined
                                        }
                                        change={(v) =>
                                            form.setData('flags', {
                                                ...form.data.flags,
                                                [key]: v,
                                            })
                                        }
                                    />
                                ))}
                            </div>
                        ) : null;
                    })}
                </div>
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <p className={hint}>
                        Incident emails also require an active rule with Email
                        enabled.
                    </p>
                    <div className="flex items-center gap-2">
                        <span role="status" className="text-sm">
                            {form.hasErrors ? (
                                'Could not save preferences.'
                            ) : form.recentlySuccessful && !form.isDirty ? (
                                <span className="flex items-center gap-1">
                                    <Check className="size-4" /> Saved
                                </span>
                            ) : (
                                ''
                            )}
                        </span>
                        <Button
                            type="submit"
                            disabled={
                                form.processing || !form.isDirty || !verified
                            }
                        >
                            Save changes
                        </Button>
                    </div>
                </div>
            </form>
        </section>
    );
}

export type AlertSettings = Props;
export type AlertSection = 'history' | 'schedule' | 'rules' | 'preferences';

export function ProjectAlerts({
    page,
    tab,
    onChange,
}: {
    page: Props;
    tab: AlertSection;
    onChange: (section: AlertSection) => void;
}) {
    const { base, manage } = page;
    const project = base.slice(0, base.lastIndexOf('/'));
    const tabs = [
        { id: 'rules', name: 'Alert Rules', icon: BellRing },
        { id: 'history', name: 'Delivery log', icon: History },
        { id: 'schedule', name: 'Schedule', icon: CalendarClock },
        { id: 'preferences', name: 'My Preferences', icon: Settings2 },
    ] as const;

    return (
        <div className="space-y-6">
            <div className="flex flex-wrap items-center justify-between gap-x-4 gap-y-2 border-b">
                <nav
                    aria-label="Alert settings"
                    className="flex max-w-full gap-3 overflow-x-auto sm:gap-6"
                >
                    {tabs
                        .filter((t) => manage || t.id === 'preferences')
                        .map((t) => (
                            <button
                                key={t.id}
                                type="button"
                                onClick={() => onChange(t.id)}
                                aria-current={tab === t.id ? 'page' : undefined}
                                className={cn(
                                    'flex shrink-0 cursor-pointer items-center gap-2 border-b-2 py-3 text-xs font-medium transition-colors sm:text-sm',
                                    tab === t.id
                                        ? 'border-foreground text-foreground'
                                        : 'border-transparent text-muted-foreground hover:text-foreground',
                                )}
                            >
                                <t.icon className="hidden size-4 sm:block" />
                                {t.name}
                            </button>
                        ))}
                </nav>
                <Button
                    variant="ghost"
                    size="sm"
                    className="mb-1 text-muted-foreground"
                    asChild
                >
                    <Link href={project + '/inbox'}>
                        <Inbox /> Alert inbox
                    </Link>
                </Button>
            </div>
            {!page.smtp_ready && !page.preferences.preview && (
                <div className="flex items-start gap-3 rounded-xl border bg-muted/40 p-4 text-sm">
                    <Mail className="mt-0.5 size-4 shrink-0" />
                    <div>
                        <p className="font-medium">
                            Email delivery is not configured
                        </p>
                        <p className={hint}>
                            {page.managed_mail || !manage
                                ? 'Contact the server administrator to enable email delivery.'
                                : 'Set MAIL_MAILER=smtp, MAIL_HOST, MAIL_PORT, MAIL_SCHEME, MAIL_USERNAME, MAIL_PASSWORD and MAIL_FROM_ADDRESS in your server’s .env. Refresh the configuration cache and run the Laravel scheduler.'}
                        </p>
                    </div>
                </div>
            )}
            {manage && page.center && tab === 'history' ? (
                <AlertHistory base={base} center={page.center} />
            ) : manage && page.center && tab === 'schedule' ? (
                <AlertSchedule base={base} center={page.center} />
            ) : manage && tab === 'rules' ? (
                <Rules page={page} />
            ) : (
                <Personal key={base} page={page} />
            )}
        </div>
    );
}
