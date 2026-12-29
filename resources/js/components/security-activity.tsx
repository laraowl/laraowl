import { Link } from '@inertiajs/react';
import { ArrowUpRight, ChevronDown, Radar } from 'lucide-react';
import { useEffect, useState } from 'react';
import { LoadingState } from '@/components/empty-state';

type Attempt = {
    id: string;
    time: number | null;
    method: string;
    path: string | null;
    status: number | null;
    ip: string | null;
    agent: string | null;
};
type Summary = {
    sample: number;
    limited: boolean;
    unique: number;
    masked: number;
    success: number;
    errors: number;
    paths: { id: string; path: string; statuses: number[]; count: number }[];
};
type Result = {
    items: Attempt[];
    next: string | null;
    summary?: Summary;
    window?: Attempt[];
};
const size = 20;
function Status({ code }: { code: number | null }) {
    return (
        <span
            className={
                'rounded px-1.5 py-0.5 font-mono text-xs ' +
                (code && code >= 500
                    ? 'bg-rose-500/10 text-rose-600 dark:text-rose-400'
                    : code && code >= 200 && code < 300
                      ? 'bg-amber-500/10 text-amber-700 dark:text-amber-300'
                      : 'bg-muted text-muted-foreground')
            }
        >
            {code ?? '—'}
        </span>
    );
}

