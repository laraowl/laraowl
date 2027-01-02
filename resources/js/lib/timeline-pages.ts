import { usePage } from '@inertiajs/react';
import { useEffect, useState, useMemo } from 'react';

export function useTimelineUrl() {
    const path = usePage().url.split(/[?#]/)[0];

    return (
        path.replace(/\/(records\/[^/]+|insights|requests\/live)\/?$/, '') +
        '/timeline'
    );
}

export async function timelineRead<T>(
    url: string,
    signal: AbortSignal,
): Promise<T> {
    const response = await fetch(url, {
        signal,
        headers: { Accept: 'application/json' },
        mode: 'same-origin',
        cache: 'no-store',
    });

    if (!response.ok) {
        throw new Error('Timeline unavailable');
    }

    return response.json();
}

const empty: never[] = [];

type Batch<T> = { events: T[]; next: string | null };
type Progress<T> = {
    source: string;
    extra: T[];
    cursor: string | null;
    status: 'loading' | 'failed' | 'paused' | 'done';
};
export type PageStatus = {
    status: Progress<unknown>['status'];
    resume: () => void;
};

// Fetch sequentially by ingestion id. Publish batches rather than rebuilding a
// large trace on each response. Pause periodically for very large traces.
export function useTimelinePages<T extends { id?: string | number | null }>(
    initial: T[],
    trace: string | undefined,
    except: string,
    summary = false,
    fromStart = false,
) {
    const url = useTimelineUrl();
    const cursor = fromStart
        ? '0'
        : trace && initial.length === 200
          ? initial.reduce((last, row) => {
                const id = String(row.id ?? 0);

                return BigInt(id) > BigInt(last) ? id : last;
            }, '0')
          : null;
    const source =
        trace && cursor
            ? url +
              '/events?' +
              new URLSearchParams({
                  trace,
                  except,
                  summary: summary ? '1' : '0',
              })
            : '';
    const [progress, update] = useState<Progress<T>>();
    const [restart, resume] = useState(0);
    const [checkpoint, save] = useState<Progress<T>>();
    useEffect(() => {
        if (!source || cursor === null) {
            return;
        }

        const controller = new AbortController();
        async function load() {
            const saved =
                checkpoint?.source === source ? checkpoint : undefined;
            let after: string | null = saved?.cursor ?? cursor;
            const extra = [...(saved?.extra ?? [])];
            const publish = (status: Progress<T>['status']) => {
                if (!controller.signal.aborted) {
                    update({
                        source,
                        extra: extra.slice(),
                        cursor: after,
                        status,
                    });
                }
            };

            if (saved) {
                publish('loading');
            }

            try {
                for (let page = 1; after !== null; page++) {
                    const batch: Batch<T> = await timelineRead(
                        source + '&after=' + after,
                        controller.signal,
                    );

                    if (controller.signal.aborted) {
                        return;
                    }

                    if (
                        batch.next !== null &&
                        BigInt(batch.next) <= BigInt(after)
                    ) {
                        throw new Error('Invalid cursor');
                    }

                    extra.push(...batch.events);
                    after = batch.next;

                    if (!after) {
                        return publish('done');
                    }

                    if (page === 50) {
                        return publish('paused');
                    }

                    if (page % 5 === 0) {
                        publish('loading');
                    }
                }
            } catch {
                publish('failed');
            }
        }
        void load();

        return () => controller.abort();
    }, [source, cursor, checkpoint, restart]);
    const page = progress?.source === source ? progress : undefined;
    const state: PageStatus = {
        status: page?.status ?? (source ? 'loading' : 'done'),
        resume: () => {
            save(page);
            resume((n) => n + 1);
        },
    };

    const seed = initial.length ? initial : empty;
    const rows = useMemo(
        () => (page ? [...seed, ...page.extra] : seed),
        [seed, page],
    );

    return { rows, state };
}
