export { timeLabel } from './elapsed-time.js';

type Payload = Record<string, unknown>;
export type TimelineRecord = {
    type: string;
    id?: string | number;
    payload?: Payload;
    trace_id?: string;
    query_group?: string;
    operation?: string;
    span_hex?: string;
    parent_hex?: string;
    service_name?: string;
    duration_ns?: number | string | null;
};

const phases = [
    ['bootstrap', 'Bootstrap'],
    ['before_middleware', 'Before middleware'],
    ['action', 'Controller'],
    ['render', 'Render'],
    ['after_middleware', 'After middleware'],
    ['sending', 'Sending'],
    ['terminating', 'Terminating'],
] as const;
const commandPhases = [
    ['bootstrap', 'Bootstrap'],
    ['action', 'Action'],
    ['terminating', 'Terminating'],
] as const;
const boundary = new Set([
    'request',
    'job-attempt',
    'command',
    'scheduled-task',
]);
const text = (value: unknown) =>
    typeof value === 'string' ? value.trim() : '';
function nonnegative(value: unknown) {
    if (typeof value !== 'number' && !/^\d+(\.\d+)?$/.test(text(value))) {
        return null;
    }

    const n = Number(value);

    return Number.isFinite(n) && n >= 0 ? n : null;
}

// Convert the two SDK formats to microseconds before subtracting epoch times.
function time(p: Payload) {
    const seconds = nonnegative(p.timestamp);
    const ns = nonnegative(p.event_ns);
    const us =
        seconds !== null ? seconds * 1e6 : ns !== null ? ns / 1000 : null;

    return us !== null && Number.isSafeInteger(Math.round(us))
        ? Math.round(us)
        : null;
}

