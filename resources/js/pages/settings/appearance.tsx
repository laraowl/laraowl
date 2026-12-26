import { Head, router, useForm, usePage } from '@inertiajs/react';
import { Palette, Plus, RotateCcw, Shield, Upload } from 'lucide-react';
import { useState } from 'react';
import { toast } from 'sonner';
import AppearanceController from '@/actions/App/Http/Controllers/Settings/AppearanceController';
import ThemeController from '@/actions/App/Http/Controllers/Settings/ThemeController';
import AppearanceTabs from '@/components/appearance-tabs';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { ThemeEditorDialog } from '@/components/theme-editor-dialog';
import type { ThemeEditorMode } from '@/components/theme-editor-dialog';
import { ThemePreviewCard } from '@/components/theme-preview-card';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Separator } from '@/components/ui/separator';
import {
    persistAppearanceCookie,
    syncAppearance,
    useAppearance,
} from '@/hooks/use-appearance';
import { applyThemeToDocument } from '@/lib/themes';
import { edit as editAppearance } from '@/routes/appearance';
import type { SharedData } from '@/types';
import type {
    Appearance as AppearanceMode,
    ThemeDefinition,
    ThemeFontOption,
} from '@/types/theme';

type Props = {
    themes: ThemeDefinition[];
    fonts: ThemeFontOption[];
    canManageInstanceDefault: boolean;
    hasInstanceDefaultOverride: boolean;
    envDefault: {
        theme: string;
        appearance: AppearanceMode;
    } | null;
};

