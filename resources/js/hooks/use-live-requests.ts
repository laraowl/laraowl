import { useHttp } from '@inertiajs/react';
import {
    useEffect,
    useEffectEvent,
    useState,
    useSyncExternalStore,
} from 'react';

export type LiveRequest = {
    id: number;
    created_at: string;
    method: string;
    path: string;
    route: string | null;
    status_code: number | null;
    duration: number | null;
    ip: string | null;
    server: string | null;
    user: { id: string; name: string | null } | null;
};

export type LiveRequestFilters = {
    status: string | null;
    method: string | null;
    search: string | null;
};

/**
 * How the feed hears about new requests: pushed over Reverb, or polled when
 * the socket is unavailable.
 */
export type LiveTransport = 'websocket' | 'polling';

type FeedResponse = {
    requests: LiveRequest[];
    next_cursor?: string | null;
};

/** Never ask for new requests more often than this. */
const MIN_REFRESH_MS = 1000;

/** How often to ask when there is no socket telling us to. */
export const POLL_INTERVAL_MS = 5000;

/** The most rows the live view keeps in memory. */
export const MAX_ROWS = 1000;

/** How long a newly arrived row stays highlighted. */
const FRESH_HIGHLIGHT_MS = 2500;

function timestampOf(request: LiveRequest): number {
    return Date.parse(request.created_at);
}

function newestFirst(a: LiveRequest, b: LiveRequest): number {
    return timestampOf(b) - timestampOf(a) || b.id - a.id;
}

function socketConnection(): any {
    if (typeof window === 'undefined') {
        return null;
    }

    return window.Echo?.connector?.pusher?.connection ?? null;
}

function subscribeToSocket(onChange: () => void): () => void {
    const connection = socketConnection();

    connection?.bind('state_change', onChange);

    return () => connection?.unbind('state_change', onChange);
}

function isSocketConnected(): boolean {
    return socketConnection()?.state === 'connected';
}

function withQuery(
    url: string,
    query: Record<string, string | number>,
): string {
    const target = new URL(url, window.location.origin);

    Object.entries(query).forEach(([key, value]) =>
        target.searchParams.set(key, String(value)),
    );

    return `${target.pathname}${target.search}`;
}

/**
 * Keep a project's individual requests flowing into view as they are
 * ingested, with older pages loadable on demand.
 */
export function useLiveRequests({
    projectId,
    feedUrl,
    initialRequests,
    initialCursor,
}: {
    projectId?: number | string;
    feedUrl: string;
    initialRequests: LiveRequest[];
    initialCursor: string | null;
}) {
    const { get } = useHttp<Record<string, never>, FeedResponse>();

    const [requests, setRequests] = useState<LiveRequest[]>(initialRequests);
    const [nextCursor, setNextCursor] = useState<string | null>(initialCursor);
    const [freshIds, setFreshIds] = useState<ReadonlySet<number>>(
        () => new Set(),
    );
    const [paused, setPaused] = useState(false);
    const [loadingOlder, setLoadingOlder] = useState(false);
    const [failing, setFailing] = useState(false);
    // The server has no socket, so hydration starts from "not connected"
    // and React moves to the live state straight after.
    const socketConnected = useSyncExternalStore(
        subscribeToSocket,
        isSocketConnected,
        () => false,
    );
    const transport: LiveTransport = socketConnected ? 'websocket' : 'polling';

    const fetchNewer = useEffectEvent(async () => {
        const newest = requests.length
            ? Math.max(...requests.map(timestampOf))
            : null;

        const response = await get(
            newest === null
                ? feedUrl
                : withQuery(feedUrl, { since: Math.floor(newest / 1000) }),
        );

        const known = new Set(requests.map((request) => request.id));
        const arrived = response.requests.filter(
            (request) => !known.has(request.id),
        );

        if (arrived.length === 0) {
            return;
        }

        if (known.size + arrived.length > MAX_ROWS) {
            // Older rows are about to be dropped, so paging on from the
            // oldest one we held would leave a gap.
            setNextCursor(null);
        }

        setRequests((current) => {
            const ids = new Set(current.map((request) => request.id));

            return [
                ...arrived.filter((request) => !ids.has(request.id)),
                ...current,
            ]
                .sort(newestFirst)
                .slice(0, MAX_ROWS);
        });

        // Each arrival keeps its highlight for the full period, even when
        // the next batch lands before it has faded.
        const arrivedIds = arrived.map((request) => request.id);

        setFreshIds((current) => new Set([...current, ...arrivedIds]));
        setTimeout(
            () =>
                setFreshIds((current) => {
                    const next = new Set(current);

                    arrivedIds.forEach((id) => next.delete(id));

                    return next;
                }),
            FRESH_HIGHLIGHT_MS,
        );
    });

    useEffect(() => {
        if (paused) {
            return;
        }

        let disposed = false;
        let inFlight = false;
        let queued = false;
        let lastRunAt = 0;
        let timer: ReturnType<typeof setTimeout> | null = null;

        // Bursts of ingest events collapse into at most one request per
        // MIN_REFRESH_MS, and never more than one in flight.
        const refresh = () => {
            if (disposed) {
                return;
            }

            if (inFlight) {
                queued = true;

                return;
            }

            const wait = MIN_REFRESH_MS - (Date.now() - lastRunAt);

            if (wait > 0) {
                timer ??= setTimeout(() => {
                    timer = null;
                    refresh();
                }, wait);

                return;
            }

            inFlight = true;
            lastRunAt = Date.now();

            fetchNewer()
                .then(() => setFailing(false))
                .catch(() => setFailing(true))
                .finally(() => {
                    inFlight = false;

                    if (queued) {
                        queued = false;
                        refresh();
                    }
                });
        };

        // Catch up on anything that landed while the page loaded or paused.
        refresh();

        const channel =
            projectId && window.Echo
                ? window.Echo.private(`project.${projectId}`)
                : null;

        channel?.listen('.ProjectDataIngested', refresh);

        // Poll whenever the socket is not there to tell us about new data.
        const poll = setInterval(() => {
            if (!isSocketConnected()) {
                refresh();
            }
        }, POLL_INTERVAL_MS);

        return () => {
            disposed = true;

            if (timer) {
                clearTimeout(timer);
            }

            clearInterval(poll);
            channel?.stopListening('.ProjectDataIngested', refresh);
        };
    }, [paused, projectId]);

    const loadOlder = async () => {
        if (!nextCursor || loadingOlder) {
            return;
        }

        setLoadingOlder(true);

        try {
            const response = await get(
                withQuery(feedUrl, { cursor: nextCursor }),
            );

            setRequests((current) => {
                const ids = new Set(current.map((request) => request.id));

                return [
                    ...current,
                    ...response.requests.filter(
                        (request) => !ids.has(request.id),
                    ),
                ].sort(newestFirst);
            });
            setNextCursor(response.next_cursor ?? null);
            setFailing(false);
        } catch {
            setFailing(true);
        } finally {
            setLoadingOlder(false);
        }
    };

    return {
        requests,
        freshIds,
        nextCursor,
        loadOlder,
        loadingOlder,
        paused,
        setPaused,
        transport,
        failing,
    };
}
