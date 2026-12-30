// @ts-check

/** Format a duration in microseconds. Zoomed rulers need enough digits to
 * distinguish adjacent ticks, even when inspecting a very late span.
 * @param {number | null} us
 * @param {number} [windowUs]
 */
export function timeLabel(us, windowUs = Infinity) {
    if (us === null || !Number.isFinite(us) || us < 0) {
        return '—';
    }

    if (us === 0) {
        return '0 ms';
    }

    if (us < 0.0005) {
        return '<1 ns';
    }

    if (us < 0.9995) {
        return Math.round(us * 1000) + ' ns';
    }

    // Round before splitting units so a carry never renders as 60 seconds.
    const precision = Math.min(
        9,
        Math.max(2, Math.ceil(Math.log10(1e8 / windowUs))),
    );
    const quantum =
        10 ** Math.min(us < 1000 ? -3 : us < 1e6 ? 1 : 4, 6 - precision);
    const rounded = Math.round(us / quantum) * quantum;

    if (rounded < 1000) {
        return +rounded.toFixed(3) + ' µs';
    }

    if (rounded < 1e6) {
        return +(rounded / 1000).toFixed(Math.max(2, precision - 3)) + ' ms';
    }

    const hours = Math.floor(rounded / 3.6e9);
    const minutes = Math.floor(rounded / 6e7) % 60;
    const seconds = +((rounded % 6e7) / 1e6).toFixed(precision);

    if (!hours && !minutes) {
        return seconds + ' s';
    }

    return [
        hours && hours + 'h',
        minutes && minutes + 'm',
        seconds && seconds + 's',
    ]
        .filter(Boolean)
        .join(' ');
}

/** @param {number} us */
export function exactTimeLabel(us) {
    return us.toLocaleString('en-US', { maximumFractionDigits: 3 }) + ' µs';
}
