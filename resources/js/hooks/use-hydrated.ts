import { useSyncExternalStore } from 'react';

const subscribe = () => () => {};

// Use deterministic values until the browser can apply its locale and platform.
export function useHydrated() {
    return useSyncExternalStore(
        subscribe,
        () => true,
        () => false,
    );
}
