import { Head, Link, router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import type { ReactNode } from 'react';
import AppLayout from '@/layouts/app-layout';

const titles = {
    search: 'Global search',
    storage: 'Storage analytics',
    events: 'Custom events',
    inbox: 'Alert inbox',
};
type Item = {
    id: number;
    type?: string;
    title: string;
    time: string;
    trace?: string;
    properties?: Record<string, unknown>;
    message?: string;
    read_at?: string;
};
type Props = {
    mode: keyof typeof titles;
    filters?: { q?: string; period: string };
    storage?: {
        type: string;
        entries: number;
        bytes: number;
        largest: number;
    }[];
    retention?: number;
    unread?: number;
    onlyUnread?: boolean;
    issues?: { id: number; title: string; status: string }[];
    results?: {
        data: Item[];
        next_page_url: string | null;
        prev_page_url: string | null;
    };
};
function size(value: number) {
    const unit = Math.min(4, Math.floor(Math.log2(Math.max(1, value)) / 10));

    return (
        (value / 1024 ** unit).toLocaleString(undefined, {
            maximumFractionDigits: 2,
        }) +
        ' ' +
        ['B', 'KiB', 'MiB', 'GiB', 'TiB'][unit]
    );
}
const button = 'rounded-md border bg-card px-3 py-2 text-sm hover:bg-muted';
export default function Explore({
    mode,
    filters,
    storage,
    retention,
    results,
    issues,
    unread,
    onlyUnread,
}: Props) {
    const [q, setQ] = useState(filters?.q ?? '');
    const [period, setPeriod] = useState(filters?.period ?? '24h');
    const total =
        storage?.reduce((sum, row) => sum + Number(row.bytes), 0) ?? 0;
    const inbox = mode === 'inbox';
    const path = usePage().url.split(/[?#]/)[0];
    const base = path.slice(0, path.lastIndexOf('/'));
    const title = titles[mode];

    return (
        <div className="space-y-5">
            <Head title={title} />
            <div className="flex flex-wrap items-center justify-between gap-3">
                <h1 className="text-2xl font-semibold">{title}</h1>
                {inbox && (
                    <Link
                        className={button}
                        href={onlyUnread ? path : path + '?unread=1'}
                    >
                        {onlyUnread ? 'Show all' : `Unread (${unread})`}
                    </Link>
                )}
            </div>
            {!inbox && (
                <form
                    className="flex flex-wrap gap-2"
                    onSubmit={(e) => {
                        e.preventDefault();
                        router.get(path, { period, q: q.trim() });
                    }}
                >
                    {!storage && (
                        <input
                            className="min-w-0 flex-1 rounded-md border bg-background px-3 py-2 text-sm"
                            aria-label="Search"
                            maxLength={120}
                            required={mode === 'search'}
                            placeholder={
                                mode === 'events'
                                    ? 'Filter by event name'
                                    : 'Route, statement, message, trace or user ID'
                            }
                            value={q}
                            onChange={(e) => setQ(e.target.value)}
                        />
                    )}
                    <select
                        className={button}
                        aria-label="Period"
                        value={period}
                        onChange={(e) => setPeriod(e.target.value)}
                    >
                        <option value="1h">Last hour</option>
                        <option value="24h">24 hours</option>
                        <option value="7d">7 days</option>
                        <option value="30d">30 days</option>
                    </select>
                    <button className="rounded-md bg-primary px-4 py-2 text-sm text-primary-foreground">
                        {mode === 'search' ? 'Search' : 'Apply'}
                    </button>
                </form>
            )}
            {mode === 'search' && (
                <p className="text-sm text-muted-foreground">
                    Search records and up to 10 recent matching issues in this
                    project. Trace and user IDs require an exact match.
                </p>
            )}
            {inbox && (
                <p className="text-sm text-muted-foreground">
                    {unread} unread · Alerts from enabled rules in this project.
                    Read status is personal.
                </p>
            )}
            {storage && (
                <section className="divide-y rounded-xl border bg-card">
                    <div className="space-y-2 p-5">
                        <div className="text-3xl font-semibold">
                            {size(total)}
                        </div>
                        <p className="text-sm text-muted-foreground">
                            Retained JSON payloads · Excludes indexes and
                            database overhead ·{' '}
                            {retention
                                ? retention + ' days retention'
                                : 'No automatic expiry'}
                        </p>
                    </div>
                    {storage.map((row) => (
                        <div className="space-y-2 p-5" key={row.type}>
                            <div className="flex flex-wrap justify-between gap-2">
                                <strong>{row.type}</strong>
                                <span>
                                    {size(row.bytes)} ·{' '}
                                    {((100 * row.bytes) / (total || 1)).toFixed(
                                        1,
                                    )}
                                    %
                                </span>
                            </div>
                            <div className="h-2 rounded bg-muted">
                                <div
                                    className="h-full rounded bg-sky-500"
                                    style={{
                                        width:
                                            (100 * row.bytes) / (total || 1) +
                                            '%',
                                    }}
                                />
                            </div>
                            <div className="text-xs text-muted-foreground">
                                {Number(row.entries).toLocaleString()} records ·{' '}
                                {size(row.bytes / row.entries)} average ·{' '}
                                {size(row.largest)} largest
                            </div>
                        </div>
                    ))}
                </section>
            )}
            {issues?.map((issue) => (
                <Link
                    key={issue.id}
                    className="block rounded-lg border p-4 hover:bg-muted"
                    href={base + '/issues/' + issue.id}
                >
                    Issue · {issue.status} · {issue.title}
                </Link>
            ))}
            {results && (
                <section className="divide-y rounded-xl border bg-card">
                    {results.data.map((item) => (
                        <article
                            key={item.id}
                            className="space-y-2 p-5 break-words"
                        >
                            <div className="flex flex-wrap items-center justify-between gap-2 text-xs text-muted-foreground">
                                <span>
                                    {inbox
                                        ? item.read_at
                                            ? 'Read'
                                            : 'Unread'
                                        : item.type}{' '}
                                    · {new Date(item.time).toLocaleString()}
                                </span>
                                {inbox && (
                                    <button
                                        className={button}
                                        onClick={() =>
                                            router.patch(
                                                path + '/' + item.id,
                                                { read: !item.read_at },
                                                { preserveScroll: true },
                                            )
                                        }
                                    >
                                        Mark {item.read_at ? 'unread' : 'read'}
                                    </button>
                                )}
                            </div>
                            {inbox ? (
                                <>
                                    <strong>{item.title}</strong>
                                    <p className="text-sm">{item.message}</p>
                                </>
                            ) : (
                                <Link
                                    className="block font-medium hover:underline"
                                    href={base + '/records/' + item.id}
                                >
                                    {item.title}
                                </Link>
                            )}
                            {item.trace && (
                                <Link
                                    className="block truncate font-mono text-xs text-sky-500"
                                    href={
                                        base +
                                        '/insights?trace=' +
                                        encodeURIComponent(item.trace) +
                                        '#timeline'
                                    }
                                >
                                    Trace · {item.trace}
                                </Link>
                            )}
                            {item.properties && (
                                <details>
                                    <summary className="cursor-pointer text-sm">
                                        Properties
                                    </summary>
                                    <pre className="mt-2 overflow-auto rounded bg-muted p-3 text-xs">
                                        {JSON.stringify(
                                            item.properties,
                                            null,
                                            2,
                                        )}
                                    </pre>
                                </details>
                            )}
                        </article>
                    ))}
                    {!results.data.length && (
                        <p className="p-5 text-sm text-muted-foreground">
                            {mode === 'events'
                                ? 'No events found. Send an event with LaraowlClient::event() or change the filter.'
                                : inbox
                                  ? 'No matching alerts.'
                                  : 'No matching records.'}
                        </p>
                    )}
                </section>
            )}
            <div className="flex gap-2">
                {results?.prev_page_url && (
                    <Link className={button} href={results.prev_page_url}>
                        Previous
                    </Link>
                )}
                {results?.next_page_url && (
                    <Link className={button} href={results.next_page_url}>
                        Next
                    </Link>
                )}
            </div>
        </div>
    );
}
Explore.layout = (page: ReactNode) => <AppLayout>{page}</AppLayout>;
