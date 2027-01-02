import assert from 'node:assert/strict';
import { describe, test } from 'node:test';
import {
    MAX_ROWS,
    slowRequest,
    newestFirst,
    walkNewer,
    withNewer,
    withOlder,
} from './live-requests.ts';
import type { FeedPage, FeedState, LiveRequest } from './live-requests.ts';

/** Page sizes the feed endpoint uses for "what's new" and for history. */
const NEWER_PAGE_SIZE = 100;
const HISTORY_PAGE_SIZE = 50;

const START = Date.parse('2026-12-01T12:00:00Z');

/**
 * A stand-in for the feed endpoint: every request the site has recorded,
 * paged newest first on (created_at, id) like the server's cursor.
 */
function fakeSite() {
    const rows: LiveRequest[] = [];
    let nextId = 1;

    const sorted = () => [...rows].sort(newestFirst);

    const record = (count: number, second: number): LiveRequest[] => {
        const added = Array.from({ length: count }, () => {
            const id = nextId++;

            return {
                id,
                created_at: new Date(START + second * 1000).toISOString(),
                method: 'GET',
                path: `/items/${id}`,
                route: null,
                status_code: 200,
                duration: 1000,
                ip: null,
                server: null,
                user: null,
            };
        });

        rows.push(...added);

        return added;
    };

    const page = (cursor: string | null, size: number): FeedPage => {
        const after: LiveRequest | null = cursor ? JSON.parse(cursor) : null;
        const remaining = sorted().filter(
            (request) => after === null || newestFirst(request, after) > 0,
        );
        const requests = remaining.slice(0, size);

        return {
            requests,
            next_cursor:
                remaining.length > size
                    ? JSON.stringify(requests[requests.length - 1])
                    : null,
        };
    };

    let newerFetches = 0;

    return {
        sorted,
        record,
        page,
        get newerFetches() {
            return newerFetches;
        },
        /** The newest `count` rows, as the page would hold them after loading. */
        held(count: number): FeedState {
            const requests = sorted().slice(0, count);

            return {
                requests,
                historyCursor:
                    rows.length > count
                        ? JSON.stringify(requests[requests.length - 1])
                        : null,
            };
        },
        /** Fetch what's new the way the live view does on each refresh. */
        newer(state: FeedState) {
            return walkNewer((cursor) => {
                newerFetches++;

                return Promise.resolve(page(cursor, NEWER_PAGE_SIZE));
            }, state.requests[0]);
        },
    };
}

/**
 * The view never holds more than MAX_ROWS, never repeats a row, and never
 * skips one: its rows are one unbroken run of the site's.
 */
function assertConsistent(state: FeedState, site: ReturnType<typeof fakeSite>) {
    const ids = state.requests.map((request) => request.id);
    const all = site.sorted().map((request) => request.id);
    const start = all.indexOf(ids[0]);

    assert.ok(ids.length <= MAX_ROWS, `${ids.length} rows held`);
    assert.equal(new Set(ids).size, ids.length, 'rows repeat');
    assert.deepEqual(ids, all.slice(start, start + ids.length), 'rows skipped');

    if (ids.length === MAX_ROWS) {
        assert.equal(
            state.historyCursor,
            null,
            'a full view offers older rows',
        );
    }
}

describe('fetching new requests', () => {
    test('a burst bigger than one page is walked down to the rows already held', async () => {
        const site = fakeSite();

        site.record(40, 0);
        let state = site.held(40);

        // Many rows share a second, so pages split runs of equal timestamps.
        const burst = [...site.record(150, 1), ...site.record(30, 2)];

        const newer = await site.newer(state);

        state = withNewer(state, newer);

        assert.equal(site.newerFetches, 2);
        assert.equal(newer.continuesAt, null);
        assert.equal(state.requests.length, 220);
        assert.ok(
            burst.every((request) =>
                state.requests.some((held) => held.id === request.id),
            ),
        );
        assertConsistent(state, site);
    });

    test('a burst bigger than the view keeps the newest rows without a hole', async () => {
        const site = fakeSite();

        site.record(300, 0);
        let state = site.held(200);

        site.record(600, 5);
        site.record(900, 6);

        const newer = await site.newer(state);

        state = withNewer(state, newer);

        assert.equal(site.newerFetches, MAX_ROWS / NEWER_PAGE_SIZE);
        assert.notEqual(newer.continuesAt, null);
        assert.deepEqual(
            state.requests.map((request) => request.id),
            site
                .sorted()
                .slice(0, MAX_ROWS)
                .map((request) => request.id),
        );
        assertConsistent(state, site);
    });

    test('rows held below an unfetched gap are dropped and history resumes at the gap', () => {
        const site = fakeSite();

        site.record(50, 0);
        const state = site.held(50);
        const fetched = site.record(300, 5).sort(newestFirst);

        const next = withNewer(state, {
            requests: fetched.slice(0, 200),
            continuesAt: 'after-the-200th-new-row',
        });

        assert.deepEqual(next.requests, fetched.slice(0, 200));
        assert.equal(next.historyCursor, 'after-the-200th-new-row');
    });

    test('an older page fetched before history moved to a gap no longer joins on', () => {
        const site = fakeSite();

        site.record(400, 0);
        let state = site.held(50);

        const cursor = state.historyCursor!;
        const page = site.page(cursor, HISTORY_PAGE_SIZE);
        const fetched = site.record(300, 5).sort(newestFirst);

        state = withNewer(state, {
            requests: fetched.slice(0, 200),
            continuesAt: JSON.stringify(fetched[199]),
        });
        state = withOlder(state, page, cursor);

        assert.deepEqual(state.requests, fetched.slice(0, 200));
        assertConsistent(state, site);
    });

    test('rows below the oldest held are left for "Load older" to fetch', async () => {
        const site = fakeSite();

        // The page opens on the newest 50 of 120 rows recorded in one second,
        // so the catch-up poll's look back reaches rows below them.
        site.record(120, 0);
        let state = site.held(50);
        const cursor = state.historyCursor!;

        state = withNewer(state, await site.newer(state));

        assert.equal(state.requests.length, 50);
        assert.equal(state.historyCursor, cursor);

        state = withOlder(state, site.page(cursor, HISTORY_PAGE_SIZE), cursor);

        assert.equal(state.requests.length, 100);
        assertConsistent(state, site);
    });

    test('with no older history left, a late row below the oldest held still joins', () => {
        const site = fakeSite();

        site.record(3, 5);
        const state = site.held(3);

        // Committed after the others, but stamped earlier.
        const [late] = site.record(1, 2);

        const next = withNewer(state, {
            requests: [...state.requests, late],
            continuesAt: null,
        });

        assert.equal(state.historyCursor, null);
        assert.equal(next.requests.length, 4);
        assertConsistent(next, site);
    });
});

