import { useSyncExternalStore } from 'react';

type Mode = 'UTC' | 'Local';
const key = 'laraowl.time-zone';
const change = 'laraowl:time-zone';
let fallback: Mode | undefined;

function current(): Mode {
    if (fallback) return fallback;
    try {
        return localStorage.getItem(key) === 'Local' ? 'Local' : 'UTC';
    } catch {
        return 'UTC';
    }
}

function subscribe(notify: () => void) {
    const sync = (event: StorageEvent) => {
        if (event.key === key || event.key === null) {
            fallback = undefined;
            notify();
        }
    };
    window.addEventListener(change, notify);
    window.addEventListener('storage', sync);
    return () => {
        window.removeEventListener(change, notify);
        window.removeEventListener('storage', sync);
    };
}

export function setTimeMode(mode: Mode) {
    try {
        localStorage.setItem(key, mode);
        fallback = undefined;
    } catch {
        fallback = mode;
    }
    window.dispatchEvent(new Event(change));
}

export function useTimeMode() {
    return useSyncExternalStore(subscribe, current, (): Mode => 'UTC');
}

export function useDisplayZone() {
    if (useTimeMode() === 'UTC') {
        return 'UTC';
    }

    const zone = Intl.DateTimeFormat().resolvedOptions().timeZone;
    // Keep Local distinct even when the device uses the UTC time zone.
    return zone === 'UTC' ? 'Etc/UTC' : zone;
}

// Laravel also sends UTC database timestamps without an explicit offset.
export function instant(value: string | number | Date) {
    if (value instanceof Date) return value;
    if (
        typeof value === 'string' &&
        /^\d{4}-\d\d-\d\d[ T]\d\d:\d\d(:\d\d(\.\d+)?)?$/.test(value)
    ) {
        return new Date(value.replace(' ', 'T') + 'Z');
    }
    return new Date(value);
}

const styles = {
    full: { dateStyle: 'medium', timeStyle: 'medium' },
    short: { dateStyle: 'medium', timeStyle: 'short' },
    date: { dateStyle: 'medium' },
    time: { timeStyle: 'medium' },
    clock: { timeStyle: 'short' },
    flow: {
        month: 'short',
        day: 'numeric',
        hour: '2-digit',
        minute: '2-digit',
        second: '2-digit',
    },
} satisfies Record<string, Intl.DateTimeFormatOptions>;
const formats = new Map<string, Intl.DateTimeFormat>();

export function displayTime(
    value: string | number | Date | null | undefined,
    zone: string,
    style: keyof typeof styles = 'full',
) {
    if (value == null || value === '') return '—';
    const date = instant(value);
    if (!Number.isFinite(date.getTime())) return '—';
    const id = zone + '/' + style;
    let formatter = formats.get(id);
    if (!formatter) {
        formatter = new Intl.DateTimeFormat('en-GB', {
            ...styles[style],
            timeZone: zone,
            hourCycle: zone === 'UTC' ? 'h23' : 'h12',
        });
        formats.set(id, formatter);
    }
    return formatter.format(date);
}
