import { timeLabel } from './elapsed-time.js';

type Fields = Record<string, unknown>;
type EventRow = {
    type: string;
    span_hex?: string;
    parent_hex?: string;
    service_name?: string;
    payload?: Fields;
};

const object = (value: unknown): Fields =>
    value && typeof value === 'object' && !Array.isArray(value)
        ? (value as Fields)
        : {};

export const textField = (value: unknown) =>
    typeof value === 'string' && value.trim() ? value.trim() : undefined;

export function runtimeDetails(payload: Fields) {
    const fields = [
        payload,
        object(payload.system),
        object(object(payload.payload).system),
        object(payload.environment),
        object(payload.server),
        object(payload.resource),
    ];
    const get = (key: string) =>
        fields.map((p) => textField(p[key])).find(Boolean);
    const sdk = get('sdk')?.toLowerCase();
    const runtime = (
        get('runtime') ??
        get('runtime_name') ??
        get('process.runtime.name') ??
        get('telemetry.sdk.language') ??
        sdk?.match(/^laraowl-(go|rust|php)$/)?.[1] ??
        ['go', 'rust', 'php'].find((k) => get(k + '_version'))
    )?.toLowerCase();
    const language =
        runtime === 'golang' ? 'go' : runtime === 'rustc' ? 'rust' : runtime;
    const name =
        language === 'php'
            ? 'PHP'
            : language === 'go'
              ? 'Go'
              : language === 'rust'
                ? 'Rust'
                : language && /^[a-z0-9.+_-]{1,32}$/.test(language)
                  ? language
                  : null;
    const version = (
        get('runtime_version') ??
        get('process.runtime.version') ??
        (name && get(language + '_version'))
    )?.replace(/^(?:go|rustc\s+|php\s+)(?=\d)/i, '');
    const laravel =
        get('laravel_version') ??
        (get('framework')?.toLowerCase().startsWith('laravel')
            ? get('framework_version')
            : undefined);

    return { name, version, laravel };
}

export function numberField(value: unknown): number | null {
    if (
        typeof value !== 'number' &&
        !(typeof value === 'string' && /^\d+(?:\.\d+)?$/.test(value))
    ) {
        return null;
    }

    const n = Number(value);

    return Number.isFinite(n) && n >= 0 ? n : null;
}

export function byteSize(value: unknown) {
    const size = numberField(value);

    if (size === null) {
        return 'Not captured';
    }

    if (size < 1024) {
        return size + ' B';
    }

    const unit = Math.min(4, Math.floor(Math.log2(size) / 10));

    return (
        (size / 1024 ** unit).toFixed(2) +
        ' ' +
        ['B', 'KiB', 'MiB', 'GiB', 'TiB'][unit]
    );
}

export function durationLabel(p: Fields) {
    const ns = numberField(p.duration_ns);
    const us = ns === null ? numberField(p.duration) : ns / 1000;

    if (us === null) {
        return null;
    }

    if (us >= 999995 || (us > 0 && us < 1)) {
        return timeLabel(us);
    }

    return us > 0 && us < 1000
        ? Number(us.toFixed(2)) + ' µs'
        : (us / 1000).toFixed(2) + ' ms';
}

export function headerFields(input: unknown) {
    if (typeof input === 'string') {
        try {
            input = JSON.parse(input);
        } catch {
            return {};
        }
    }

    return Object.fromEntries(
        Object.entries(object(input)).map(([key, value]) => {
            const sensitive =
                /authorization|cookie|token|secret|apikey|password|session|signature|credential|csrf/i.test(
                    key.replace(/[^a-z0-9]/gi, ''),
                );

            return [key, sensitive ? '[REDACTED]' : value];
        }),
    );
}

const span = (r: EventRow) => r.span_hex || textField(r.payload?.span);
const parent = (r: EventRow) =>
    r.parent_hex || textField(r.payload?.parent_span);
const service = (r: EventRow) =>
    r.service_name || textField(r.payload?.service_name);
const boundary = (r: EventRow) =>
    ['request', 'command', 'scheduled-task', 'job-attempt'].includes(r.type);

// Traverse descendants only up to the next execution. PHP sensors may share
// just an execution ID. Older single-request traces can lack span IDs entirely.
export function localEvents(root: EventRow, rows: EventRow[]) {
    const rootSpan = span(root);
    const execution = textField(root.payload?.execution_id);
    const rootService = service(root);
    const otherExecutions = rows.some(boundary);
    const owners = new Map<string, EventRow>();

    for (const row of rows) {
        const id = span(row);

        if (id && (boundary(row) || !owners.has(id))) {
            owners.set(id, row);
        }
    }

    // Cache resolved ancestry across siblings instead of walking a deep trace per row.
    const membership = new Map<string, boolean>();

    if (rootSpan) {
        membership.set(rootSpan, true);
    }

    return rows.filter((row) => {
        if (
            boundary(row) ||
            (rootService && service(row) && service(row) !== rootService)
        ) {
            return false;
        }

        if (execution && execution === row.payload?.execution_id) {
            return true;
        }

        let current = span(row) || parent(row);

        if (rootSpan && current) {
            const seen = new Set<string>();

            while (current && !membership.has(current) && !seen.has(current)) {
                seen.add(current);
                const ancestor = owners.get(current);

                if (!ancestor || boundary(ancestor)) {
                    break;
                }

                current = parent(ancestor);
            }

            const local = !!current && membership.get(current) === true;

            for (const id of seen) {
                membership.set(id, local);
            }

            return local;
        }

        if (execution && row.payload?.execution_id) {
            return false;
        }

        return !otherExecutions;
    });
}

export function eventCount(raw: unknown, events: EventRow[], kinds: string[]) {
    const sent = Array.isArray(raw) ? raw.length : numberField(raw);
    const observed = events.filter((r) => kinds.includes(r.type)).length;

    return Math.max(
        observed,
        sent !== null && Number.isSafeInteger(sent) ? sent : 0,
    );
}
