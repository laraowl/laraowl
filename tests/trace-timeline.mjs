import { exactTimeLabel } from '../resources/js/lib/elapsed-time.js';
import assert from 'node:assert/strict';
import test from 'node:test';
import {
    buildTimeline,
    visibleRows,
    timeLabel,
    fitWindow,
    barPosition,
} from '../resources/js/lib/trace-timeline.ts';

const request = {
    type: 'request',
    payload: {
        timestamp: 1798675200,
        duration: 2000,
        execution_id: 'checkout',
        span: 'root',
        bootstrap: 500,
        before_middleware: 100,
        action: 1400,
    },
};
const query = {
    type: 'query',
    payload: {
        timestamp: 1798675200.000623,
        duration: 37,
        execution_id: 'checkout',
        execution_stage: 'action',
        sql: 'select * from orders',
        file: 'Order.php',
        line: 42,
    },
};

test('request stages retain microsecond offsets and SDK stage ownership', () => {
    const { roots, total } = buildTimeline([query, request]);
    assert.equal(total, 2000);
    assert.equal(roots.length, 1);
    const action = roots[0].children[2];
    assert.equal(action.start, 600);
    assert.equal(action.label, 'Controller');
    assert.equal(action.children[0].start, 623);
    assert.equal(action.children[0].source, 'Order.php:42');
    assert.equal(timeLabel(action.children[0].duration), '37 µs');
});

test('shared native span, explicit child span, and work beyond the parent window', () => {
    const { roots, total } = buildTimeline([
        request,
        {
            type: 'outgoing-request',
            payload: {
                timestamp: 1798675200.001,
                span: 'call',
                parent_span: 'root',
                duration: 1000,
            },
        },
        {
            type: 'request',
            payload: {
                timestamp: 1798675200.0011,
                span: 'remote',
                parent_span: 'call',
                duration: 1500,
            },
        },
        {
            type: 'query',
            payload: {
                event_ns: '1798675200001400000',
                span: 'remote',
                parent_span: 'call',
                duration_ns: 500,
            },
        },
    ]);
    assert.equal(total, 2600);
    const remote = roots[0].children.find((r) => r.span === 'call').children[0];
    assert.equal(remote.children[0].start, 1400);
    assert.equal(timeLabel(remote.children[0].duration), '500 ns');
});

test('missing measurements never turn into zero-duration spans or invented stage offsets', () => {
    const { all } = buildTimeline([
        {
            type: 'request',
            payload: { timestamp: 1, bootstrap: 50, action: 10 },
        },
        { type: 'log', payload: { timestamp: 1.00003 } },
        { type: 'exception', payload: { timestamp: null, duration: -1 } },
        { type: 'cache-event', payload: { timestamp: 1.00005, duration: 0 } },
    ]);
    const action = all.find((r) => r.label === 'Controller');
    assert.equal(action.start, null);
    assert.equal(action.duration, 10);
    assert.equal(barPosition(action, 0, 100), null);
    assert.equal(all.find((r) => r.kind === 'log').duration, null);
    assert.equal(all.find((r) => r.kind === 'exception').start, null);
    assert.equal(
        timeLabel(all.find((r) => r.kind === 'cache-event').duration),
        '0 ms',
    );
});

test('search reveals matching descendants and keeps collapse state intact', () => {
    const { roots } = buildTimeline([request, query]);
    const folded = new Set(['0']);
    assert.equal(visibleRows(roots, folded, '', '').length, 1);
    assert.deepEqual(
        visibleRows(roots, folded, 'ORDERS', 'query').map((x) => x.row.kind),
        ['request', 'stage', 'query'],
    );
    assert.equal(visibleRows(roots, folded, 'orders', 'log').length, 0);
    assert.equal(folded.size, 1);
});

