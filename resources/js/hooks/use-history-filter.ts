import { displayTime, useDisplayZone } from '@/lib/display-time';
import { useState } from 'react';
import { formatMicroSeconds } from '@/lib/utils';

type HistoryRow = {
    id: number | string;
    created_at?: string;
    payload?: Record<string, unknown>;
};
export function useHistoryFilter<T extends HistoryRow>(rows: T[]) {
    const displayZone = useDisplayZone();
    const [search, setSearch] = useState('');
    const term = search.trim().toLowerCase();
    const visible = term
        ? rows.filter((row: T) =>
              [
                  row.id,
                  row.created_at,
                  row.created_at && displayTime(row.created_at, displayZone),
                  row.payload?.status_code,
                  row.payload?.status,
                  row.payload?.file,
                  row.payload?.line,
                  row.payload?.url,
                  row.payload?.command,
                  row.payload?.duration,
                  row.payload?.duration != null
                      ? formatMicroSeconds(Number(row.payload.duration))
                      : null,
              ].some((value) =>
                  String(value ?? '')
                      .toLowerCase()
                      .includes(term),
              ),
          )
        : rows;

    return { search, setSearch, term, visible };
}
