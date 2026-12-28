import assert from 'node:assert/strict';
import test from 'node:test';
import {
    analyzeRequest,
    healthMetrics,
    healthSummary,
    journey,
    possibleCause,
} from '../resources/js/components/monitoring-analysis.ts';

test('overlap is counted once and out-of-window time is clipped', () => {
    const root = { timestamp: 100, duration: 1000000 };
    const result = analyzeRequest(root, [
        { type: 'query', payload: { timestamp: 100, duration: 750000 } },
        {
            type: 'cache',
            payload: { timestamp: 100.5, duration_ns: 900000000 },
        },
        { type: 'query', payload: { timestamp: 102, duration: 900 } },
        { type: 'log', payload: {} },
    ]);
    assert.deepEqual(Object.fromEntries(result.parts), {
        Database: 500,
        'Concurrent work': 250,
        Cache: 250,
    });
    assert.equal(result.spans.length, 2);
    assert.equal(result.suggestions.length, 1);
    assert.deepEqual(analyzeRequest(root, []).parts, [['Unattributed', 1000]]);
});
test('only repeated selects at a known common site prompt a warning', () => {
    const query = {
        type: 'query',
        payload: {
            sql: 'select * from orders where id=?',
            file: 'a.php',
            line: 12,
        },
    };
    const rows = Array(5).fill(query);
    assert.equal(analyzeRequest({}, rows).suggestions.length, 1);
    assert.equal(analyzeRequest({}, rows.slice(1)).suggestions.length, 0);
    assert.equal(
        analyzeRequest(
            {},
            Array(5).fill({ type: 'query', payload: { sql: 'select 1' } }),
        ).suggestions.length,
        0,
    );
});
test('health reweights usable samples and reports insufficient data', () => {
    const ok = {
        requests: 100,
        errors: 0,
        timed: 100,
        p95: 500000,
        jobs: 0,
        failed: 0,
    };
    assert.equal(healthMetrics(ok).score, 100);
    assert.equal(healthMetrics({ ...ok, requests: 19, timed: 19 }).score, null);
    assert.equal(healthMetrics({ ...ok, errors: 5, timed: 0 }).score, 50);
    assert.equal(healthMetrics({ ...ok, requests: 0, p95: 1000000 }).score, 50);
});
test('journey sorts and omits query strings and fragments', () => {
    const rows = journey([
        { id: 2, type: 'exception', payload: { timestamp: 3 } },
        {
            id: 1,
            type: 'request',
            payload: {
                timestamp: 2,
                method: 'GET',
                url: 'https://example.test/cart?token=secret#x',
            },
        },
    ]);
    assert.equal(rows[0].name, 'GET /cart');
    assert.equal(rows[1].failed, true);
});
test('cause hints ignore later events and unrelated traces', () => {
    const q = { type: 'query', duration: 800000, current: false };
    const ex = { type: 'exception', current: true };
    assert.deepEqual(possibleCause('Error', [ex, q], []), []);
    assert.deepEqual(possibleCause('Error', [q], []), []);
    assert.equal(
        possibleCause('PDOException', [q, ex], [{ reason: 'Same call site' }])
            .length,
        3,
    );
});

test('health overview keeps incidents visible and excludes missing job samples', () => {
    const result = healthMetrics({
        requests: 647,
        errors: 6,
        timed: 647,
        p95: 250000,
        jobs: 0,
        failed: 0,
    });
    assert.equal(result.score, 95);
    assert.equal(result.signals.length, 2);
    assert.equal(result.weight, 85);
    assert.equal(result.signals[0].note, '6 of 647 failed');
    assert.deepEqual(
        result.signals.map((s) => Math.round(s.score)),
        [91, 100],
    );
});

test('health ranks actionable findings and compares only equivalent periods', () => {
    const current = {
        requests: 100,
        errors: 1,
        timed: 100,
        p95: 250000,
        jobs: 0,
        failed: 0,
    };
    const info = {
        previous: { ...current, errors: 0 },
        querySamples: 100,
        queryPeak: 120000,
        repeatedTrace: 'a&b',
        comparison: {
            scope: 'test',
            release: 'a',
            base: 'b',
            signals: ['Error rate'],
        },
    };
    const summary = healthSummary(current, info);
    assert.equal(summary.delta, -6);
    assert.deepEqual(
        summary.items.map((item) => item.title),
        ['Release regression', 'Possible N+1 query', 'Server failures'],
    );
    assert.equal(summary.items[1].page, 'insights?trace=a%26b');
    assert.equal(healthSummary({ ...current, jobs: 30 }, info).delta, null);
    assert.equal(healthSummary(current).delta, null);
});
test('health avoids unsupported claims for low samples', () => {
    const sample = {
        requests: 1,
        errors: 0,
        timed: 1,
        p95: 2000,
        jobs: 0,
        failed: 0,
    };
    const result = healthSummary(sample, {
        previous: sample,
        querySamples: 1,
        queryPeak: 200,
    });
    assert.equal(result.score, null);
    assert.equal(result.delta, null);
    assert.deepEqual(result.items, []);
    assert.equal(
        healthSummary(sample, { querySamples: 20, queryPeak: 10000 }).items[0]
            .title,
        'Database responding quickly',
    );
});
