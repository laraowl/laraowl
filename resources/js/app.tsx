import { createInertiaApp, router } from '@inertiajs/react';
import { Toaster } from '@/components/ui/sonner';
import { TooltipProvider } from '@/components/ui/tooltip';
import { initializeTheme, syncAppearance } from '@/hooks/use-appearance';
import AppLayout from '@/layouts/app-layout';
import AuthLayout from '@/layouts/auth-layout';
import SettingsLayout from '@/layouts/settings/layout';
import '@/lib/echo';
import { applyThemeToDocument } from '@/lib/themes';
import type { SharedThemeData } from '@/types/theme';

const appName = import.meta.env.VITE_APP_NAME || 'Laravel';

function syncSharedTheme(theme: SharedThemeData | undefined): void {
    if (!theme) {
        return;
    }

    syncAppearance(theme.appearance, false);
    applyThemeToDocument(
        theme.active.tokens,
        theme.active.fontStack,
        theme.active.slug,
    );
}

// Sync only on fresh server responses (`success`), not on browser history
// popstate restores (`navigate`), so Back/Forward never reverts to an older theme.
router.on('success', (event) => {
    const sharedTheme = event.detail.page.props.theme as
        | SharedThemeData
        | undefined;

    syncSharedTheme(sharedTheme);
});

createInertiaApp({
    title: (title) => (title ? `${title} - ${appName}` : appName),
    layout: (name) => {
        switch (true) {
            case name === 'projects/create/index' || name === 'teams/create':
                return null;

            case name.startsWith('auth/'):
                return AuthLayout;
            case name.startsWith('settings/'):
            case name.startsWith('teams/') && name !== 'teams/create':
                return [AppLayout, SettingsLayout];
            default:
                return AppLayout;
        }
    },
    strictMode: true,
    withApp(app) {
        return (
            <TooltipProvider delayDuration={0}>
                {app}
                <Toaster />
            </TooltipProvider>
        );
    },
    progress: {
        color: '#4B5563',
    },
});

// Initialize appearance class & system color-scheme listener on load.
initializeTheme();
