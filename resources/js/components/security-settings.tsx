import { useForm } from '@inertiajs/react';
import { Bell, Clock, ShieldCheck } from 'lucide-react';
import { toast } from 'sonner';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Switch } from '@/components/ui/switch';

const modes = [
    [
        'conservative',
        'Conservative',
        'Require stronger evidence before opening an issue.',
    ],
    ['balanced', 'Balanced', 'Combine request details and repeated behavior.'],
    ['strict', 'Strict', 'Surface suspicious patterns earlier.'],
    [
        'shadow',
        'Shadow',
        'Observe detections without opening issues or sending alerts.',
    ],
] as const;

export type SecuritySettings = {
    sensitivity: (typeof modes)[number][0];
    notifications: boolean;
    recovery_minutes: number;
    disabled_rules: string[];
    rules: Record<string, string>;
};

export function SecurityControls({
    settings,
    endpoint,
}: {
    settings: SecuritySettings;
    endpoint: string;
}) {
    const form = useForm({
        sensitivity: settings.sensitivity,
        notifications: settings.notifications,
        recovery_minutes: String(settings.recovery_minutes),
        disabled_rules: settings.disabled_rules,
    });
    const { data, setData } = form;
    const shadow = data.sensitivity === 'shadow';
    const rules = Object.entries(settings.rules);

    return (
        <form
            className="max-w-5xl space-y-5"
            onSubmit={(event) => {
                event.preventDefault();
                form.transform((values) => ({
                    ...values,
                    recovery_minutes: Number(values.recovery_minutes),
                }));
                form.patch(endpoint, {
                    preserveScroll: true,
                    onSuccess: () => {
                        form.setDefaults();
                        toast.success('Security settings saved');
                    },
                });
            }}
        >
            <section className="rounded-2xl border bg-card p-5">
                <h2 className="flex items-center gap-2 text-base font-semibold">
                    <ShieldCheck className="size-4" /> Security monitoring
                </h2>
                <p className="mt-1 text-sm text-muted-foreground">
                    Choose which activity opens an issue. Your SDK controls the
                    data it shares.
                </p>
                <fieldset className="mt-5">
                    <legend className="text-sm font-medium">
                        Detection sensitivity
                    </legend>
                    <div className="mt-2 grid gap-2 sm:grid-cols-2">
                        {modes.map(([id, title, hint]) => (
                            <label
                                key={id}
                                className="flex cursor-pointer items-start gap-3 rounded-xl border p-3 transition-colors hover:bg-muted/30 has-checked:border-primary/50 has-checked:bg-muted/60"
                            >
                                <input
                                    type="radio"
                                    name="sensitivity"
                                    value={id}
                                    className="mt-1 size-3.5 shrink-0 accent-primary"
                                    checked={data.sensitivity === id}
                                    onChange={() => setData('sensitivity', id)}
                                />
                                <span className="text-sm font-medium">
                                    {title}
                                    {id === 'balanced' && (
                                        <span className="ml-2 text-xs font-normal text-muted-foreground">
                                            Default
                                        </span>
                                    )}
                                    <span className="mt-1 block text-xs leading-5 font-normal text-muted-foreground">
                                        {hint}
                                    </span>
                                </span>
                            </label>
                        ))}
                    </div>
                </fieldset>
            </section>
            <section className="divide-y rounded-2xl border bg-card">
                <label className="flex items-center justify-between gap-4 p-5">
                    <span>
                        <span className="flex items-center gap-2 text-sm font-medium">
                            <Bell className="size-4" /> Security notifications
                        </span>
                        <span className="mt-1 block text-xs leading-5 text-muted-foreground">
                            {shadow
                                ? 'Notifications are paused while Shadow mode is active.'
                                : 'Configure a security rule in Alerts to choose channels and recipients.'}
                        </span>
                    </span>
                    <Switch
                        checked={!shadow && data.notifications}
                        disabled={shadow}
                        onCheckedChange={(checked) =>
                            setData('notifications', checked)
                        }
                    />
                </label>
                <label className="flex flex-wrap items-center justify-between gap-4 p-5">
                    <span>
                        <span className="flex items-center gap-2 text-sm font-medium">
                            <Clock className="size-4" /> Automatic recovery
                        </span>
                        <span className="mt-1 block text-xs leading-5 text-muted-foreground">
                            Resolve eligible incidents after a quiet period.
                            Enter 0 to disable.
                        </span>
                    </span>
                    <span className="flex items-center gap-2 text-sm text-muted-foreground">
                        <Input
                            type="number"
                            min={0}
                            max={1440}
                            step={1}
                            required
                            className="w-24"
                            value={data.recovery_minutes}
                            onChange={(event) =>
                                setData('recovery_minutes', event.target.value)
                            }
                        />
                        minutes
                    </span>
                </label>
            </section>
            {rules.length > 0 && (
                <fieldset className="rounded-2xl border bg-card px-5 pb-2">
                    <legend className="sr-only">Detection rules</legend>
                    <div className="flex items-center justify-between gap-3 border-b py-4">
                        <h3 className="text-sm font-semibold">
                            Detection rules
                        </h3>
                        <span className="text-xs text-muted-foreground">
                            {
                                rules.filter(
                                    ([name]) =>
                                        !data.disabled_rules.includes(name),
                                ).length
                            }{' '}
                            of {rules.length} enabled
                        </span>
                    </div>
                    <div className="grid gap-x-10 sm:grid-cols-2">
                        {rules.map(([name, label]) => (
                            <label
                                key={name}
                                className="flex items-center justify-between gap-3 py-3 text-sm"
                            >
                                {label}
                                <Switch
                                    checked={
                                        !data.disabled_rules.includes(name)
                                    }
                                    onCheckedChange={(checked) =>
                                        setData(
                                            'disabled_rules',
                                            checked
                                                ? data.disabled_rules.filter(
                                                      (rule) => rule !== name,
                                                  )
                                                : [
                                                      ...data.disabled_rules,
                                                      name,
                                                  ],
                                        )
                                    }
                                />
                            </label>
                        ))}
                    </div>
                </fieldset>
            )}
            {Object.entries(form.errors).map(([field, message]) => (
                <p
                    key={field}
                    role="alert"
                    className="text-sm text-destructive"
                >
                    {message}
                </p>
            ))}
            <div className="flex justify-end">
                <Button
                    type="submit"
                    disabled={form.processing || !form.isDirty}
                >
                    {form.processing ? 'Saving…' : 'Save changes'}
                </Button>
            </div>
        </form>
    );
}
