import {
    useEffect,
    useRef,
    useEffectEvent,
    useState,
    useSyncExternalStore,
} from 'react';
import { walkNewer, withNewer, withOlder } from '@/lib/live-requests';
import type { FeedPage, FeedState, LiveRequest } from '@/lib/live-requests';
import { timelineRead } from '@/lib/timeline-pages';

export { MAX_ROWS } from '@/lib/live-requests';
export type { LiveRequest } from '@/lib/live-requests';

export type LiveRequestFilters = {
    user?: string | null;
    status: string | null;
    method: string | null;
    search: string | null;
};

/**
 * How the feed hears about new requests: pushed over Reverb, or polled when
 * the socket is unavailable.
 */
export type LiveTransport = 'websocket' | 'polling';

/** Never ask for new requests more often than this. */
const MIN_REFRESH_MS = 1000;

/** How often to ask when there is no socket telling us to. */
export const POLL_INTERVAL_MS = 5000;

/** How long a newly arrived row stays highlighted. */
const FRESH_HIGHLIGHT_MS = 2500;

function subscribeVisibility(onChange: () => void) {
    document.addEventListener('visibilitychange', onChange);

    return () => document.removeEventListener('visibilitychange', onChange);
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
    initialAsOf,
}: {
    projectId?: number | string;
    feedUrl: string;
    initialRequests: LiveRequest[];
    initialAsOf: number;
    initialCursor: string | null;
}) {
    const watermark = useRef(initialAsOf);
    const [cleared, setCleared] = useState<number | null>(null);
    const hidden = useSyncExternalStore(
        subscribeVisibility,
        () => document.hidden,
        () => false,
    );

    const [feed, setFeed] = useState<FeedState>(() => ({
        requests: initialRequests,
        historyCursor: initialCursor,
    }));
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

    const fetchNewer = useEffectEvent(async (signal: AbortSignal) => {
        const since = watermark.current;
        let next = since;
        const newer = await walkNewer(async (cursor) => {
            const page = await timelineRead<FeedPage>(
                withQuery(
                    feedUrl,
                    cursor === null ? { since } : { since, cursor },
                ),
                signal,
            );

            if (cursor === null) {
                next = page.as_of ?? since;
            }

            return page;
        }, feed.requests[0]);

        if (signal.aborted || document.hidden) {
            return;
        }

        watermark.current = next;
        const known = new Set(feed.requests.map((request) => request.id));
        const arrivedIds = newer.requests
            .filter((request) => !known.has(request.id))
            .map((request) => request.id);

        if (arrivedIds.length === 0) {
            return;
        }

        setFeed((current) => withNewer(current, newer));
        // Each arrival keeps its highlight for the full period, even when
        // the next batch lands before it has faded.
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
        if (paused || hidden) {
            return;
        }

        const controller = new AbortController();
        let inFlight = false;
        let queued = false;
        let lastRunAt = 0;
        let timer: ReturnType<typeof setTimeout> | null = null;

        // Bursts of ingest events collapse into at most one request per
        // MIN_REFRESH_MS, and never more than one in flight.
        const refresh = () => {
            if (controller.signal.aborted || document.hidden) {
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

            fetchNewer(controller.signal)
                .then(() => {
                    if (!controller.signal.aborted) {
                        setFailing(false);
                    }
                })
                .catch(() => {
                    if (!controller.signal.aborted) {
                        setFailing(true);
                        timer ??= setTimeout(() => {
                            timer = null;
                            refresh();
                        }, POLL_INTERVAL_MS);
                    }
                })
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
            controller.abort();

            if (timer) {
                clearTimeout(timer);
            }

            clearInterval(poll);
            channel?.stopListening('.ProjectDataIngested', refresh);
        };
    }, [paused, hidden, projectId, socketConnected]);

    const loadOlder = async () => {
        const cursor = feed.historyCursor;

        if (cursor === null || loadingOlder) {
            return;
        }

        setLoadingOlder(true);

        try {
            const page = await timelineRead<FeedPage>(
                withQuery(feedUrl, { cursor }),
                new AbortController().signal,
            );

            setFeed((current) => withOlder(current, page, cursor));
            setFailing(false);
        } catch {
            setFailing(true);
        } finally {
            setLoadingOlder(false);
        }
    };

    return {
        requests:
            cleared === null
                ? feed.requests
                : feed.requests.filter((row) => row.id > cleared),
        clear: () =>
            setCleared(Math.max(0, ...feed.requests.map((row) => row.id))),
        cleared: cleared !== null,
        freshIds,
        canLoadOlder: cleared === null && feed.historyCursor !== null,
        loadOlder,
        loadingOlder,
        paused,
        setPaused,
        transport,
        failing,
    };
}