test('cyclic and missing parent spans preserve every event exactly once', () => {
    const data = Array.from({ length: 200 }, (_, i) => ({
        type: 'span',
        payload: {
            span: String(i),
            parent_span: String((i + 1) % 200),
            timestamp: 10 + i,
        },
    }));
    const { roots } = buildTimeline([
        ...data,
        { type: 'log', payload: { parent_span: 'missing' } },
    ]);
    const shown = visibleRows(roots, new Set(), '', '');
    assert.equal(new Set(shown.map((item) => item.row.id)).size, 201);
    assert.equal(shown.length, 201);
});

test('zoom clamps to the trace and clips nested bars without changing their duration', () => {
    assert.deepEqual(fitWindow(100, 80, 40), { start: 60, size: 40 });
    assert.deepEqual(fitWindow(100, -50, 200), { start: 0, size: 100 });
    const { roots } = buildTimeline([request]);
    assert.deepEqual(barPosition(roots[0], 100, 500), { left: 0, width: 100 });
    assert.deepEqual(barPosition(roots[0].children[0], 100, 500), {
        left: 0,
        width: 80,
    });
    assert.equal(barPosition(roots[0].children[0], 501, 200), null);
});

test('links known local records and omits URL credentials, query strings and raw headers', () => {
    const remote = {
        type: 'outgoing-request',
        payload: {
            url: 'https://alice:secret@site.example/path?key=private',
            headers: { authorization: 'private' },
        },
    };
    const { roots } = buildTimeline([request, remote], [remote]);
    const child = roots[0].children.find(
        (row) => row.kind === 'outgoing-request',
    );
    assert.equal(child.label, 'https://site.example/path');
    assert.doesNotMatch(JSON.stringify(child), /secret|private/);
});

import {
    timelineStats,
    compareTimings,
    virtualRange,
} from '../resources/js/lib/trace-timeline.ts';

const measured = (type, offset, duration, more = {}) => ({
    type,
    payload: {
        timestamp: 1798675200 + offset / 1e6,
        duration,
        execution_id: 'checkout',
        ...more,
    },
});

test('slowest sequence selects the best combination and clips to the request, without counting stages twice', () => {
    const stats = timelineStats(
        buildTimeline([
            request,
            measured('query', 0, 1050),
            measured('cache-event', 20, 700),
            measured('outgoing-request', 730, 800),
            measured('query', 1800, 3000),
            measured('query', 100, 1800, { execution_id: 'another' }),
        ]),
        true,
    );
    assert.equal(stats.path.time, 1700);
    assert.deepEqual([...stats.path.ids].sort(), ['2', '3', '4']);
    assert.equal(stats.path.largest.row.kind, 'outgoing-request');
    assert.equal(stats.total, 2000);
    assert.equal(
        stats.parts.reduce((s, p) => s + p.us, 0),
        2000,
    );
    assert.equal(stats.parts.find((p) => p.name === 'Concurrent').us, 1020);
    assert.equal(stats.parts.find((p) => p.name === 'External APIs').us, 480);
    assert.equal(stats.parts.find((p) => p.name === 'Database').us, 230);
});

test('repeated SELECT groups isolate executions, call sites, connections and writes', () => {
    const copies = (more) =>
        Array.from({ length: 4 }, () => ({
            ...query,
            payload: { ...query.payload, ...more },
        }));
    const rows = [
        request,
        ...copies({}),
        ...copies({ line: 43 }),
        ...copies({ connection: 'other' }),
        ...copies({ execution_id: 'other' }),
        ...copies({ sql: 'update users' }),
        ...copies({ sql: 'update users' }),
    ];
    assert.equal(timelineStats(buildTimeline(rows)).groups, 0);
    const tree = buildTimeline([...rows, query]);
    const stats = timelineStats(tree, true);
    assert.equal(stats.groups, 1);
    assert.equal(stats.repeats.size, 5);
    assert.equal(stats.repeats.get('1'), 5);
    assert.equal(
        visibleRows(
            tree.roots,
            new Set(['0']),
            '',
            '',
            new Set(stats.repeats.keys()),
        ).length,
        7,
    );
    const summaries = Array.from({ length: 5 }, () => ({
        type: 'query',
        query_group: 'abc',
        payload: { execution_id: 'checkout' },
    }));
    assert.equal(timelineStats(buildTimeline(summaries)).groups, 1);
});