function InstanceDefaultSection({
    themes,
    defaultTheme,
    defaultAppearance,
    hasOverride,
    envDefault,
}: {
    themes: ThemeDefinition[];
    defaultTheme: string;
    defaultAppearance: AppearanceMode;
    hasOverride: boolean;
    envDefault: { theme: string; appearance: AppearanceMode } | null;
}) {
    const [resetting, setResetting] = useState(false);

    const form = useForm({
        theme: defaultTheme,
        appearance: defaultAppearance,
    });

    const handleSubmit = (event: React.FormEvent) => {
        event.preventDefault();

        form.patch(AppearanceController.updateInstanceDefault.url(), {
            preserveScroll: true,
            onSuccess: () => router.flushAll(),
        });
    };

    const handleResetToEnv = () => {
        setResetting(true);

        router.delete(AppearanceController.resetInstanceDefault.url(), {
            preserveScroll: true,
            onSuccess: () => router.flushAll(),
            onError: () =>
                toast.error('Unable to reset instance default theme.'),
            onFinish: () => setResetting(false),
        });
    };

    return (
        <form onSubmit={handleSubmit} className="space-y-4">
            <div className="flex items-start gap-2.5">
                <Shield className="mt-0.5 size-4 shrink-0 text-muted-foreground" />
                <Heading
                    variant="small"
                    title="Instance default theme"
                    description="Applied to sign-in pages and users who haven't chosen a personal theme. Custom themes selected here are automatically shared across this instance."
                />
            </div>

            <div className="grid gap-4 rounded-xl border border-border bg-card p-4 sm:grid-cols-2">
                <div className="grid gap-2">
                    <Label htmlFor="instance-default-theme">
                        Default theme
                    </Label>
                    <Select
                        value={form.data.theme}
                        onValueChange={(value) => form.setData('theme', value)}
                    >
                        <SelectTrigger id="instance-default-theme">
                            <SelectValue placeholder="Choose default theme" />
                        </SelectTrigger>
                        <SelectContent>
                            {themes.map((item) => (
                                <SelectItem key={item.slug} value={item.slug}>
                                    {item.name}
                                    {item.is_builtin ? '' : ' (Custom)'}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                    <InputError message={form.errors.theme} />
                </div>

                <div className="grid gap-2">
                    <Label htmlFor="instance-default-appearance">
                        Default color mode
                    </Label>
                    <Select
                        value={form.data.appearance}
                        onValueChange={(value) =>
                            form.setData('appearance', value as AppearanceMode)
                        }
                    >
                        <SelectTrigger id="instance-default-appearance">
                            <SelectValue placeholder="Choose color mode" />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem value="dark">Dark</SelectItem>
                            <SelectItem value="light">Light</SelectItem>
                            <SelectItem value="system">System</SelectItem>
                        </SelectContent>
                    </Select>
                    <InputError message={form.errors.appearance} />
                </div>

                <div className="flex flex-wrap items-center justify-between gap-3 sm:col-span-2">
                    {envDefault && (
                        <p className="text-xs text-muted-foreground">
                            Environment fallback:{' '}
                            <code>LARAOWL_THEME={envDefault.theme}</code>,{' '}
                            <code>
                                LARAOWL_APPEARANCE={envDefault.appearance}
                            </code>
                        </p>
                    )}
                    <div className="flex flex-wrap items-center gap-2">
                        {hasOverride && (
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                disabled={resetting || form.processing}
                                onClick={handleResetToEnv}
                            >
                                {resetting
                                    ? 'Resetting...'
                                    : 'Use environment default'}
                            </Button>
                        )}
                        <Button
                            type="submit"
                            size="sm"
                            disabled={form.processing || resetting}
                        >
                            {form.processing
                                ? 'Saving...'
                                : 'Save instance default'}
                        </Button>
                    </div>
                </div>
            </div>
        </form>
    );
}

export default function Appearance({
    themes,
    fonts,
    canManageInstanceDefault,
    hasInstanceDefaultOverride,
    envDefault,
}: Props) {
    const { theme: sharedTheme } = usePage<SharedData>().props;
    const { appearance, resolvedAppearance, updateAppearance } =
        useAppearance();

    const [savingPreference, setSavingPreference] = useState(false);
    const [editorSessionKey, setEditorSessionKey] = useState(0);
    const [editorOpen, setEditorOpen] = useState(false);
    const [editorMode, setEditorMode] = useState<ThemeEditorMode>('create');
    const [editorTab, setEditorTab] = useState<
        'customize' | 'import' | 'export'
    >('customize');
    const [editingTheme, setEditingTheme] = useState<ThemeDefinition | null>(
        null,
    );
    const [seedTheme, setSeedTheme] = useState<ThemeDefinition>(
        () =>
            themes.find((t) => t.slug === sharedTheme.active.slug) ?? themes[0],
    );
    const [themeToDelete, setThemeToDelete] = useState<ThemeDefinition | null>(
        null,
    );
    const [deleting, setDeleting] = useState(false);

    const builtinThemes = themes.filter((t) => t.is_builtin);
    const customThemes = themes.filter((t) => !t.is_builtin);
    const currentThemeObj =
        themes.find((t) => t.slug === sharedTheme.active.slug) ?? themes[0];

    const revertToSharedTheme = () => {
        syncAppearance(sharedTheme.appearance, false);
        applyThemeToDocument(
            sharedTheme.active.tokens,
            sharedTheme.active.fontStack,
            sharedTheme.active.slug,
        );
    };

    const handleAppearanceChange = (mode: AppearanceMode) => {
        updateAppearance(mode, false);
        setSavingPreference(true);

        router.patch(
            AppearanceController.update.url(),
            { appearance: mode },
            {
                preserveScroll: true,
                onSuccess: () => {
                    persistAppearanceCookie(mode);
                    router.flushAll();
                },
                onError: () => {
                    revertToSharedTheme();
                    toast.error('Unable to update color mode.');
                },
                onFinish: () => setSavingPreference(false),
            },
        );
    };

    const handleSelectTheme = (selected: ThemeDefinition) => {
        applyThemeToDocument(selected.tokens, fonts, selected.slug);
        setSavingPreference(true);

        router.patch(
            AppearanceController.update.url(),
            { theme: selected.slug },
            {
                preserveScroll: true,
                onSuccess: () => router.flushAll(),
                onError: () => {
                    revertToSharedTheme();
                    toast.error(
                        'That theme is no longer available. Your previous theme has been restored.',
                    );
                },
                onFinish: () => setSavingPreference(false),
            },
        );
    };

    const handleFollowInstanceDefault = () => {
        const defaultTheme = themes.find(
            (t) => t.slug === sharedTheme.instanceDefault.theme,
        );

        if (defaultTheme) {
            applyThemeToDocument(defaultTheme.tokens, fonts, defaultTheme.slug);
        }

        syncAppearance(sharedTheme.instanceDefault.appearance, false);
        setSavingPreference(true);

        router.patch(
            AppearanceController.update.url(),
            { theme: null, appearance: null },
            {
                preserveScroll: true,
                onSuccess: () => {
                    persistAppearanceCookie(
                        sharedTheme.instanceDefault.appearance,
                    );
                    router.flushAll();
                },
                onError: () => {
                    revertToSharedTheme();
                    toast.error('Unable to reset to instance default.');
                },
                onFinish: () => setSavingPreference(false),
            },
        );
    };

    const openCreateEditor = (
        base: ThemeDefinition,
        tab: 'customize' | 'import' = 'customize',
    ) => {
        setSeedTheme(base);
        setEditingTheme(null);
        setEditorMode('create');
        setEditorTab(tab);
        setEditorSessionKey((k) => k + 1);
        setEditorOpen(true);
    };

    const openEditEditor = (target: ThemeDefinition) => {
        setSeedTheme(target);
        setEditingTheme(target);
        setEditorMode('edit');
        setEditorTab('customize');
        setEditorSessionKey((k) => k + 1);
        setEditorOpen(true);
    };

    const openExportDialog = (target: ThemeDefinition) => {
        setSeedTheme(target);
        setEditingTheme(target);
        setEditorMode('export');
        setEditorTab('export');
        setEditorSessionKey((k) => k + 1);
        setEditorOpen(true);
    };

    const handleDeleteTheme = () => {
        if (!themeToDelete) {
            return;
        }

        setDeleting(true);

        router.delete(ThemeController.destroy.url(themeToDelete.slug), {
            preserveScroll: true,
            onSuccess: () => {
                setThemeToDelete(null);
                router.flushAll();
            },
            onError: () => toast.error('Unable to delete theme.'),
            onFinish: () => setDeleting(false),
        });
    };

    return (
        <>
            <Head title="Appearance settings" />

            <h1 className="sr-only">Appearance settings</h1>

            <div className="space-y-8">
                {/* Color mode */}
                <div className="space-y-4">
                    <Heading
                        variant="small"
                        title="Color mode"
                        description="Choose light mode, dark mode, or follow your operating system preference."
                    />
                    <AppearanceTabs
                        value={appearance}
                        onChange={handleAppearanceChange}
                        disabled={savingPreference}
                    />
                </div>

                <Separator />

                {/* Theme gallery */}
                <div className="space-y-6">
                    <div className="flex flex-wrap items-start justify-between gap-4">
                        <Heading
                            variant="small"
                            title="Themes"
                            description="Switch between built-in themes or create your own palette, radius, and typography."
                        />
                        <div className="flex flex-wrap items-center gap-2">
                            {!sharedTheme.followingInstanceDefault && (
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="sm"
                                    disabled={savingPreference}
                                    onClick={handleFollowInstanceDefault}
                                    className="gap-1.5 text-muted-foreground"
                                >
                                    <RotateCcw className="size-3.5" />
                                    Use instance default
                                </Button>
                            )}
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                onClick={() =>
                                    openCreateEditor(currentThemeObj, 'import')
                                }
                                className="gap-1.5"
                            >
                                <Upload className="size-3.5" />
                                Import theme
                            </Button>
                            <Button
                                type="button"
                                size="sm"
                                onClick={() =>
                                    openCreateEditor(
                                        currentThemeObj,
                                        'customize',
                                    )
                                }
                                className="gap-1.5"
                            >
                                <Plus className="size-3.5" />
                                New custom theme
                            </Button>
                        </div>
                    </div>

                    {/* Built-in themes */}
                    <div className="space-y-3">
                        <h3 className="text-xs font-semibold tracking-wider text-muted-foreground uppercase">
                            Built-in themes
                        </h3>
                        <div
                            className={
                                builtinThemes.length <= 2
                                    ? 'grid gap-4 sm:grid-cols-2'
                                    : 'grid gap-4 sm:grid-cols-2 lg:grid-cols-3'
                            }
                        >
                            {builtinThemes.map((item) => (
                                <ThemePreviewCard
                                    key={item.slug}
                                    theme={item}
                                    fonts={fonts}
                                    previewMode={resolvedAppearance}
                                    isActive={
                                        sharedTheme.active.slug === item.slug
                                    }
                                    isInstanceDefault={
                                        sharedTheme.instanceDefault.theme ===
                                        item.slug
                                    }
                                    disabled={savingPreference}
                                    onSelect={handleSelectTheme}
                                    onDuplicate={(target) =>
                                        openCreateEditor(target, 'customize')
                                    }
                                    onExport={openExportDialog}
                                />
                            ))}
                        </div>
                    </div>

                    {/* Custom themes */}
                    <div className="space-y-3">
                        <h3 className="text-xs font-semibold tracking-wider text-muted-foreground uppercase">
                            Custom themes
                        </h3>

                        {customThemes.length > 0 ? (
                            <div
                                className={
                                    customThemes.length <= 2
                                        ? 'grid gap-4 sm:grid-cols-2'
                                        : 'grid gap-4 sm:grid-cols-2 lg:grid-cols-3'
                                }
                            >
                                {customThemes.map((item) => (
                                    <ThemePreviewCard
                                        key={item.slug}
                                        theme={item}
                                        fonts={fonts}
                                        previewMode={resolvedAppearance}
                                        isActive={
                                            sharedTheme.active.slug ===
                                            item.slug
                                        }
                                        isInstanceDefault={
                                            sharedTheme.instanceDefault
                                                .theme === item.slug
                                        }
                                        disabled={savingPreference}
                                        onSelect={handleSelectTheme}
                                        onDuplicate={(target) =>
                                            openCreateEditor(
                                                target,
                                                'customize',
                                            )
                                        }
                                        onExport={openExportDialog}
                                        onEdit={openEditEditor}
                                        onDelete={setThemeToDelete}
                                    />
                                ))}
                            </div>
                        ) : (
                            <div className="flex flex-col items-center justify-center rounded-xl border border-dashed border-border bg-muted/20 px-6 py-8 text-center">
                                <div className="mb-3 flex size-10 items-center justify-center rounded-full bg-muted text-muted-foreground">
                                    <Palette className="size-5" />
                                </div>
                                <p className="text-sm font-medium text-foreground">
                                    No custom themes yet
                                </p>
                                <p className="mt-1 max-w-md text-xs text-muted-foreground">
                                    Duplicate any built-in preset, design your
                                    own color tokens, or paste a theme directly
                                    from shadcn/ui or tweakcn.
                                </p>
                                <div className="mt-4 flex flex-wrap justify-center gap-2">
                                    <Button
                                        type="button"
                                        size="sm"
                                        onClick={() =>
                                            openCreateEditor(
                                                currentThemeObj,
                                                'customize',
                                            )
                                        }
                                        className="gap-1.5"
                                    >
                                        <Plus className="size-3.5" />
                                        Create theme
                                    </Button>
                                    <Button
                                        type="button"
                                        variant="outline"
                                        size="sm"
                                        onClick={() =>
                                            openCreateEditor(
                                                currentThemeObj,
                                                'import',
                                            )
                                        }
                                        className="gap-1.5"
                                    >
                                        <Upload className="size-3.5" />
                                        Import CSS / JSON
                                    </Button>
                                </div>
                            </div>
                        )}
                    </div>
                </div>

                {/* Instance operator default */}
                {canManageInstanceDefault && (
                    <>
                        <Separator />

                        <InstanceDefaultSection
                            key={`${sharedTheme.instanceDefault.theme}:${sharedTheme.instanceDefault.appearance}:${hasInstanceDefaultOverride}`}
                            themes={themes}
                            defaultTheme={sharedTheme.instanceDefault.theme}
                            defaultAppearance={
                                sharedTheme.instanceDefault.appearance
                            }
                            hasOverride={hasInstanceDefaultOverride}
                            envDefault={envDefault}
                        />
                    </>
                )}
            </div>

            {/* Theme Editor / Importer / Exporter Modal */}
            <ThemeEditorDialog
                key={editorSessionKey}
                open={editorOpen}
                mode={editorMode}
                initialTab={editorTab}
                editingTheme={editingTheme}
                seedTheme={seedTheme}
                activeTheme={sharedTheme.active}
                activeAppearance={sharedTheme.appearance}
                fonts={fonts}
                onOpenChange={setEditorOpen}
            />

            {/* Delete Confirmation Modal */}
            <Dialog
                open={themeToDelete !== null}
                onOpenChange={(open) => {
                    if (!open) {
                        setThemeToDelete(null);
                    }
                }}
            >
                <DialogContent className="sm:max-w-md">
                    <DialogHeader>
                        <DialogTitle>
                            Delete &ldquo;{themeToDelete?.name}&rdquo;?
                        </DialogTitle>
                        <DialogDescription>
                            This permanently deletes this custom theme. Any
                            users currently using it will automatically fall
                            back to the instance default theme.
                        </DialogDescription>
                    </DialogHeader>
                    <DialogFooter>
                        <Button
                            type="button"
                            variant="ghost"
                            disabled={deleting}
                            onClick={() => setThemeToDelete(null)}
                        >
                            Cancel
                        </Button>
                        <Button
                            type="button"
                            variant="destructive"
                            disabled={deleting}
                            onClick={handleDeleteTheme}
                        >
                            {deleting ? 'Deleting...' : 'Delete theme'}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </>
    );
}

Appearance.layout = {
    breadcrumbs: [
        {
            title: 'Appearance settings',
            href: editAppearance(),
        },
    ],
    wide: true,
};
