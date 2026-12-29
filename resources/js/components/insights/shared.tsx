import type { LucideIcon } from 'lucide-react';
import type { ReactNode } from 'react';

export const field =
    'h-10 min-w-0 max-w-full rounded-lg border border-white/15 bg-[#111] px-3 text-sm text-foreground shadow-sm transition focus-visible:outline-2 focus-visible:outline-sky-400 [color-scheme:dark]';
export const action =
    'inline-flex min-h-10 shrink-0 cursor-pointer items-center justify-center gap-2 rounded-lg bg-foreground px-4 text-sm font-medium text-background hover:opacity-90 disabled:cursor-not-allowed disabled:opacity-50';
export const box = 'min-w-0 rounded-xl border bg-card';
export const number = (n: number) =>
    n.toLocaleString('en-US', { maximumFractionDigits: 3 });
export const metric = (n: number | null, unit = '') =>
    n === null ? '—' : number(n) + unit;
export function Stat({
    icon: Icon,
    title,
    value,
    hint,
}: {
    icon: LucideIcon;
    title: string;
    value: ReactNode;
    hint?: ReactNode;
}) {
    return (
        <div className="min-w-0 space-y-2 p-4 sm:p-5">
            <div className="flex items-center gap-2 text-xs font-medium text-muted-foreground">
                <Icon className="size-4 shrink-0" />
                {title}
            </div>
            <div className="text-xl font-semibold tracking-tight break-words tabular-nums md:text-2xl">
                {value}
            </div>
            {hint && (
                <div className="text-xs text-muted-foreground">{hint}</div>
            )}
        </div>
    );
}
export function Empty({
    icon: Icon,
    title,
    children,
}: {
    icon: LucideIcon;
    title: string;
    children: ReactNode;
}) {
    return (
        <section className={box + ' px-5 py-12 text-center'}>
            <Icon className="mx-auto mb-3 size-6 text-muted-foreground" />
            <h2 className="font-semibold">{title}</h2>
            <p className="mx-auto mt-2 max-w-lg text-sm leading-relaxed text-muted-foreground">
                {children}
            </p>
        </section>
    );
}
export type Totals = {
    requests: number;
    errors: number;
    mean_ms: number | null;
    max_ms: number | null;
};
export type Period = Totals & { start: string; end: string };
export type Periods = {
    days: number;
    max: string;
    before: Period;
    after: Period;
};
export type Tab = 'dependencies' | 'overview' | 'releases' | 'comparisons' | 'regressions';
export type Href = (
    tab: Tab,
    values?: Record<string, string | number | null | undefined>,
) => string;
