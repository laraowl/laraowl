import { Link, useForm } from '@inertiajs/react';
import { ChevronDown, ShieldAlert } from 'lucide-react';
import type { ReactNode } from 'react';
import { toast } from 'sonner';
import { Button } from '@/components/ui/button';
import { securityDetails } from '@/lib/security-details';

type Details = ReturnType<typeof securityDetails>;

function Feedback({ action, details }: { action: string; details: Details }) {
    const form = useForm({ scope: 'issue', days: 7 });
    const style =
        'mt-1 h-9 w-full rounded-lg border bg-background px-2 text-sm text-foreground';

    return (
        <details className="group/feedback border-t">
            <summary className="flex cursor-pointer list-none items-center justify-between gap-2 px-5 py-3 text-sm text-muted-foreground hover:text-foreground [&::-webkit-details-marker]:hidden">
                Mark as false positive
                <ChevronDown className="size-4 transition-transform group-open/feedback:rotate-180" />
            </summary>
            <form
                className="space-y-3 px-5 pb-5 text-sm"
                onSubmit={(event) => {
                    event.preventDefault();
                    form.post(action, {
                        preserveScroll: true,
                        onSuccess: () =>
                            toast.success('False positive recorded'),
                    });
                }}
            >
                <div className="flex flex-wrap gap-3">
                    <label className="min-w-0 flex-auto text-xs text-muted-foreground">
                        Apply to
                        <select
                            className={style}
                            value={form.data.scope}
                            onChange={(e) =>
                                form.setData('scope', e.target.value)
                            }
                        >
                            <option value="issue">This issue only</option>
                            {details.route && (
                                <option value="route">
                                    This rule on this route
                                </option>
                            )}
                            {details.route && details.field && (
                                <option value="field">
                                    This rule on this field and route
                                </option>
                            )}
                        </select>
                    </label>

                    <label className="text-xs text-muted-foreground">
                        Ignore for
                        <select
                            className={style}
                            value={form.data.days}
                            onChange={(e) =>
                                form.setData('days', Number(e.target.value))
                            }
                        >
                            <option value={1}>1 day</option>
                            <option value={7}>7 days</option>
                            <option value={30}>30 days</option>
                        </select>
                    </label>
                </div>
                <p className="text-xs leading-5 [overflow-wrap:anywhere] text-muted-foreground">
                    {form.data.scope !== 'issue' ? (
                        <>
                            Suppress matching findings on{' '}
                            <code>{details.route}</code>
                            {form.data.scope === 'field' && (
                                <>
                                    {' '}
                                    for <code>{details.field}</code>
                                </>
                            )}{' '}
                            for the selected period.
                        </>
                    ) : (
                        'Suppress matching detections for this issue during the selected period. Request history is kept.'
                    )}
                </p>
                {Object.values(form.errors).map((message) => (
                    <p
                        key={message}
                        role="alert"
                        className="text-xs text-destructive"
                    >
                        {message}
                    </p>
                ))}
                <Button type="submit" size="sm" disabled={form.processing}>
                    {form.processing ? 'Saving…' : 'Confirm false positive'}
                </Button>
            </form>
        </details>
    );
}

export function SecurityFinding({
    payload,
    feedback,
    request,
    children,
}: {
    payload: Record<string, unknown>;
    feedback?: string;
    request?: string;
    children?: ReactNode;
}) {
    const d = securityDetails(payload);
    const risk = d.risk?.toLowerCase();
    const color =
        risk === 'critical' || risk === 'high'
            ? 'text-rose-600 dark:text-rose-400'
            : risk === 'medium'
              ? 'text-amber-600 dark:text-amber-400'
              : '';

    return (
        <section
            className="min-w-0 overflow-hidden rounded-xl border bg-card [overflow-wrap:anywhere]"
            aria-label="Security assessment"
        >
            <div className="flex flex-wrap items-center justify-between gap-3 border-b px-5 py-4">
                <h2 className="flex items-center gap-2 text-sm font-semibold">
                    <ShieldAlert className={'size-4 ' + color} />
                    Security assessment
                </h2>
                {children}
            </div>
            {(payload._security_mode === 'shadow' ||
                payload._security_mode === 'suppressed') && (
                <p className="border-b bg-muted/30 px-5 py-3 text-sm text-muted-foreground">
                    {payload._security_mode === 'shadow'
                        ? 'Shadow mode · Recorded for review only.'
                        : 'Suppressed by a temporary project exception.'}{' '}
                    No issue or alert was created.
                </p>
            )}
            <dl className="grid grid-cols-2 gap-4 px-5 py-4 sm:grid-cols-3">
                {[
                    ['Severity', d.risk],
                    ['Confidence', d.confidence],
                    ['Observed impact', d.impact],
                ].map(([label, value]) => (
                    <div
                        key={label}
                        className={
                            label === 'Observed impact'
                                ? 'col-span-2 sm:col-span-1'
                                : ''
                        }
                    >
                        <dt className="text-xs text-muted-foreground">
                            {label}
                        </dt>
                        <dd
                            className={
                                'mt-1 text-sm font-semibold first-letter:uppercase ' +
                                (label === 'Severity' ? color : '')
                            }
                        >
                            {value || 'Unknown'}
                        </dd>
                    </div>
                ))}
            </dl>
            {(d.score != null || d.reputation != null) && (
                <div className="flex flex-wrap gap-x-5 gap-y-1 px-5 pb-4 text-xs text-muted-foreground tabular-nums">
                    {d.score != null && (
                        <span>
                            {'_security_reputation' in payload
                                ? 'Event score'
                                : 'Legacy score'}{' '}
                            <strong className="font-medium text-foreground">
                                {d.score.toLocaleString()}
                            </strong>
                        </span>
                    )}
                    {d.reputation != null && (
                        <span>
                            Source risk{' '}
                            <strong className="font-medium text-foreground">
                                {d.reputation}/100
                            </strong>
                        </span>
                    )}
                </div>
            )}
            {(d.threats.length > 0 || d.reasons.length > 0) && (
                <div className="space-y-3 border-t px-5 py-4">
                    <h3 className="text-sm font-semibold">
                        Detection evidence
                    </h3>
                    {!!d.threats.length && (
                        <ul className="flex flex-wrap gap-2">
                            {d.threats.map((rule, i) => (
                                <li
                                    key={i}
                                    className="rounded-md border bg-muted/30 px-2 py-1 text-xs first-letter:uppercase"
                                >
                                    {[rule.name, rule.source, rule.field]
                                        .filter(Boolean)
                                        .join(' · ')}
                                </li>
                            ))}
                        </ul>
                    )}
                    {!!d.reasons.length && (
                        <ul className="list-disc space-y-1 pl-4 text-sm leading-6 text-muted-foreground">
                            {d.reasons.map((reason, i) => (
                                <li key={i}>{reason}</li>
                            ))}
                        </ul>
                    )}
                </div>
            )}
            {d.recommendation && (
                <div className="border-t bg-muted/20 px-5 py-4">
                    <h3 className="text-sm font-semibold">
                        Recommended action
                    </h3>
                    <p className="mt-1 text-sm leading-6 text-muted-foreground">
                        {d.recommendation}
                    </p>
                </div>
            )}
            {request && (
                <Link
                    href={request}
                    className="block border-t px-5 py-3 text-xs font-medium text-primary hover:underline"
                >
                    View request ↗
                </Link>
            )}
            {feedback && <Feedback action={feedback} details={d} />}
        </section>
    );
}