function describe(kind: string, p: Payload) {
    if (kind === 'query') {
        return text(p.sql);
    }

    if (kind === 'cache' || kind === 'cache-event') {
        return [text(p.type), text(p.key)].filter(Boolean).join(' ');
    }

    if (kind === 'request' || kind === 'outgoing-request') {
        const path =
            text(p.route_path) ||
            text(p.host) ||
            text(p.url)
                .split(/[?#]/)[0]
                .replace(/(\/\/)[^/]*@/, '$1');

        return [text(p.method), path].filter(Boolean).join(' ');
    }

    return (
        text(p.name) ||
        text(p.class) ||
        text(p.job) ||
        text(p.command) ||
        text(p.message) ||
        text(p.subject)
    );
}

function eventFields(record: TimelineRecord, index: number) {
    const p = record.payload ?? {};
    const ns = nonnegative(p.duration_ns);
    const fallback = nonnegative(record.duration_ns);
    const us =
        nonnegative(p.duration) ?? (fallback === null ? null : fallback / 1000);

    return {
        id: String(index),
        recordId: record.id,
        kind: record.type,
        label: text(record.operation) || describe(record.type, p),
        service:
            text(record.service_name) || text(p.service_name) || text(p.server),
        span: text(record.span_hex) || text(p.span),
        parentSpan: text(record.parent_hex) || text(p.parent_span),
        execution: text(p.execution_id) || text(p.attempt_id),
        phase: text(p.execution_stage),
        source: text(p.file)
            ? [text(p.file), nonnegative(p.line)].filter(Boolean).join(':')
            : '',
        queryGroup:
            record.type === 'query'
                ? text(record.query_group) ||
                  (/^select\b/i.test(text(p.sql))
                      ? JSON.stringify([
                            text(p.connection),
                            text(p.file),
                            nonnegative(p.line),
                            text(p.sql),
                        ])
                      : '')
                : '',
        status: nonnegative(p.status_code),
        start: time(p),
        duration: ns === null ? us : ns / 1000,
    };
}

export type TimelineRow = ReturnType<typeof eventFields> & {
    children: TimelineRow[];
};

function event(record: TimelineRecord, index: number): TimelineRow {
    return { ...eventFields(record, index), children: [] };
}

export function buildTimeline(
    records: TimelineRecord[],
    local: TimelineRecord[] = [],
) {
    const rows = records.map(event);
    let origin: number | null = null;

    for (const { start } of rows) {
        if (start !== null && (origin === null || start < origin)) {
            origin = start;
        }
    }

    const spans = new Map<string, TimelineRow>();
    const executions = new Map<string, TimelineRow>();
    const stages = new Map<string, TimelineRow>();
    const localRecords = new Set(local);
    const parents = new Map<TimelineRow, TimelineRow>();
    const all = [...rows];

    for (const [i, row] of rows.entries()) {
        if (row.start !== null && origin !== null) {
            row.start -= origin;
        }

        if (row.span && (!spans.has(row.span) || boundary.has(row.kind))) {
            spans.set(row.span, row);
        }

        if (row.execution && boundary.has(row.kind)) {
            executions.set(row.execution, row);
        }

        if (row.kind !== 'request' && row.kind !== 'command') {
            continue;
        }

        const p = records[i].payload ?? {};
        // A missing phase breaks the cumulative clock. Keep later durations visible.
        let cursor = row.start;

        for (const [key, label] of row.kind === 'command'
            ? commandPhases
            : phases) {
            const duration = nonnegative(p[key]);

            if (duration === null) {
                cursor = null;
                continue;
            }

            const stage = {
                ...event({ type: 'stage' }, i),
                id: row.id + '-' + key,
                label,
                service: row.service,
                start: cursor,
                duration,
            };
            stages.set(stage.id, stage);
            parents.set(stage, row);
            all.push(stage);

            if (cursor !== null) {
                cursor += duration;
            }
        }
    }

    for (const [i, row] of rows.entries()) {
        // Native sensors may share their request span. Prefer an explicit nested span
        // over a stage, and never infer parentage from overlapping durations alone.
        const owner = spans.get(row.span);
        const shared =
            owner &&
            owner !== row &&
            boundary.has(owner.kind) &&
            !boundary.has(row.kind);
        let parent = shared ? owner : spans.get(row.parentSpan);

        if (!parent && !boundary.has(row.kind)) {
            parent =
                executions.get(row.execution) ??
                (localRecords.has(records[i]) ? rows[0] : undefined);
        }

        if (!parent || parent === row) {
            continue;
        }

        const stage = stages.get(parent.id + '-' + row.phase);
        parent = stage ?? parent;
        parents.set(row, parent);
    }

    // Resolve each edge once, even for deeply nested or malformed traces.
    const done = new Set<TimelineRow>();

    for (const row of all) {
        let current: TimelineRow | undefined = row;
        const chain = new Set<TimelineRow>();

        while (current && !done.has(current)) {
            if (chain.has(current)) {
                parents.delete(current);
                break;
            }

            chain.add(current);
            current = parents.get(current);
        }

        for (const item of chain) {
            done.add(item);
        }
    }

    const roots: TimelineRow[] = [];
    let total = 0;
    all.sort((a, b) => (a.start ?? Infinity) - (b.start ?? Infinity));

    for (const row of all) {
        (parents.get(row)?.children ?? roots).push(row);

        if (row.start !== null) {
            total = Math.max(total, row.start + (row.duration ?? 0));
        }
    }

    return { roots, all, total, origin };
}

export function visibleRows(
    roots: TimelineRow[],
    folded: Set<string>,
    search: string,
    kind: string,
    only?: Set<string>,
) {
    const query = search.trim().toLowerCase();
    const filtered = !!(query || kind || only);
    const result: { row: TimelineRow; depth: number }[] = [];
    const stack = roots.map((row) => ({ row, depth: 0 })).reverse();
    const ancestors: typeof result = [];
    let emitted = 0;

    while (stack.length) {
        const item = stack.pop()!;
        const { row, depth } = item;
        ancestors.length = depth;
        ancestors.push(item);
        emitted = Math.min(depth, emitted);

        if (
            (!only || only.has(row.id)) &&
            (!kind || row.kind === kind) &&
            (!query ||
                [row.kind, row.label, row.service, row.span, row.source]
                    .join(' ')
                    .toLowerCase()
                    .includes(query))
        ) {
            while (emitted < ancestors.length) {
                result.push(ancestors[emitted++]);
            }
        }

        if (filtered || !folded.has(row.id)) {
            for (let i = row.children.length - 1; i >= 0; i--) {
                stack.push({ row: row.children[i], depth: depth + 1 });
            }
        }
    }

    return result;
}

export function fitWindow(total: number, left: number, width: number) {
    const size = Math.min(total, Math.max(1, width));

    return { start: Math.max(0, Math.min(total - size, left)), size };
}

export function barPosition(row: TimelineRow, start: number, size: number) {
    if (row.start === null) {
        return null;
    }

    const end = row.start + (row.duration ?? 0);

    if (end < start || row.start > start + size) {
        return null;
    }

    const left = Math.max(0, (row.start - start) / size);

    return {
        left: left * 100,
        width: Math.max(0, Math.min(1, (end - start) / size) - left) * 100,
    };
}

export const rowHeight = 44;
export function virtualRange(count: number, top: number, height: number) {
    const length = Math.ceil(height / rowHeight) + 16;
    const first = Math.min(
        Math.max(0, count - length),
        Math.max(0, Math.floor(top / rowHeight) - 8),
    );

    return { first, end: Math.min(count, first + length) };
}

type Interval = { start: number; end: number; row: TimelineRow };
// Weighted interval scheduling finds the longest non-overlapping sequence.
// Timing alone is not proof that these operations blocked the response.
function slowPath(spans: Interval[]) {
    const sorted = [...spans].sort(
        (a, b) => a.end - b.end || a.start - b.start,
    );
    const cost = [0];
    const previous: number[] = [];

    for (const [i, span] of sorted.entries()) {
        let lo = 0,
            hi = i;

        while (lo < hi) {
            const middle = (lo + hi) >>> 1;

            if (sorted[middle].end <= span.start) {
                lo = middle + 1;
            } else {
                hi = middle;
            }
        }

        previous.push(lo);
        cost.push(Math.max(cost[i], cost[lo] + (span.end - span.start)));
    }

    const ids = new Set<string>();
    let largest: Interval | undefined;

    for (let i = sorted.length; i > 0; ) {
        if (cost[i] === cost[i - 1]) {
            i--;
            continue;
        }

        const item = sorted[i - 1];
        ids.add(item.row.id);

        if (!largest || item.end - item.start > largest.end - largest.start) {
            largest = item;
        }

        i = previous[i - 1];
    }

    return { ids, time: cost[sorted.length], largest };
}

export const categories = [
    'Database',
    'Cache',
    'External APIs',
    'Other events',
    'Concurrent',
    'Unattributed',
] as const;
type Category = (typeof categories)[number];
function category(kind: string): Category {
    if (kind === 'query') {
        return 'Database';
    }

    if (kind === 'cache-event' || kind === 'cache') {
        return 'Cache';
    }

    if (kind === 'outgoing-request') {
        return 'External APIs';
    }

    return 'Other events';
}

export function timelineStats(
    tree: ReturnType<typeof buildTimeline>,
    occurrence = false,
) {
    const root = occurrence ? tree.all.find((r) => r.id === '0') : undefined;
    const request = root?.kind === 'request' ? root : undefined;
    const start = request ? request.start : 0;
    const total = request ? request.duration : tree.total;
    const spans: Interval[] = [];
    const stages: Interval[] = [];
    const repetitions = new Map<string, string[]>();
    const counts = new Map<Category, number>();
    const timed = new Set<Category>();
    const work = (request ? [request] : tree.roots).map((row) => ({
        row,
        owner: '',
    }));

    while (work.length) {
        const { row, owner } = work.pop()!;

        if (request && row !== request && boundary.has(row.kind)) {
            continue;
        }

        const scope = boundary.has(row.kind) ? row.id : owner;

        for (const child of row.children) {
            work.push({ row: child, owner: scope });
        }

        if (boundary.has(row.kind)) {
            continue;
        }

        if (row.queryGroup && (scope || row.execution)) {
            const key = JSON.stringify([
                scope,
                row.execution,
                row.service,
                row.queryGroup,
            ]);
            const group = repetitions.get(key) ?? [];
            group.push(row.id);
            repetitions.set(key, group);
        }

        if (row.kind !== 'stage') {
            const name = category(row.kind);
            counts.set(name, (counts.get(name) ?? 0) + 1);

            if (row.start !== null && row.duration !== null) {
                timed.add(name);
            }
        }

        if (start === null || !total || row.start === null || !row.duration) {
            continue;
        }

        const left = Math.max(0, row.start - start);
        const right = Math.min(total, row.start - start + row.duration);

        if (right > left) {
            (row.kind === 'stage' ? stages : spans).push({
                start: left,
                end: right,
                row,
            });
        }
    }

    const repeats = new Map<string, number>();
    let groups = 0;

    for (const ids of repetitions.values()) {
        if (ids.length < 5) {
            continue;
        }

        groups++;

        for (const id of ids) {
            repeats.set(id, ids.length);
        }
    }

    const edges = spans
        .flatMap((s) => [
            { at: s.start, group: category(s.row.kind), change: 1 },
            { at: s.end, group: category(s.row.kind), change: -1 },
        ])
        .sort((a, b) => a.at - b.at);
    const times = new Map<Category, number>();
    const active = new Map<Category, number>();
    let last = 0;

    if (start !== null && total) {
        edges.push({ at: total, group: 'Unattributed', change: 0 });

        for (const edge of edges) {
            const label: Category =
                active.size > 1
                    ? 'Concurrent'
                    : (active.keys().next().value ?? 'Unattributed');

            if (edge.at > last) {
                times.set(label, (times.get(label) ?? 0) + (edge.at - last));
            }

            const n = (active.get(edge.group) ?? 0) + edge.change;

            if (n) {
                active.set(edge.group, n);
            } else {
                active.delete(edge.group);
            }

            last = edge.at;
        }
    }

    const path = slowPath(spans.length ? spans : stages);
    const parts = categories.map((name) => ({
        name,
        us: times.get(name) ?? 0,
        count: counts.get(name) ?? 0,
        known: !counts.has(name) || timed.has(name),
    }));

    return {
        request,
        total,
        parts,
        path,
        groups,
        repeats,
        measured: !!total && start !== null,
    };
}

export type TimelineStats = ReturnType<typeof timelineStats>;
export function compareTimings(now: TimelineStats, base: TimelineStats) {
    const values: {
        name: string;
        current: number | null;
        baseline: number | null;
    }[] = [
        { name: 'Total duration', current: now.total, baseline: base.total },
    ];

    for (const [index, part] of now.parts.entries()) {
        const other = base.parts[index];

        if (!part.us && !other.us && !part.count && !other.count) {
            continue;
        }

        values.push({
            name: part.name,
            current: now.measured && part.known ? part.us : null,
            baseline: base.measured && other.known ? other.us : null,
        });

        if (part.count || other.count) {
            values.push({
                name: part.name + ' count',
                current: part.count,
                baseline: other.count,
            });
        }
    }

    const phases = (stats: TimelineStats) =>
        new Map(
            stats.request?.children
                .filter((r) => r.kind === 'stage')
                .map((r) => [r.label, r.duration]),
        );
    const a = phases(now),
        b = phases(base);

    for (const name of new Set([...a.keys(), ...b.keys()])) {
        values.push({
            name: 'Stage · ' + name,
            current: a.get(name) ?? null,
            baseline: b.get(name) ?? null,
        });
    }

    return values.map((v) => ({
        ...v,
        delta:
            v.current === null || v.baseline === null
                ? null
                : v.current - v.baseline,
    }));
}
