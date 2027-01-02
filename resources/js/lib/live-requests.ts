/**
 * Bookkeeping for the live request feed, kept apart from React so the rules
 * that stop it skipping or overflowing rows can be tested on their own.
 */

export type LiveRequest = {
    id: number;
    created_at: string;
    method: string;
    path: string;
    route: string | null;
    status_code: number | null;
    threshold_ms?: number | null;
    duration: number | null;
    ip: string | null;
    server: string | null;
    user: { id: string; name: string | null } | null;
};

/**
 * One page from the feed endpoint, newest first.
 */
export type FeedPage = {
    as_of?: number;
    requests: LiveRequest[];
    next_cursor: string | null;
};

/**
 * The rows on screen, newest first, and where "Load older" carries on from.
 *
 * The rows always run unbroken from the oldest to the newest. The history
 * cursor is null when there is nothing older to load, and once the view is
 * full: loading more would only push those rows straight back out.
 */
export type FeedState = {
    requests: LiveRequest[];
    historyCursor: string | null;
};

/**
 * Rows fetched from the top of the feed.
 */
export type NewerRequests = {
    /** Every row fetched, newest first. */
    requests: LiveRequest[];
    /** Where the feed carries on from when fetching stopped short of the rows already held. */
    continuesAt: string | null;
};

/** The most rows the live view keeps. */
export const MAX_ROWS = 1000;

export function timestampOf(request: LiveRequest): number {
    return Date.parse(request.created_at);
}

/**
 * The order the server pages in: newest first, ties broken by the higher id.
 */
export function newestFirst(a: LiveRequest, b: LiveRequest): number {
    return timestampOf(b) - timestampOf(a) || b.id - a.id;
}

function combined(...lists: LiveRequest[][]): LiveRequest[] {
    const byId = new Map<number, LiveRequest>();

    lists.flat().forEach((request) => {
        if (!byId.has(request.id)) {
            byId.set(request.id, request);
        }
    });

    return [...byId.values()].sort(newestFirst);
}

/**
 * Keep the newest MAX_ROWS. A full view offers no older rows.
 */
function bounded(
    requests: LiveRequest[],
    historyCursor: string | null,
): FeedState {
    if (requests.length < MAX_ROWS) {
        return { requests, historyCursor };
    }

    return { requests: requests.slice(0, MAX_ROWS), historyCursor: null };
}

/**
 * Fetch everything newer than the newest row already held, a page at a time.
 *
 * Pages run newest first, so the walk keeps going until a page reaches the
 * row it started from: however big the burst, nothing between the two is
 * skipped. Once it has a full view's worth it stops, since anything older
 * would be pushed out anyway, and says where the feed carries on from.
 */
export async function walkNewer(
    fetchPage: (cursor: string | null) => Promise<FeedPage>,
    newestHeld: LiveRequest | undefined,
): Promise<NewerRequests> {
    const requests: LiveRequest[] = [];
    let cursor: string | null = null;

    do {
        const page: FeedPage = await fetchPage(cursor);
        const oldest = page.requests.at(-1);

        requests.push(...page.requests);
        cursor = page.next_cursor;

        if (
            cursor === null ||
            oldest === undefined ||
            (newestHeld && newestFirst(oldest, newestHeld) >= 0)
        ) {
            return { requests, continuesAt: null };
        }
    } while (requests.length < MAX_ROWS);

    return { requests, continuesAt: cursor };
}

/**
 * Add rows fetched from the top of the feed.
 *
 * Rows older than the oldest one held are left to "Load older", which
 * carries on from there, unless there is no older history left to load.
 * When fetching stopped short of the rows already held, those rows are
 * dropped rather than left below a hole, and history carries on from where
 * fetching stopped.
 */
export function withNewer(state: FeedState, newer: NewerRequests): FeedState {
    const oldestFetched = newer.requests.at(-1);

    if (newer.continuesAt === null || oldestFetched === undefined) {
        const oldestHeld = state.requests.at(-1);
        const arrived =
            state.historyCursor === null || oldestHeld === undefined
                ? newer.requests
                : newer.requests.filter(
                      (request) => newestFirst(request, oldestHeld) < 0,
                  );

        return bounded(combined(arrived, state.requests), state.historyCursor);
    }

    const joined = state.requests.filter(
        (request) => newestFirst(request, oldestFetched) < 0,
    );

    return bounded(combined(newer.requests, joined), newer.continuesAt);
}

/**
 * Add a page of older rows fetched from `cursor`.
 *
 * If the bottom of the view moved while the page loaded, because new rows
 * pushed the oldest ones out, the page no longer joins on and is dropped.
 */
export function withOlder(
    state: FeedState,
    page: FeedPage,
    cursor: string,
): FeedState {
    if (state.historyCursor !== cursor) {
        return state;
    }

    return bounded(combined(state.requests, page.requests), page.next_cursor);
}

export function slowRequest(row: LiveRequest) {
    return (
        row.duration != null &&
        row.threshold_ms != null &&
        row.duration > row.threshold_ms * 1000
    );
}
