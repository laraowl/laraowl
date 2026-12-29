import { Head, Link, router, usePage } from '@inertiajs/react';
import {
    ArrowLeftRight,
    ArrowUpRight,
    ShieldAlert,
    ChartNoAxesCombined,
    GitBranch,
    TriangleAlert,
} from 'lucide-react';
import { Package } from 'lucide-react';
import type { ReactNode } from 'react';
import { Dependencies } from '@/components/dependency-health';
import type { Report } from '@/components/dependency-health';
import { Overview } from '@/components/insights/overview';
import type { OverviewData } from '@/components/insights/overview';
import { field } from '@/components/insights/shared';
import type { Href, Periods, Tab } from '@/components/insights/shared';
import { PeriodComparison, VersionPanel } from '@/components/insights/versions';
import type { Versions } from '@/components/insights/versions';
import AppLayout from '@/layouts/app-layout';

const tabs = [
    ['overview', 'Overview', ChartNoAxesCombined],
    ['releases', 'Releases', GitBranch],
    ['comparisons', 'Comparisons', ArrowLeftRight],
    ['regressions', 'Regressions', TriangleAlert],
    ['dependencies', 'Dependencies', Package],
] as const;

type SecuritySummary = {
    open: number;
    critical: number;
    resolved: number;
    observed?: number;
};
function SecurityOverview({
    summary,
    path,
}: {
    summary: SecuritySummary;
    path: string;
}) {
    return (
        <section
            className="rounded-xl border bg-card"
            aria-label="Project security"
        >
            <div className="flex items-center justify-between gap-3 border-b px-5 py-4">
                <h2 className="flex items-center gap-2 text-sm font-semibold">
                    <ShieldAlert className="size-4 text-muted-foreground" />{' '}
                    Security
                </h2>
                <Link
                    className="inline-flex items-center gap-1 text-xs font-medium hover:underline"
                    href={path.replace(
                        /\/insights$/,
                        '/issues?type=security&status=all',
                    )}
                >
                    View issues <ArrowUpRight className="size-3.5" />
                </Link>
            </div>
            <dl
                className={
                    'grid gap-4 p-5 ' +
                    (summary.observed == null
                        ? 'grid-cols-3'
                        : 'grid-cols-2 sm:grid-cols-4')
                }
            >
                {Object.entries({
                    Open: summary.open,
                    Critical: summary.critical,
                    Resolved: summary.resolved,
                    'Observed · 24h': summary.observed,
                }).map(
                    ([label, value]) =>
                        value != null && (
                            <div key={label}>
                                <dt className="text-xs text-muted-foreground">
                                    {label}
                                </dt>
                                <dd
                                    className={
                                        'mt-1 text-xl font-semibold tabular-nums ' +
                                        (label === 'Critical' && value > 0
                                            ? 'text-rose-600 dark:text-rose-400'
                                            : '')
                                    }
                                >
                                    {value.toLocaleString()}
                                </dd>
                            </div>
                        ),
                )}
            </dl>
        </section>
    );
}

type Filters = {
    securitySummary?: SecuritySummary;
    hours: number;
    trace: string | null;
    scope?: string | null;
    release?: string | null;
    base?: string | null;
};
type Props = Filters &
    (
        | ({
              tab: 'overview';
              versions?: never;
              periods?: never;
          } & OverviewData)
        | {
              tab: Exclude<Tab, 'overview' | 'dependencies'>;
              versions: Versions;
              periods?: never;
          }
        | {
              tab: 'dependencies';
              dependencies: Report;
              periods?: never;
              versions?: never;
          }
        | { tab: 'comparisons'; periods: Periods; versions?: never }
    );

