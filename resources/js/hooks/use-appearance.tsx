import { useCallback, useSyncExternalStore } from 'react';
import type { Appearance, ResolvedAppearance } from '@/types/theme';

export type { Appearance, ResolvedAppearance };

export type UseAppearanceReturn = {
    readonly appearance: Appearance;
    readonly resolvedAppearance: ResolvedAppearance;
    readonly updateAppearance: (
        mode: Appearance,
        persistCookie?: boolean,
    ) => void;
};

const listeners = new Set<() => void>();

let currentAppearance: Appearance = 'dark';
let currentResolvedAppearance: ResolvedAppearance = 'dark';
let systemMediaQuery: MediaQueryList | null = null;
let initialized = false;

const prefersDark = (): boolean => {
    if (typeof window === 'undefined') {
        return true;
    }

    return window.matchMedia('(prefers-color-scheme: dark)').matches;
};

const resolveMode = (mode: Appearance): ResolvedAppearance =>
    mode === 'system' ? (prefersDark() ? 'dark' : 'light') : mode;

export const persistAppearanceCookie = (mode: Appearance, days = 365): void => {
    if (typeof document === 'undefined') {
        return;
    }

    const maxAge = days * 24 * 60 * 60;
    document.cookie = `appearance=${encodeURIComponent(mode)};path=/;max-age=${maxAge};SameSite=Lax`;
};

const isAppearance = (value: unknown): value is Appearance =>
    value === 'light' || value === 'dark' || value === 'system';

const notify = (): void => {
    listeners.forEach((listener) => listener());
};

const applyAppearanceClass = (mode: Appearance): ResolvedAppearance => {
    const resolved = resolveMode(mode);

    if (typeof document !== 'undefined') {
        const isDark = resolved === 'dark';

        document.documentElement.classList.toggle('dark', isDark);
        document.documentElement.style.colorScheme = resolved;
        document.documentElement.dataset.appearance = mode;
    }

    return resolved;
};

const handleSystemThemeChange = (): void => {
    if (currentAppearance === 'system') {
        currentResolvedAppearance = applyAppearanceClass('system');
        notify();
    }
};

export function syncAppearance(mode: Appearance, persistCookie = false): void {
    currentAppearance = mode;
    currentResolvedAppearance = applyAppearanceClass(mode);

    if (persistCookie) {
        persistAppearanceCookie(mode);
    }

    notify();
}

export function initializeTheme(): void {
    if (typeof window === 'undefined') {
        return;
    }

    const attr = document.documentElement.dataset.appearance;

    if (isAppearance(attr)) {
        currentAppearance = attr;
    } else {
        currentAppearance = document.documentElement.classList.contains('dark')
            ? 'dark'
            : 'light';
    }

    currentResolvedAppearance = applyAppearanceClass(currentAppearance);

    if (!initialized) {
        initialized = true;
        systemMediaQuery = window.matchMedia('(prefers-color-scheme: dark)');
        systemMediaQuery.addEventListener('change', handleSystemThemeChange);
    }
}

const subscribe = (callback: () => void): (() => void) => {
    listeners.add(callback);

    return () => {
        listeners.delete(callback);
    };
};

const getAppearanceSnapshot = (): Appearance => currentAppearance;
const getResolvedSnapshot = (): ResolvedAppearance => currentResolvedAppearance;
const getServerAppearanceSnapshot = (): Appearance => 'dark';
const getServerResolvedSnapshot = (): ResolvedAppearance => 'dark';

export function useAppearance(): UseAppearanceReturn {
    const appearance = useSyncExternalStore(
        subscribe,
        getAppearanceSnapshot,
        getServerAppearanceSnapshot,
    );

    const resolvedAppearance = useSyncExternalStore(
        subscribe,
        getResolvedSnapshot,
        getServerResolvedSnapshot,
    );

    const updateAppearance = useCallback(
        (mode: Appearance, persistCookie = true) => {
            syncAppearance(mode, persistCookie);
        },
        [],
    );

    return {
        appearance,
        resolvedAppearance,
        updateAppearance,
    } as const;
}
