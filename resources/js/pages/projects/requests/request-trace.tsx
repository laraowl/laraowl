import { useEffect, useState } from 'react';
import { TraceTimeline } from '@/components/trace-timeline';
import { Spinner } from '@/components/ui/spinner';
import { localEvents } from '@/lib/telemetry-details';
import {
    useTimelineUrl,
    timelineRead,
    useTimelinePages,
} from '@/lib/timeline-pages';
import type { TimelineRecord } from '@/lib/trace-timeline';

type Root = TimelineRecord & { id: string; trace_id?: string };
const empty: TimelineRecord[] = [];
export default function RequestTrace({ id }: { id: number }) {
    const url = useTimelineUrl();
    const [record, setRecord] = useState<Root | null>();
    useEffect(() => {
        const controller = new AbortController();
        timelineRead<Root[]>(url + '/requests?id=' + id, controller.signal)
            .then((rows) => {
                if (!controller.signal.aborted) {
                    setRecord(rows[0] ?? null);
                }
            })
            .catch(() => {
                if (!controller.signal.aborted) {
                    setRecord(null);
                }
            });

        return () => controller.abort();
    }, [id, url]);
    const { rows, state } = useTimelinePages(
        empty,
        record?.trace_id,
        String(id),
        false,
        true,
    );

    if (record === undefined) {
        return <Spinner />;
    }

    if (!record) {
        return (
            <p role="alert">Request unavailable. Close and reopen to retry.</p>
        );
    }

    return (
        <TraceTimeline
            records={[record, ...rows]}
            local={localEvents(record, rows)}
            page={state}
        />
    );
}
