import assert from 'node:assert/strict';
import test from 'node:test';
import {
    activityRange,
    change,
    pointsFor,
    metrics,
    formatValue,
} from '../resources/js/components/chart-series.ts';
const at = Date.UTC(2026, 11, 1) / 1000;
test('audience and HTTP stacks use different counters and preserve sparse UTC ranges', () => {
    const rows = Array.from({ length: 14 }, (_, i) => ({
        at: at + i * 86400,
        end: at + (i + 1) * 86400,
        authed: i >= 12 ? 20 : 0,
        guest: i >= 12 ? 80 : 0,
        ok: i >= 12 ? 96 : 0,
        client_error: i >= 12 ? 4 : 0,
        server_error: 0,
    }));
    const audience = pointsFor(rows, 'audience', [
        { at: at + 12 * 86400, label: 'v1' },
        { at: at + 14 * 86400, label: 'outside' },
    ]);
    assert.deepEqual(activityRange(audience, 'audience'), [12, 13]);
    assert.deepEqual(audience[13].values, { authed: 20, guest: 80 });
    assert.deepEqual(pointsFor(rows, 'http')[13].values, {
        ok: 96,
        client_error: 4,
        server_error: 0,
    });
    assert.equal(audience[11].releases.length, 0);
    assert.equal(audience[12].releases.length, 1);
    assert.equal(audience[13].releases.length, 0);
    assert.notEqual(audience[0].tick, audience[13].tick);
});
test('measured zero differs from missing latency and rate', () => {
    const pts = pointsFor(
        [
            { duration_count: 0, avg_duration: 0 },
            { duration_count: 1, avg_duration: 0 },
            { duration_count: 2, avg_duration: 123456 },
        ],
        'duration',
    );
    assert.deepEqual(
        pts.map((p) => p.values.avg_duration),
        [null, 0, 123.456],
    );
    assert.deepEqual(activityRange(pts, 'duration'), [1, 2]);
    assert.deepEqual(
        pointsFor(
            [
                { total: 0, hits: 0 },
                { total: 4, hits: 0 },
                { total: 4, hits: 3 },
            ],
            'rate',
        ).map((p) => p.values.hit_rate),
        [null, 0, 75],
    );
    assert.equal(formatValue(1300, 'duration'), '1.3s');
    assert.equal(change(5, 0), null);
    assert.equal(change(null, 5), null);
    assert.equal(change(8, 10), -20);
});
test('hourly users do not sum repeated minute samples', () => {
    const pts = pointsFor(
        [0, 1, 60].map((i) => ({
            at: at + i * 60,
            end: at + i * 60 + 60,
            active_users: i === 60 ? 4 : 20,
        })),
        'users',
    );
    assert.deepEqual(
        pts.map((p) => p.values.active_users),
        [20, 4],
    );
    assert.notEqual(pts[0].tick, pts[1].tick);
});
test('checks are chronological and missing responses stay absent', () => {
    const pts = pointsFor(
        [
            { checked_at: '2026-12-01T12:11:00Z', response_time: 22 },
            { checked_at: '2026-12-01T10:11:00Z', response_time: null },
        ],
        'response',
    );
    assert.deepEqual(
        pts.map((p) => p.values.response_time),
        [null, 22],
    );
    for (const metric of Object.keys(metrics))
        assert.equal(activityRange(pointsFor([], metric), metric), null);
});
