// Run with node --experimental-strip-types --test tests/telemetry-details.mjs
import assert from 'node:assert/strict';
import test from 'node:test';
import {
    byteSize,
    durationLabel,
    eventCount,
    headerFields,
    localEvents,
    runtimeDetails,
} from '../resources/js/lib/telemetry-details.ts';

test('legacy PHP and native SDK versions do not default to PHP', () => {
    assert.deepEqual(
        runtimeDetails({
            payload: {
                system: { php_version: '8.3.33', laravel_version: '13.49.0' },
            },
        }),
        { name: 'PHP', version: '8.3.33', laravel: '13.49.0' },
    );
    assert.deepEqual(
        runtimeDetails({
            sdk: 'laraowl-go',
            runtime_version: 'go1.27.5',
            laravel_version: '0.5.0',
        }),
        { name: 'Go', version: '1.27.5', laravel: '0.5.0' },
    );
    assert.equal(
        runtimeDetails({ runtime: 'rust', php_version: '8.3.0' }).version,
        undefined,
    );
    assert.equal(
        runtimeDetails({ resource: { 'telemetry.sdk.language': 'rust' } }).name,
        'Rust',
    );
    assert.equal(runtimeDetails({}).name, null);
});
test('sizes and timing distinguish absent data from zero', () => {
    assert.equal(byteSize(null), 'Not captured');
    assert.equal(byteSize(-1), 'Not captured');
    assert.equal(byteSize(0), '0 B');
    assert.equal(byteSize('2'), '2 B');
    assert.equal(byteSize(1024), '1.00 KiB');
    assert.equal(durationLabel({ duration: 500 }), '500 µs');
    assert.equal(durationLabel({ duration_ns: 1500000 }), '1.50 ms');
});
test('both JSON and structured headers redact sensitive fields', () => {
    const headers = {
        'X-Api-Key': 'hidden',
        Authorization: 'hidden',
        'Set-Cookie': ['hidden'],
        accept: ['application/json'],
    };
    for (const data of [headers, JSON.stringify(headers)]) {
        const safe = headerFields(data);
        assert.deepEqual(safe.accept, headers.accept);
        assert.ok(!JSON.stringify(safe).includes('hidden'));
    }
    assert.deepEqual(headerFields('invalid'), {});
});
test('count each execution separately and never double count reported totals', () => {
    const root = {
        type: 'request',
        span_hex: 'a',
        service_name: 'app',
        payload: { execution_id: 'php' },
    };
    const rows = [
        { type: 'query', parent_hex: 'a', span_hex: 'b' },
        { type: 'custom-event', parent_hex: 'b', span_hex: 'c' },
        { type: 'log', payload: { execution_id: 'php' } },
        { type: 'request', parent_hex: 'a', span_hex: 'd' },
        { type: 'query', parent_hex: 'd', span_hex: 'e' },
        { type: 'cache-event', parent_hex: 'a', service_name: 'remote' },
        { type: 'query', parent_hex: 'f', span_hex: 'f' },
    ];
    const local = localEvents(root, rows);
    assert.deepEqual(local, rows.slice(0, 3));
    assert.equal(eventCount(1, local, ['query']), 1);
    assert.equal(eventCount(3, local, ['query']), 3);
    assert.equal(eventCount(0, local, ['log']), 1);
});