export function SecurityActivity({
    base,
    number,
}: {
    base: string;
    number: number;
}) {
    const [data, setData] = useState<Result>();
    const [expanded, setExpanded] = useState(false);
    const [busy, setBusy] = useState(true);
    const [failed, setFailed] = useState(false);
    const [retry, setRetry] = useState(0);
    const [view, setView] = useState('Targeted paths');
    const [pathsPage, setPathsPage] = useState(0);
    const [cursors, setCursors] = useState<string[]>([]);
    const cursor = cursors.at(-1);
    useEffect(() => {
        const ctrl = new AbortController();
        const url =
            base +
            '/issues/' +
            number +
            '/security-activity' +
            (cursor ? '?before=' + encodeURIComponent(cursor) : '');
        fetch(url, {
            signal: ctrl.signal,
            headers: { Accept: 'application/json' },
            cache: 'no-store',
            mode: 'same-origin',
        })
            .then(async (response) => {
                if (!response.ok) {
                    throw Error();
                }

                const result: Result = await response.json();

                if (
                    !Array.isArray(result.items) ||
                    (!cursor && !result.summary)
                ) {
                    throw Error();
                }

                if (!ctrl.signal.aborted) {
                    setData((old) => ({ ...old, ...result }));
                }
            })
            .catch(() => {
                if (!ctrl.signal.aborted) {
                    setFailed(true);
                }
            })
            .finally(() => {
                if (!ctrl.signal.aborted) {
                    setBusy(false);
                }
            });

        return () => ctrl.abort();
    }, [base, number, cursor, retry]);
    const summary = data?.summary;
    const pathView = view === 'Targeted paths';
    const timeline = view === 'Request timeline';
    const rows = (timeline ? data?.items : data?.window) ?? [];
    const page = pathView ? pathsPage : cursors.length;
    const next = pathView
        ? (pathsPage + 1) * size < (summary?.paths.length ?? 0)
        : !!data?.next;
    const link = (id: string) => base + '/records/' + id;
    const latest = (view === 'Latest scan' ? data?.window : data?.items)?.[0];
    const nav = (forward: boolean) => {
        if (pathView) {
            setPathsPage(page + (forward ? 1 : -1));

            return;
        }

        setBusy(true);
        setFailed(false);
        setCursors(
            forward && data?.next
                ? [...cursors, data.next]
                : cursors.slice(0, -1),
        );
    };

    return (
        <section
            className="overflow-hidden rounded-2xl border bg-card text-sm"
            aria-label="Attack activity"
            aria-busy={busy}
        >
            <div className="flex flex-wrap items-center justify-between gap-2 px-4 py-3 sm:px-5">
                <h2 className="flex items-center gap-2 font-semibold">
                    <Radar className="size-4 text-muted-foreground" />
                    Attack activity
                </h2>
                {!!summary?.sample && !failed && (
                    <button
                        type="button"
                        aria-expanded={expanded}
                        className="inline-flex min-h-8 items-center gap-1 rounded-md px-2 text-xs font-medium text-muted-foreground hover:bg-muted hover:text-foreground"
                        onClick={() => setExpanded((open) => !open)}
                    >
                        {expanded ? 'Hide details' : 'View details'}
                        <ChevronDown
                            className={
                                'size-4 transition-transform ' +
                                (expanded ? 'rotate-180' : '')
                            }
                        />
                    </button>
                )}
            </div>
            {failed ? (
                <div className="p-5">
                    Activity unavailable.{' '}
                    <button
                        className="underline"
                        onClick={() => {
                            setFailed(false);
                            setBusy(true);
                            setRetry(retry + 1);
                        }}
                    >
                        Try again
                    </button>
                </div>
            ) : !summary ? (
                <LoadingState label="Loading requests…" />
            ) : !summary.sample ? (
                <p className="p-5 text-muted-foreground">
                    No retained HTTP requests linked to this issue. Application
                    events may have no matching request.
                </p>
            ) : (
                <>
                    <dl className="grid grid-cols-2 gap-x-5 gap-y-2 px-4 pb-3 sm:grid-cols-4 sm:px-5">
                        {(
                            [
                                [
                                    summary.limited
                                        ? 'Recent sample'
                                        : 'Reviewed',
                                    summary.sample,
                                ],
                                ['Distinct visible paths', summary.unique],
                                ['2xx responses', summary.success],
                                ['5xx errors', summary.errors],
                            ] as const
                        ).map(([k, v]) => (
                            <div
                                key={k}
                                className="flex items-baseline justify-between gap-1 sm:block"
                            >
                                <dt className="text-xs text-muted-foreground">
                                    {k}
                                </dt>
                                <dd className="text-base font-semibold tabular-nums">
                                    {v.toLocaleString()}
                                </dd>
                            </div>
                        ))}
                    </dl>
                    {expanded && (
                        <>
                            <p className="px-4 pb-3 text-xs leading-5 text-muted-foreground sm:px-5">
                                {summary.limited
                                    ? 'Latest 200 linked requests plus retained scan evidence.'
                                    : 'Retained requests and scan evidence.'}{' '}
                                Paths omit query strings.{' '}
                                {summary.masked > 0 && (
                                    <>
                                        {summary.masked} masked or missing paths
                                        excluded from the distinct count.{' '}
                                    </>
                                )}{' '}
                                A 2xx response alone does not confirm
                                unauthorized access.
                            </p>
                            <div className="flex flex-wrap gap-1 border-y bg-muted/20 px-4 py-2">
                                {[
                                    'Targeted paths',
                                    'Request timeline',
                                    ...(data?.window?.length
                                        ? ['Latest scan']
                                        : []),
                                ].map((name) => (
                                    <button
                                        key={name}
                                        aria-pressed={name === view}
                                        className={
                                            'rounded-md px-3 py-2 text-xs font-medium ' +
                                            (view === name
                                                ? 'bg-muted text-foreground'
                                                : 'text-muted-foreground hover:text-foreground')
                                        }
                                        onClick={() => setView(name)}
                                    >
                                        {name}
                                    </button>
                                ))}
                            </div>
                            <div
                                key={view + '-' + page}
                                className="max-h-[min(40dvh,18rem)] overflow-y-auto"
                                role="region"
                                aria-label={view}
                                tabIndex={0}
                            >
                                {pathView ? (
                                    <div>
                                        {summary.paths.length === 0 && (
                                            <p className="px-5 py-4 text-muted-foreground">
                                                Paths unavailable. Open the
                                                timeline to inspect retained
                                                requests.
                                            </p>
                                        )}
                                        {summary.paths
                                            .slice(
                                                page * size,
                                                page * size + size,
                                            )
                                            .map((group) => (
                                                <Link
                                                    key={group.path}
                                                    href={link(group.id)}
                                                    title="Open a matching request"
                                                    className="flex items-center gap-3 border-b px-4 py-2.5 hover:bg-muted/30 sm:px-5"
                                                >
                                                    <code className="min-w-0 flex-1 text-xs break-all">
                                                        {group.path}
                                                    </code>
                                                    <span className="flex max-w-[35%] flex-wrap gap-1">
                                                        {group.statuses
                                                            .slice(0, 3)
                                                            .map((code) => (
                                                                <Status
                                                                    key={code}
                                                                    code={code}
                                                                />
                                                            ))}
                                                    </span>
                                                    <span className="text-xs tabular-nums">
                                                        {group.count}×
                                                    </span>
                                                    <ArrowUpRight className="size-3.5 shrink-0 text-muted-foreground" />
                                                </Link>
                                            ))}
                                        <button
                                            className="px-5 py-3 text-xs font-medium hover:underline"
                                            onClick={() =>
                                                setView('Request timeline')
                                            }
                                        >
                                            View all linked requests →
                                        </button>
                                    </div>
                                ) : (
                                    <>
                                        <p className="px-5 pt-4 text-xs text-muted-foreground">
                                            {timeline
                                                ? 'Linked requests, newest record first'
                                                : 'Up to 20 retained requests that contributed to the latest detection'}{' '}
                                            · UTC
                                        </p>
                                        {busy ? (
                                            <LoadingState label="Loading details…" />
                                        ) : (
                                            rows.map((item) => (
                                                <Link
                                                    key={item.id}
                                                    href={link(item.id)}
                                                    className="flex items-center gap-3 border-b px-4 py-2.5 hover:bg-muted/30 sm:px-5"
                                                >
                                                    <div className="min-w-0 flex-1">
                                                        <div className="font-mono text-xs break-all">
                                                            <strong>
                                                                {item.method}
                                                            </strong>{' '}
                                                            {item.path ??
                                                                'Path unavailable'}
                                                        </div>
                                                        <div className="mt-1 text-xs break-words text-muted-foreground">
                                                            {item.time
                                                                ? new Date(
                                                                      item.time *
                                                                          1000,
                                                                  )
                                                                      .toISOString()
                                                                      .slice(
                                                                          0,
                                                                          19,
                                                                      )
                                                                      .replace(
                                                                          'T',
                                                                          ' ',
                                                                      )
                                                                : 'Time unavailable'}{' '}
                                                            ·{' '}
                                                            {item.ip ??
                                                                'Masked source'}{' '}
                                                            ·{' '}
                                                            {item.agent ??
                                                                'Agent unavailable'}
                                                        </div>
                                                    </div>
                                                    <Status
                                                        code={item.status}
                                                    />
                                                    <ArrowUpRight className="size-3.5 text-muted-foreground" />
                                                </Link>
                                            ))
                                        )}
                                        {!busy && !rows.length && (
                                            <p className="p-5">
                                                No more retained requests.
                                            </p>
                                        )}
                                    </>
                                )}
                            </div>
                            {(timeline || pathView) && (page > 0 || next) && (
                                <div className="flex items-center justify-between border-t px-5 py-3 text-xs">
                                    <button
                                        disabled={busy || !page}
                                        className="disabled:opacity-40"
                                        onClick={() => nav(false)}
                                    >
                                        Previous
                                    </button>
                                    <span>Page {page + 1}</span>
                                    <button
                                        disabled={busy || !next}
                                        className="disabled:opacity-40"
                                        onClick={() => nav(true)}
                                    >
                                        Next
                                    </button>
                                </div>
                            )}
                            {latest && (
                                <div className="border-t bg-muted/20 px-5 py-3 text-xs text-muted-foreground">
                                    First request on this page ·{' '}
                                    {latest.ip ?? 'Masked'} · User agent ·{' '}
                                    {latest.agent ?? 'Unavailable'}
                                </div>
                            )}
                        </>
                    )}
                </>
            )}
        </section>
    );
}