test('compare duration, count and stage changes, and distinguish unknown timing from zero', () => {
    const current = timelineStats(buildTimeline([request, query]), true);
    const baseline = timelineStats(
        buildTimeline([measured('request', 0, 1000, { bootstrap: 200 })]),
        true,
    );
    const diff = compareTimings(current, baseline);
    assert.equal(diff[0].delta, 1000);
    assert.equal(diff.find((r) => r.name === 'Database').delta, 37);
    assert.equal(diff.find((r) => r.name === 'Database count').delta, 1);
    assert.equal(diff.find((r) => r.name === 'Stage · Bootstrap').delta, 300);
    assert.equal(diff.find((r) => r.name === 'Stage · Controller').delta, null);
    assert.equal(
        compareTimings(
            current,
            timelineStats(buildTimeline([{ type: 'request' }]), true),
        )[0].delta,
        null,
    );
});

test('virtual windows stay bounded at the beginning, middle and end of a 10000-row deep trace', () => {
    const data = Array.from({ length: 10000 }, (_, i) => ({
        type: 'span',
        payload: {
            span: 's' + i,
            parent_span: 's' + (i - 1),
            name: 'item ' + i,
            timestamp: 1 + i,
            duration: 50,
        },
    }));
    const tree = buildTimeline(data);
    const rows = visibleRows(tree.roots, new Set(), 'item 9999', '');
    assert.equal(rows.length, data.length);
    assert.equal(rows.at(-1).depth, 9999);
    assert.equal(timelineStats(tree).path.time, 500000);
    for (const top of [0, 220000, 440000]) {
        const range = virtualRange(rows.length, top, 660);
        assert.ok(range.end - range.first <= 31);
        assert.ok(range.first <= top / 44);
        assert.ok(range.end >= Math.min(10000, top / 44 + 15));
    }
});

test('a captured query without timing is not compared as a zero-duration query', () => {
    const missing = timelineStats(
        buildTimeline([
            request,
            { ...query, payload: { ...query.payload, duration: null } },
        ]),
        true,
    );
    const timed = timelineStats(buildTimeline([request, query]), true);
    const diff = compareTimings(missing, timed);
    assert.equal(diff.find((r) => r.name === 'Database').delta, null);
    assert.equal(diff.find((r) => r.name === 'Database count').delta, 0);
});

test('elapsed labels use compact units with clean carries and retain exact timing on demand', () => {
    assert.equal(timeLabel(62_873_926), '1m 2.87s');
    assert.equal(exactTimeLabel(62_873_926), '62,873,926 µs');
    assert.equal(timeLabel(1_234_567), '1.23 s');
    assert.equal(timeLabel(59_999_999), '1m');
    assert.equal(timeLabel(999_999), '1 s');
    assert.equal(timeLabel(3_599_999_999), '1h');
    assert.equal(timeLabel(3_723_000_000), '1h 2m 3s');
    assert.equal(timeLabel(999.9999), '1 ms');
    assert.equal(timeLabel(34_567), '34.57 ms');
    assert.equal(timeLabel(0.75), '750 ns');
    assert.equal(timeLabel(null), '—');
    assert.equal(timeLabel(NaN), '—');
});

test('zoomed ticks and keyboard steps remain distinct near the end of long traces', () => {
    for (const width of [1_000_000, 100_000, 1000, 100, 1]) {
        const labels = Array.from({ length: 101 }, (_, i) =>
            timeLabel(62_873_926 + (width * i) / 100, width),
        );
        assert.equal(new Set(labels).size, 101);
    }
});
