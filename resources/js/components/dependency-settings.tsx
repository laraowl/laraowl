import { useForm } from '@inertiajs/react';
import { PackageCheck } from 'lucide-react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Switch } from '@/components/ui/switch';

export type DependencySettings = {
    available: boolean;
    enabled: boolean;
    issues: string;
    alerts: string | null;
    inherited: string;
};

const levels: Record<string, string> = {
    critical: 'Critical only',
    high: 'High and critical',
    medium: 'Medium and above',
    low: 'All rated findings',
    none: 'None',
};

export function DependencyLevel({
    label,
    name,
    initial,
    inherited,
    onChange,
    error,
    disabled,
}: {
    label: string;
    name: string;
    initial: string | null;
    inherited?: string;
    onChange?: (value: string) => void;
    error?: string;
    disabled?: boolean;
}) {
    return (
        <label className="grid gap-2 text-sm font-medium">
            {label}
            <select
                className="h-10 w-full min-w-0 rounded-xl border bg-background px-3 disabled:opacity-50"
                name={name}
                defaultValue={initial ?? ''}
                disabled={disabled}
                onChange={(e) => onChange?.(e.target.value)}
            >
                {inherited && (
                    <option value="">Inherit · {levels[inherited]}</option>
                )}
                {Object.entries(levels).map(([value, text]) => (
                    <option key={value} value={value}>
                        {text}
                    </option>
                ))}
            </select>
            <InputError message={error} />
        </label>
    );
}

export function DependencyControls({
    settings,
    endpoint,
}: {
    settings: DependencySettings;
    endpoint: string;
}) {
    const form = useForm({
        enabled: settings.enabled,
        issues: settings.issues,
        alerts: settings.alerts,
    });
    const disabled = !settings.available || !form.data.enabled;

    return (
        <form
            className="rounded-2xl border bg-card"
            onSubmit={(e) => {
                e.preventDefault();
                form.patch(endpoint, { preserveScroll: true });
            }}
        >
            <div className="flex items-center justify-between gap-4 border-b p-5">
                <div>
                    <h2 className="flex items-center gap-2 font-semibold">
                        <PackageCheck className="size-5" />
                        Dependency monitoring
                    </h2>
                    <p className="mt-1 text-sm text-muted-foreground">
                        {!settings.available
                            ? 'Monitoring is disabled on this server.'
                            : disabled
                              ? 'Paused. Existing reports and issues stay available.'
                              : 'Review reported packages and runtimes in Insights → Dependencies.'}
                    </p>
                </div>
                <Switch
                    aria-label="Enable dependency monitoring"
                    checked={!disabled}
                    disabled={!settings.available}
                    onCheckedChange={(v) => form.setData('enabled', v)}
                />
            </div>
            <div className="space-y-4 p-5">
                <div className="grid gap-5 sm:grid-cols-2">
                    <DependencyLevel
                        name="issues"
                        label="Open issues for"
                        initial={settings.issues}
                        error={form.errors.issues}
                        onChange={(v) => form.setData('issues', v)}
                        disabled={disabled}
                    />
                    <DependencyLevel
                        name="alerts"
                        label="Send alerts for"
                        inherited={settings.inherited}
                        initial={settings.alerts}
                        error={form.errors.alerts}
                        onChange={(v) => form.setData('alerts', v || null)}
                        disabled={disabled}
                    />
                </div>
                <p className="text-sm text-muted-foreground">
                    These thresholds apply to package advisories. All findings
                    stay visible. Choose destinations under Alerts → Vulnerable
                    dependency. Runtime support warnings use the Security rules.
                </p>
                <InputError message={form.errors.enabled} />
            </div>
            <div className="flex items-center justify-end gap-3 border-t px-5 py-4">
                {form.recentlySuccessful && (
                    <span
                        role="status"
                        className="text-sm text-muted-foreground"
                    >
                        Settings saved
                    </span>
                )}
                <Button disabled={!settings.available || form.processing}>
                    Save changes
                </Button>
            </div>
        </form>
    );
}
