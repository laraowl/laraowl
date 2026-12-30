import { Link, router, usePage } from '@inertiajs/react';
import { ChevronRight, Package, ShieldAlert } from 'lucide-react';
import { useState } from 'react';
import { displayTime, useDisplayZone } from '@/lib/display-time';

type Finding = {
    ref: string;
    ids?: string[];
    affected?: string[];
    severity: string;
    summary: string;
    fixed: string | null;
    issue?: number;
    type: string;
};
type PackageRow = {
    name: string;
    version: string;
    kind: string;
    unknown: boolean;
    previous: string[];
    findings: Finding[];
    lifecycle?: {
        status: string;
        until: string | null;
        latest: string | null;
        synced?: string;
        provider?: string;
        fresh: boolean;
    };
};
type Snapshot = {
    id: number;
    service: string;
    environment: string;
    release: string;
    ecosystem: string;
    seen_at: string;
};
export type Report = {
    instances: Snapshot[];
    selected?: number;
    items: PackageRow[];
    source?: string;
    omitted?: number;
    pending?: boolean;
    stale?: boolean;
    fresh?: boolean;
    synced?: string;
    checked?: string;
    previous?: string | null;
    removed?: string[];
};
const card = 'overflow-hidden rounded-xl border bg-card';
const colors: Record<string, string> = {
    critical: 'text-rose-500',
    high: 'text-orange-500',
    medium: 'text-amber-500',
    low: 'text-blue-500',
};
export function DependencyBanner({
    count,
    path,
}: {
    count: number;
    path: string;
}) {
    if (!count) {
        return null;
    }

    return (
        <Link
            href={path + '/insights?tab=dependencies'}
            className="flex items-center gap-3 rounded-xl border border-amber-500/30 bg-amber-500/5 px-5 py-4 text-sm hover:bg-amber-500/10"
        >
            <ShieldAlert className="size-5 shrink-0 text-amber-500" />
            <span className="flex-1 font-medium">
                Review {count} high or critical dependency{' '}
                {count === 1 ? 'finding' : 'findings'}
            </span>
            <ChevronRight className="size-4" />
        </Link>
    );
}
function Evidence({ item }: { item: Finding }) {
    return (
        <div className="space-y-2 text-sm [overflow-wrap:anywhere]">
            <div className="flex flex-wrap items-center gap-3 text-xs">
                <span
                    className={
                        'font-semibold uppercase ' +
                        (colors[item.severity] ?? 'text-muted-foreground')
                    }
                >
                    {item.severity}
                </span>
                {item.ref === 'EOL'
                    ? 'Support policy'
                    : (item.ids ?? [item.ref]).map((id) => (
                          <a
                              key={id}
                              className="underline"
                              href={
                                  (id.startsWith('PKSA-')
                                      ? 'https://packagist.org/security-advisories/'
                                      : id.startsWith('CVE-')
                                        ? 'https://www.cve.org/CVERecord?id='
                                        : id.startsWith('GHSA-')
                                          ? 'https://github.com/advisories/'
                                          : 'https://osv.dev/vulnerability/') +
                                  encodeURIComponent(id)
                              }
                              target="_blank"
                              rel="noreferrer"
                          >
                              {id} ↗
                          </a>
                      ))}
            </div>
            <p>{item.summary}</p>
            {!!item.affected?.length && (
                <p className="text-xs text-muted-foreground">
                    Affected versions · <code>{item.affected.join(' · ')}</code>
                </p>
            )}
            {item.ref !== 'EOL' && (
                <p className="text-xs text-muted-foreground">
                    {item.fixed
                        ? 'Patched in ' +
                          item.fixed +
                          ' for this range. Check compatibility before upgrading.'
                        : 'No confirmed patch for this range.'}{' '}
                    Version match only. Reachability unknown.
                </p>
            )}
        </div>
    );
}
export function DependencyIssue({
    path,
    number,
    manage,
}: {
    path: string;
    number: number;
    manage: boolean;
}) {
    const { dependency } = usePage<{
        dependency: Finding & {
            package: string;
            instance_ids?: number[];
            versions: string[];
            instances: string[];
            environment: string;
            service: string;
            muted?: string;
            resolved?: string;
            reason?: string;
        };
    }>().props;
    const zone = useDisplayZone();

    if (!dependency) {
        return <p>Dependency details unavailable.</p>;
    }

    return (
        <section className={card}>
            <div className="flex flex-wrap items-center gap-2 border-b px-5 py-4">
                <Package className="size-4" />
                <h2 className="font-semibold [overflow-wrap:anywhere]">
                    {dependency.package}
                </h2>
                <span className="text-sm text-muted-foreground">
                    {dependency.versions.join(', ')}
                </span>
            </div>
            <div className="space-y-4 p-5">
                <Evidence item={dependency} />
                <p className="text-xs text-muted-foreground">
                    {dependency.service} · {dependency.environment} ·{' '}
                    {dependency.instances.length} affected at last detection
                </p>
                <Link
                    className="text-sm underline"
                    href={
                        path +
                        '/insights?tab=dependencies&instance=' +
                        (dependency.instance_ids?.[0] ?? '')
                    }
                >
                    Review inventory
                </Link>
                {dependency.muted && (
                    <p className="text-sm">
                        Muted until {displayTime(dependency.muted, zone)} ·{' '}
                        {dependency.reason}
                    </p>
                )}
                {manage && !dependency.resolved && (
                    <form
                        className="flex flex-wrap gap-2 border-t pt-4 text-sm"
                        onSubmit={(e) => {
                            e.preventDefault();
                            const form = new FormData(e.currentTarget);
                            router.post(
                                path + '/issues/' + number + '/dependency-mute',
                                {
                                    days: Number(form.get('days')),
                                    reason: String(form.get('reason')),
                                },
                            );
                        }}
                    >
                        <input
                            className="min-w-0 flex-1 rounded-md border bg-transparent px-3 py-2"
                            name="reason"
                            aria-label="Mute reason"
                            placeholder="Reason for muting"
                            maxLength={180}
                            required
                        />
                        <select
                            className="rounded-md border bg-card px-2"
                            name="days"
                            aria-label="Mute duration"
                        >
                            {[1, 7, 30].map((d) => (
                                <option key={d} value={d}>
                                    {d}d
                                </option>
                            ))}
                        </select>
                        <button className="rounded-md bg-primary px-3 py-2 text-primary-foreground">
                            Mute alerts
                        </button>
                    </form>
                )}
            </div>
        </section>
    );
}
export function Dependencies({
    report: r,
    path,
}: {
    report: Report;
    path: string;
}) {
    const zone = useDisplayZone();
    const [search, setSearch] = useState('');
    const [status, setStatus] = useState('All');
    const [limit, setLimit] = useState(30);
    const base = path.replace(/\/insights$/, '');

    if (!r.instances.length) {
        return (
            <div className={card + ' p-6 text-sm'}>
                No inventory received. Enable dependency monitoring and run the
                SDK scheduler.
            </div>
        );
    }

    const label = (p: PackageRow) =>
        p.findings.length
            ? p.findings
                  .map((f) => f.severity)
                  .sort(
                      (a, b) =>
                          [
                              'critical',
                              'high',
                              'medium',
                              'low',
                              'unknown',
                          ].indexOf(a) -
                          [
                              'critical',
                              'high',
                              'medium',
                              'low',
                              'unknown',
                          ].indexOf(b),
                  )[0]
            : p.unknown || !r.fresh || r.stale
              ? 'unknown'
              : 'No known matches';
    const list = r.items
        .filter(
            (p) =>
                p.name.toLowerCase().includes(search.toLowerCase()) &&
                (status === 'All' ||
                    (status === 'Findings' && p.findings.length) ||
                    (status === 'Changes' &&
                        r.previous != null &&
                        !p.previous.includes(p.version)) ||
                    label(p) === status),
        )
        .sort(
            (a, b) =>
                b.findings.length - a.findings.length ||
                a.name.localeCompare(b.name),
        );

    return (
        <section className={card}>
            <div className="flex flex-wrap items-center gap-3 border-b p-5">
                <Package className="size-5" />
                <h2 className="flex-1 font-semibold">Dependencies</h2>
                <select
                    aria-label="Service, environment and instance"
                    value={r.selected ?? ''}
                    className="max-w-full rounded-lg border bg-card px-3 py-2 text-sm"
                    onChange={(e) =>
                        router.get(path, {
                            tab: 'dependencies',
                            instance: e.target.value,
                        })
                    }
                >
                    {r.instances.map((s) => (
                        <option key={s.id} value={s.id}>
                            {s.service} · {s.environment} · {s.ecosystem} ·{' '}
                            {s.release || 'unversioned'} · #{s.id}
                        </option>
                    ))}
                </select>
            </div>
            <div className="space-y-3 p-5 text-sm">
                <p>
                    {r.items.length} monitored ·{' '}
                    {r.items.filter((p) => p.findings.length).length} with
                    findings · {r.omitted} excluded · {r.source}
                </p>
                <p className="text-xs text-muted-foreground">
                    Checked {displayTime(r.checked, zone)} · OSV sync{' '}
                    {displayTime(r.synced, zone)} · Current inventory across
                    time filters
                </p>
                {(!r.fresh ||
                    r.pending ||
                    r.stale ||
                    r.source === 'runtime' ||
                    r.source === 'lock') && (
                    <p className="rounded-lg bg-amber-500/10 p-3 text-amber-600 dark:text-amber-400">
                        {r.pending ? 'Review pending. ' : ''}
                        {r.stale ? 'Inventory is stale. ' : ''}
                        {!r.fresh ? 'Advisories unavailable or stale. ' : ''}
                        {r.source === 'runtime'
                            ? 'Runtime only. Import build metadata for packages. '
                            : r.source === 'lock'
                              ? 'Lock file only. Installed versions unconfirmed.'
                              : ''}
                    </p>
                )}
                {r.previous != null && !r.pending && (
                    <details>
                        <summary className="cursor-pointer">
                            Since {r.previous || 'previous snapshot'} ·{' '}
                            {r.items.filter((p) => !p.previous.length).length}{' '}
                            added ·{' '}
                            {
                                r.items.filter(
                                    (p) =>
                                        p.previous.length &&
                                        !p.previous.includes(p.version),
                                ).length
                            }{' '}
                            updated · {r.removed?.length} removed
                        </summary>
                        <p className="mt-2 text-xs [overflow-wrap:anywhere]">
                            Removed from inventory ·{' '}
                            {r.removed?.join(', ') || 'None'}
                        </p>
                    </details>
                )}
                <div className="flex flex-wrap gap-2">
                    <input
                        className="min-w-0 flex-1 rounded-lg border bg-transparent px-3 py-2"
                        placeholder="Search packages"
                        aria-label="Search packages"
                        value={search}
                        onChange={(e) => setSearch(e.target.value)}
                    />
                    <select
                        className="rounded-lg border bg-card px-2 py-2 capitalize"
                        aria-label="Filter findings"
                        value={status}
                        onChange={(e) => setStatus(e.target.value)}
                    >
                        {[
                            'All',
                            'Findings',
                            'critical',
                            'high',
                            'medium',
                            'low',
                            'unknown',
                            'Changes',
                        ].map((v) => (
                            <option key={v}>{v}</option>
                        ))}
                    </select>
                </div>
            </div>
            <div className="divide-y border-t">
                {list.slice(0, limit).map((p, i) => (
                    <details key={p.name + p.version + i} className="group">
                        <summary className="flex cursor-pointer list-none flex-wrap items-center gap-3 px-5 py-3 text-sm hover:bg-muted/40">
                            <ChevronRight className="size-4 text-muted-foreground group-open:rotate-90" />
                            <span className="min-w-32 flex-1 font-medium [overflow-wrap:anywhere]">
                                {p.name}
                                <span className="block text-xs text-muted-foreground">
                                    {p.kind} {p.lifecycle?.status}
                                </span>
                            </span>
                            <span className="font-mono text-xs [overflow-wrap:anywhere]">
                                {p.version}
                            </span>
                            <span
                                className={
                                    'text-xs font-semibold capitalize ' +
                                    (colors[label(p)] ??
                                        'text-muted-foreground')
                                }
                            >
                                {label(p)}
                            </span>
                        </summary>
                        <div className="space-y-4 bg-muted/20 px-5 py-4 text-xs">
                            {p.previous.length > 0 && (
                                <p>Previously {p.previous.join(', ')}</p>
                            )}
                            {p.lifecycle && (
                                <div className="space-y-1">
                                    {p.lifecycle.latest && (
                                        <p>
                                            Latest in this series ·{' '}
                                            {p.lifecycle.latest}
                                        </p>
                                    )}
                                    <p>
                                        {p.lifecycle.until
                                            ? 'Security support end · ' +
                                              p.lifecycle.until
                                            : 'No confirmed end-of-support date'}
                                    </p>
                                    {p.lifecycle.synced && (
                                        <p className="text-muted-foreground">
                                            {p.lifecycle.provider === 'official'
                                                ? 'Official support data'
                                                : 'endoflife.date'}{' '}
                                            ·{' '}
                                            {displayTime(
                                                p.lifecycle.synced,
                                                zone,
                                            )}
                                        </p>
                                    )}
                                    {!p.lifecycle.fresh && (
                                        <p>
                                            Support data unavailable or stale.
                                            No new support alerts.
                                        </p>
                                    )}
                                </div>
                            )}
                            {!p.findings.length && (
                                <p>
                                    {label(p) === 'unknown'
                                        ? 'Coverage incomplete.'
                                        : 'No matching published advisory in the current feed.'}
                                </p>
                            )}
                            {p.findings.map((f) => (
                                <div key={f.ref} className="space-y-2">
                                    <Evidence item={f} />
                                    {f.issue && (
                                        <Link
                                            className="underline"
                                            href={base + '/issues/' + f.issue}
                                        >
                                            Issue #{f.issue} ↗
                                        </Link>
                                    )}
                                </div>
                            ))}
                        </div>
                    </details>
                ))}
            </div>
            {!list.length && (
                <p className="p-5 text-sm text-muted-foreground">
                    No matching packages.
                </p>
            )}
            {list.length > limit && (
                <button
                    className="w-full border-t py-3 text-sm"
                    onClick={() => setLimit(limit + 30)}
                >
                    Show more
                </button>
            )}
        </section>
    );
}