describe('loading older requests', () => {
    test('below the limit each page carries the history cursor on', () => {
        const site = fakeSite();

        site.record(400, 0);
        let state = site.held(100);

        const cursor = state.historyCursor!;
        const page = site.page(cursor, HISTORY_PAGE_SIZE);

        state = withOlder(state, page, cursor);

        assert.equal(state.requests.length, 150);
        assert.equal(state.historyCursor, page.next_cursor);
        assertConsistent(state, site);
    });

    test('a view that fills up exactly stops offering older rows', () => {
        const site = fakeSite();

        site.record(2000, 0);
        const held = site.held(MAX_ROWS - HISTORY_PAGE_SIZE);
        const page = site.page(held.historyCursor, HISTORY_PAGE_SIZE);

        const state = withOlder(held, page, held.historyCursor!);

        assert.notEqual(page.next_cursor, null);
        assert.equal(state.requests.length, MAX_ROWS);
        assert.equal(state.historyCursor, null);
        assertConsistent(state, site);
    });

    describe('near the limit while live requests arrive', () => {
        test('new rows that push the oldest out make the loading page stale', async () => {
            const site = fakeSite();

            site.record(2000, 0);
            let state = site.held(980);

            // "Load older" is in flight...
            const cursor = state.historyCursor!;
            const page = site.page(cursor, HISTORY_PAGE_SIZE);

            // ...when 30 new requests land and push 10 rows out of the view.
            site.record(30, 10);
            state = withNewer(state, await site.newer(state));
            assertConsistent(state, site);

            state = withOlder(state, page, cursor);

            assert.equal(state.requests.length, MAX_ROWS);
            assert.equal(
                state.requests[0].created_at,
                site.sorted()[0].created_at,
            );
            assertConsistent(state, site);
        });

        test('an older page that lands first is trimmed, then new rows still arrive', async () => {
            const site = fakeSite();

            site.record(2000, 0);
            let state = site.held(980);

            const cursor = state.historyCursor!;

            state = withOlder(
                state,
                site.page(cursor, HISTORY_PAGE_SIZE),
                cursor,
            );
            assert.equal(state.requests.length, MAX_ROWS);
            assertConsistent(state, site);

            const arrived = site.record(30, 10);

            state = withNewer(state, await site.newer(state));

            assert.ok(
                arrived.every((request) =>
                    state.requests.some((held) => held.id === request.id),
                ),
            );
            assertConsistent(state, site);
        });

        test('new rows that leave room let the older page join on', async () => {
            const site = fakeSite();

            site.record(2000, 0);
            let state = site.held(980);

            const cursor = state.historyCursor!;
            const page = site.page(cursor, HISTORY_PAGE_SIZE);

            site.record(10, 10);
            state = withNewer(state, await site.newer(state));
            assert.equal(state.historyCursor, cursor);

            state = withOlder(state, page, cursor);

            assert.equal(state.requests.length, MAX_ROWS);
            assertConsistent(state, site);
        });
    });
});

test('slow rows respect disabled thresholds and exact millisecond boundaries', () => {
    const site = fakeSite();
    site.record(1, 0);
    const rows = site.sorted();
    assert.equal(slowRequest({ ...rows[0], threshold_ms: 1 }), false);
    assert.equal(
        slowRequest({ ...rows[0], threshold_ms: 1, duration: 1001 }),
        true,
    );
    assert.equal(
        slowRequest({ ...rows[0], threshold_ms: null, duration: 10000000 }),
        false,
    );
});