export default function Insights(props: Props) {
    const { tab, versions, periods, release, base, hours, trace } = props;
    const path = usePage().url.split(/[?#]/)[0];
    const scope = versions?.scope ?? props.scope;
    const href: Href = (dest, params = {}) => {
        const query = new URLSearchParams();
        const values = {
            tab: dest,
            hours: hours === 24 ? null : hours,
            trace,
            scope,
            release,
            base,
            ...params,
        };

        for (const [key, value] of Object.entries(values)) {
            if (value != null) {
                query.set(key, String(value));
            }
        }

        return path + '?' + query.toString();
    };
    const current = tabs.find(([key]) => key === tab)!;

    return (
        <>
            <Head title={current[1] + ' · Insights'} />
            <div className="min-w-0 space-y-6 pb-8">
                <header className="flex flex-wrap items-center justify-between gap-4">
                    <div>
                        <h1 className="text-2xl font-semibold tracking-tight">
                            Insights
                        </h1>
                        <p className="mt-1 text-sm text-muted-foreground">
                            Monitor performance and see what changed between
                            releases.
                        </p>
                    </div>
                    {versions && versions.scopes.length > 0 && (
                        <label className="grid max-w-full min-w-0 gap-1.5 text-xs font-medium text-muted-foreground">
                            Service and environment
                            <select
                                className={field + ' w-full sm:max-w-80'}
                                aria-label="Service and environment"
                                value={scope ?? ''}
                                onChange={(e) =>
                                    router.visit(
                                        href(tab, {
                                            scope: e.target.value,
                                            release: null,
                                            base: null,
                                        }),
                                    )
                                }
                            >
                                {versions.scopes.map((s) => (
                                    <option key={s.scope} value={s.scope}>
                                        {s.service || 'Default service'} ·{' '}
                                        {s.environment ||
                                            'Unspecified environment'}
                                    </option>
                                ))}
                            </select>
                        </label>
                    )}
                </header>
                <nav
                    aria-label="Insight views"
                    className="grid grid-cols-2 gap-1 rounded-xl border bg-muted/30 p-1 sm:flex sm:flex-wrap sm:gap-4 sm:rounded-none sm:border-0 sm:border-b sm:bg-transparent sm:p-0"
                >
                    {tabs.map(([key, label, Icon]) => (
                        <Link
                            key={key}
                            href={href(key)}
                            aria-current={key === tab ? 'page' : undefined}
                            className={
                                'inline-flex min-h-10 items-center justify-center gap-2 rounded-lg px-1.5 text-sm font-medium transition-colors sm:-mb-px sm:rounded-none sm:border-b-2 sm:px-1 sm:pb-3 ' +
                                (tab === key
                                    ? 'border-foreground bg-muted text-foreground sm:bg-transparent'
                                    : 'border-transparent text-muted-foreground hover:text-foreground')
                            }
                        >
                            <Icon className="size-4 shrink-0" />
                            {label}
                        </Link>
                    ))}
                </nav>
                {tab === 'comparisons' && (
                    <nav
                        aria-label="Compare by"
                        className="inline-flex rounded-lg border bg-muted/30 p-1 text-sm"
                    >
                        {(['versions', 'periods'] as const).map((mode) => {
                            const active = (mode === 'periods') === !!periods;

                            return (
                                <Link
                                    key={mode}
                                    href={href('comparisons', { mode })}
                                    aria-current={active ? 'page' : undefined}
                                    className={
                                        'rounded-md px-4 py-2 font-medium ' +
                                        (active
                                            ? 'bg-muted shadow-sm'
                                            : 'text-muted-foreground hover:text-foreground')
                                    }
                                >
                                    {mode === 'periods'
                                        ? 'Time periods'
                                        : 'Releases'}
                                </Link>
                            );
                        })}
                    </nav>
                )}
                {props.tab === 'dependencies' ? (
                    <Dependencies report={props.dependencies} path={path} />
                ) : props.tab === 'overview' ? (
                    <>
                        <Overview {...props} href={href} />
                        {props.securitySummary && (
                            <SecurityOverview
                                path={path}
                                summary={props.securitySummary}
                            />
                        )}
                    </>
                ) : periods ? (
                    <PeriodComparison periods={periods} href={href} />
                ) : (
                    <VersionPanel
                        data={props.versions}
                        href={href}
                        tab={props.tab}
                        release={release}
                        base={base}
                        path={path}
                    />
                )}
            </div>
        </>
    );
}
Insights.layout = (page: ReactNode) => (
    <AppLayout breadcrumbs={[{ title: 'Insights', href: '#' }]}>
        {page}
    </AppLayout>
);
