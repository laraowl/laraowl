import { router, useForm } from '@inertiajs/react';
import {
    Check,
    Copy,
    Download,
    Eye,
    EyeOff,
    Moon,
    Sun,
    Upload,
} from 'lucide-react';
import { useEffect, useMemo, useRef, useState } from 'react';
import ThemeController from '@/actions/App/Http/Controllers/Settings/ThemeController';
import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Switch } from '@/components/ui/switch';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { syncAppearance, useAppearance } from '@/hooks/use-appearance';
import { useClipboard } from '@/hooks/use-clipboard';
import {
    ALL_COLOR_TOKEN_KEYS,
    applyThemeToDocument,
    buildThemeCss,
    cloneThemeTokens,
    cssColorToHex,
    isValidCssColor,
    isValidRadius,
    mergePickedHexWithAlpha,
    parseImportedTheme,
    RADIUS_PRESETS,
    THEME_TOKEN_GROUPS,
    themeToJson,
} from '@/lib/themes';
import { cn } from '@/lib/utils';
import type {
    Appearance,
    ThemeColorTokenKey,
    ThemeDefinition,
    ThemeFontOption,
    ThemeTokens,
} from '@/types/theme';

export type ThemeEditorMode = 'create' | 'edit' | 'export';

type ThemeEditorDialogProps = {
    open: boolean;
    mode: ThemeEditorMode;
    initialTab?: 'customize' | 'import' | 'export';
    editingTheme: ThemeDefinition | null;
    seedTheme: ThemeDefinition;
    activeTheme: { slug: string; fontStack: string; tokens: ThemeTokens };
    activeAppearance: Appearance;
    fonts: ThemeFontOption[];
    onOpenChange: (open: boolean) => void;
};

type ThemeFormData = {
    name: string;
    description: string;
    is_shared: boolean;
    apply: boolean;
    tokens: ThemeTokens;
};

export function ThemeEditorDialog({
    open,
    mode,
    initialTab = 'customize',
    editingTheme,
    seedTheme,
    activeTheme,
    activeAppearance,
    fonts,
    onOpenChange,
}: ThemeEditorDialogProps) {
    const { resolvedAppearance } = useAppearance();
    const [copiedText, copy] = useClipboard();

    const [activeTab, setActiveTab] = useState<
        'customize' | 'import' | 'export'
    >(mode === 'export' ? 'export' : initialTab);
    const [editingPalette, setEditingPalette] = useState<'light' | 'dark'>(
        resolvedAppearance,
    );
    const [livePreview, setLivePreview] = useState(mode !== 'export');
    const [importText, setImportText] = useState('');
    const [importFeedback, setImportFeedback] = useState<{
        type: 'success' | 'error';
        message: string;
    } | null>(null);
    const [clientError, setClientError] = useState<string | null>(null);
    const [exportFormat, setExportFormat] = useState<'css' | 'json'>('css');

    const didSaveRef = useRef(false);

    const sourceTheme =
        (mode === 'edit' || mode === 'export') && editingTheme
            ? editingTheme
            : seedTheme;

    const isLockedShared =
        mode === 'edit' && Boolean(editingTheme?.is_instance_default);

    const form = useForm<ThemeFormData>({
        name:
            mode === 'create'
                ? sourceTheme.slug === 'default' && initialTab === 'import'
                    ? 'Custom Theme'
                    : `${sourceTheme.name} Copy`
                : sourceTheme.name,
        description: sourceTheme.description ?? '',
        is_shared: mode === 'edit' ? sourceTheme.is_shared : false,
        apply: true,
        tokens: cloneThemeTokens(sourceTheme.tokens),
    });

    // Apply live preview tokens & palette mode while dialog is open.
    useEffect(() => {
        if (!open) {
            return;
        }

        if (livePreview && mode !== 'export') {
            applyThemeToDocument(form.data.tokens, fonts);
            syncAppearance(editingPalette, false);
        } else {
            applyThemeToDocument(
                activeTheme.tokens,
                activeTheme.fontStack,
                activeTheme.slug,
            );
            syncAppearance(activeAppearance, false);
        }
    }, [
        open,
        livePreview,
        mode,
        form.data.tokens,
        editingPalette,
        fonts,
        activeTheme,
        activeAppearance,
    ]);

    // Restore original active theme & appearance if user closes without saving.
    useEffect(() => {
        if (!open) {
            return;
        }

        return () => {
            if (!didSaveRef.current) {
                applyThemeToDocument(
                    activeTheme.tokens,
                    activeTheme.fontStack,
                    activeTheme.slug,
                );
                syncAppearance(activeAppearance, false);
            }
        };
    }, [open, activeTheme, activeAppearance]);

    const exportContent = useMemo(() => {
        if (exportFormat === 'json') {
            return themeToJson({
                name: form.data.name || 'Custom Theme',
                description: form.data.description,
                tokens: form.data.tokens,
            });
        }

        return buildThemeCss(form.data.tokens, fonts, true);
    }, [
        exportFormat,
        form.data.name,
        form.data.description,
        form.data.tokens,
        fonts,
    ]);

    const updateColorToken = (
        palette: 'light' | 'dark',
        key: ThemeColorTokenKey,
        value: string,
    ) => {
        setClientError(null);
        form.setData('tokens', {
            ...form.data.tokens,
            [palette]: {
                ...form.data.tokens[palette],
                [key]: value,
            },
        });
    };

    const handleImport = () => {
        const result = parseImportedTheme(importText, form.data.tokens, fonts);

        if (result.error) {
            setImportFeedback({ type: 'error', message: result.error });

            return;
        }

        setClientError(null);
        form.setData((current) => ({
            ...current,
            name: result.name && mode === 'create' ? result.name : current.name,
            description:
                result.description !== undefined && mode === 'create'
                    ? result.description
                    : current.description,
            tokens: result.tokens,
        }));

        const skippedNote =
            result.skippedKeys.length > 0
                ? ` (${result.skippedKeys.length} unsupported skipped)`
                : '';

        setImportFeedback({
            type: 'success',
            message: `Imported ${result.importedCount} theme tokens${skippedNote}. Review them in Customize or click Save.`,
        });
        setActiveTab('customize');
    };

    const handleDownloadExport = () => {
        const slug =
            (form.data.name || 'laraowl-theme')
                .toLowerCase()
                .replace(/[^a-z0-9]+/g, '-')
                .replace(/(^-|-$)/g, '') || 'laraowl-theme';

        const extension = exportFormat === 'json' ? 'json' : 'css';
        const mime = exportFormat === 'json' ? 'application/json' : 'text/css';
        const blob = new Blob([exportContent], { type: mime });
        const url = URL.createObjectURL(blob);
        const link = document.createElement('a');
        link.href = url;
        link.download = `${slug}.${extension}`;
        link.click();
        URL.revokeObjectURL(url);
    };

    const validateClientTokens = (): boolean => {
        if (!form.data.name.trim()) {
            setActiveTab('customize');
            setClientError('Please enter a theme name.');

            return false;
        }

        if (!isValidRadius(form.data.tokens.radius)) {
            setActiveTab('customize');
            setClientError(
                'Border radius must be a valid CSS length (e.g. 0rem, 0.5rem, 12px).',
            );

            return false;
        }

        for (const palette of ['light', 'dark'] as const) {
            for (const key of ALL_COLOR_TOKEN_KEYS) {
                if (!isValidCssColor(form.data.tokens[palette][key])) {
                    setActiveTab('customize');
                    setEditingPalette(palette);
                    setClientError(
                        `Invalid ${palette} palette color for "${key}". Use hex, oklch, hsl, or rgb.`,
                    );

                    return false;
                }
            }
        }

        setClientError(null);

        return true;
    };

    const handleServerErrors = (errors: Record<string, string>) => {
        const keys = Object.keys(errors);

        if (keys.length === 0) {
            return;
        }

        setActiveTab('customize');

        const firstDarkError = keys.find((k) => k.startsWith('tokens.dark.'));
        const firstLightError = keys.find((k) => k.startsWith('tokens.light.'));

        if (firstDarkError && !firstLightError) {
            setEditingPalette('dark');
        } else if (firstLightError && !firstDarkError) {
            setEditingPalette('light');
        }

        setClientError(errors[keys[0]]);
    };

    const handleSubmit = (event: React.FormEvent) => {
        event.preventDefault();

        if (!validateClientTokens()) {
            return;
        }

        if (mode === 'edit' && editingTheme) {
            form.patch(ThemeController.update.url(editingTheme.slug), {
                preserveScroll: true,
                onSuccess: () => {
                    didSaveRef.current = editingTheme.slug === activeTheme.slug;
                    router.flushAll();
                    onOpenChange(false);
                },
                onError: handleServerErrors,
            });

            return;
        }

        form.post(ThemeController.store.url(), {
            preserveScroll: true,
            onSuccess: () => {
                didSaveRef.current = form.data.apply;
                router.flushAll();
                onOpenChange(false);
            },
            onError: handleServerErrors,
        });
    };

    const title =
        mode === 'export'
            ? `Export "${form.data.name}"`
            : mode === 'edit'
              ? `Edit "${editingTheme?.name ?? 'Theme'}"`
              : 'Create custom theme';

    const description =
        mode === 'export'
            ? 'Copy or download these tokens as shadcn/Tailwind v4 CSS or LaraOwl JSON.'
            : 'Customize colors, border radius, and typography, or import from shadcn/ui and tweakcn.';

    const isCopied = copiedText === exportContent;

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="flex max-h-[88vh] flex-col gap-0 overflow-hidden p-0 sm:max-w-3xl">
                <DialogHeader className="border-b border-border px-6 py-4">
                    <div className="flex items-start justify-between gap-4 pr-6">
                        <div>
                            <DialogTitle>{title}</DialogTitle>
                            <DialogDescription className="mt-1">
                                {description}
                            </DialogDescription>
                        </div>
                        {mode !== 'export' && (
                            <Button
                                type="button"
                                variant={livePreview ? 'secondary' : 'outline'}
                                size="sm"
                                aria-pressed={livePreview}
                                className="shrink-0 gap-1.5"
                                onClick={() => setLivePreview((prev) => !prev)}
                            >
                                {livePreview ? (
                                    <Eye className="size-3.5" />
                                ) : (
                                    <EyeOff className="size-3.5" />
                                )}
                                Live preview
                            </Button>
                        )}
                    </div>
                </DialogHeader>

                <form
                    onSubmit={handleSubmit}
                    className="flex min-h-0 flex-1 flex-col"
                >
                    <Tabs
                        value={activeTab}
                        onValueChange={(val) =>
                            setActiveTab(
                                val as 'customize' | 'import' | 'export',
                            )
                        }
                        className="flex min-h-0 flex-1 flex-col gap-0"
                    >
                        {mode !== 'export' && (
                            <div className="border-b border-border bg-muted/20 px-6 py-2.5">
                                <TabsList>
                                    <TabsTrigger value="customize">
                                        Customize
                                    </TabsTrigger>
                                    <TabsTrigger value="import">
                                        <Upload className="size-3.5" />
                                        Import CSS / JSON
                                    </TabsTrigger>
                                    <TabsTrigger value="export">
                                        <Download className="size-3.5" />
                                        Export
                                    </TabsTrigger>
                                </TabsList>
                            </div>
                        )}

                        <div className="custom-scrollbar min-h-0 flex-1 overflow-y-auto px-6 py-5">
                            {clientError && mode !== 'export' && (
                                <div
                                    role="alert"
                                    className="mb-4 rounded-lg border border-destructive/40 bg-destructive/10 px-3 py-2 text-xs text-destructive"
                                >
                                    {clientError}
                                </div>
                            )}

                            <TabsContent
                                value="customize"
                                className="mt-0 space-y-6"
                            >
                                {/* Identity & visibility */}
                                <div className="grid gap-4 sm:grid-cols-2">
                                    <div className="grid gap-1.5">
                                        <Label htmlFor="theme-name">
                                            Theme name
                                        </Label>
                                        <Input
                                            id="theme-name"
                                            value={form.data.name}
                                            onChange={(e) => {
                                                setClientError(null);
                                                form.setData(
                                                    'name',
                                                    e.target.value,
                                                );
                                            }}
                                            placeholder="e.g. Acme Brand Theme"
                                            maxLength={80}
                                            required
                                        />
                                        <InputError
                                            message={form.errors.name}
                                        />
                                    </div>

                                    <div className="grid gap-1.5">
                                        <Label htmlFor="theme-description">
                                            Description (optional)
                                        </Label>
                                        <Input
                                            id="theme-description"
                                            value={form.data.description}
                                            onChange={(e) =>
                                                form.setData(
                                                    'description',
                                                    e.target.value,
                                                )
                                            }
                                            placeholder="Short note about this palette"
                                            maxLength={255}
                                        />
                                        <InputError
                                            message={form.errors.description}
                                        />
                                    </div>
                                </div>

                                <div className="flex flex-wrap items-center justify-between gap-4 rounded-lg border border-border bg-muted/25 px-4 py-3">
                                    <div className="space-y-0.5">
                                        <Label
                                            htmlFor="theme-shared"
                                            className="text-sm font-medium"
                                        >
                                            Share with this instance
                                        </Label>
                                        <p className="text-xs text-muted-foreground">
                                            {isLockedShared
                                                ? 'This theme is currently the instance default and must remain shared.'
                                                : 'Allow other users on this LaraOwl server to select and duplicate this theme.'}
                                        </p>
                                        <InputError
                                            message={form.errors.is_shared}
                                        />
                                    </div>
                                    <Switch
                                        id="theme-shared"
                                        disabled={isLockedShared}
                                        checked={form.data.is_shared}
                                        onCheckedChange={(checked) =>
                                            form.setData('is_shared', checked)
                                        }
                                    />
                                </div>

                                {/* Typography & Corner Radius */}
                                <div className="grid gap-4 sm:grid-cols-2">
                                    <div className="grid gap-2">
                                        <Label htmlFor="theme-font">
                                            Font family
                                        </Label>
                                        <Select
                                            value={form.data.tokens.font}
                                            onValueChange={(value) =>
                                                form.setData('tokens', {
                                                    ...form.data.tokens,
                                                    font: value,
                                                })
                                            }
                                        >
                                            <SelectTrigger id="theme-font">
                                                <SelectValue placeholder="Choose a font" />
                                            </SelectTrigger>
                                            <SelectContent>
                                                {fonts.map((font) => (
                                                    <SelectItem
                                                        key={font.key}
                                                        value={font.key}
                                                    >
                                                        <span
                                                            style={{
                                                                fontFamily:
                                                                    font.stack,
                                                            }}
                                                        >
                                                            {font.label}
                                                        </span>
                                                    </SelectItem>
                                                ))}
                                            </SelectContent>
                                        </Select>
                                        <InputError
                                            message={
                                                (
                                                    form.errors as Record<
                                                        string,
                                                        string
                                                    >
                                                )['tokens.font']
                                            }
                                        />
                                    </div>

                                    <div className="grid gap-2">
                                        <div className="flex items-center justify-between">
                                            <Label htmlFor="theme-radius">
                                                Border radius
                                            </Label>
                                            <span className="font-mono text-xs text-muted-foreground">
                                                {form.data.tokens.radius}
                                            </span>
                                        </div>
                                        <div className="flex flex-wrap gap-1.5">
                                            {RADIUS_PRESETS.map((preset) => {
                                                const active =
                                                    form.data.tokens.radius ===
                                                    preset.value;

                                                return (
                                                    <button
                                                        key={preset.value}
                                                        type="button"
                                                        aria-pressed={active}
                                                        onClick={() => {
                                                            setClientError(
                                                                null,
                                                            );
                                                            form.setData(
                                                                'tokens',
                                                                {
                                                                    ...form.data
                                                                        .tokens,
                                                                    radius: preset.value,
                                                                },
                                                            );
                                                        }}
                                                        className={cn(
                                                            'rounded-md border px-2.5 py-1 text-xs font-medium transition-colors',
                                                            active
                                                                ? 'border-primary bg-primary text-primary-foreground'
                                                                : 'border-border bg-background text-muted-foreground hover:text-foreground',
                                                        )}
                                                    >
                                                        {preset.label}
                                                    </button>
                                                );
                                            })}
                                            <Input
                                                id="theme-radius"
                                                value={form.data.tokens.radius}
                                                onChange={(e) => {
                                                    setClientError(null);
                                                    form.setData('tokens', {
                                                        ...form.data.tokens,
                                                        radius: e.target.value,
                                                    });
                                                }}
                                                className={cn(
                                                    'h-7 w-24 font-mono text-xs',
                                                    !isValidRadius(
                                                        form.data.tokens.radius,
                                                    ) && 'border-destructive',
                                                )}
                                                aria-label="Custom border radius"
                                            />
                                        </div>
                                        <InputError
                                            message={
                                                (
                                                    form.errors as Record<
                                                        string,
                                                        string
                                                    >
                                                )['tokens.radius']
                                            }
                                        />
                                    </div>
                                </div>

                                {/* Palette selector (Light vs Dark tokens) */}
                                <div className="space-y-4">
                                    <div className="flex flex-wrap items-center justify-between gap-2 border-b border-border pb-3">
                                        <div>
                                            <h4 className="text-sm font-semibold">
                                                Color palette
                                            </h4>
                                            <p className="text-xs text-muted-foreground">
                                                Edit Light and Dark palettes
                                                independently. Accepts hex,
                                                oklch, hsl, or rgb values.
                                            </p>
                                        </div>
                                        <div className="inline-flex gap-1 rounded-lg border border-border bg-muted p-1">
                                            <button
                                                type="button"
                                                aria-pressed={
                                                    editingPalette === 'light'
                                                }
                                                onClick={() =>
                                                    setEditingPalette('light')
                                                }
                                                className={cn(
                                                    'flex items-center gap-1.5 rounded-md px-3 py-1 text-xs font-medium transition-colors',
                                                    editingPalette === 'light'
                                                        ? 'bg-card text-foreground shadow-xs'
                                                        : 'text-muted-foreground hover:text-foreground',
                                                )}
                                            >
                                                <Sun className="size-3.5" />
                                                Light palette
                                            </button>
                                            <button
                                                type="button"
                                                aria-pressed={
                                                    editingPalette === 'dark'
                                                }
                                                onClick={() =>
                                                    setEditingPalette('dark')
                                                }
                                                className={cn(
                                                    'flex items-center gap-1.5 rounded-md px-3 py-1 text-xs font-medium transition-colors',
                                                    editingPalette === 'dark'
                                                        ? 'bg-card text-foreground shadow-xs'
                                                        : 'text-muted-foreground hover:text-foreground',
                                                )}
                                            >
                                                <Moon className="size-3.5" />
                                                Dark palette
                                            </button>
                                        </div>
                                    </div>

                                    <div className="space-y-5">
                                        {THEME_TOKEN_GROUPS.map((group) => (
                                            <div
                                                key={group.id}
                                                className="space-y-2.5 rounded-xl border border-border bg-muted/15 p-4"
                                            >
                                                <div>
                                                    <h5 className="text-xs font-semibold tracking-wide text-foreground uppercase">
                                                        {group.label}
                                                    </h5>
                                                    <p className="text-xs text-muted-foreground">
                                                        {group.description}
                                                    </p>
                                                </div>

                                                <div className="grid gap-3 sm:grid-cols-2">
                                                    {group.tokens.map(
                                                        (token) => {
                                                            const currentValue =
                                                                form.data
                                                                    .tokens[
                                                                    editingPalette
                                                                ][token.key];
                                                            const valid =
                                                                isValidCssColor(
                                                                    currentValue,
                                                                );
                                                            const fieldError = (
                                                                form.errors as Record<
                                                                    string,
                                                                    string
                                                                >
                                                            )[
                                                                `tokens.${editingPalette}.${token.key}`
                                                            ];

                                                            return (
                                                                <div
                                                                    key={
                                                                        token.key
                                                                    }
                                                                    className="space-y-1"
                                                                >
                                                                    <Label
                                                                        htmlFor={`token-${editingPalette}-${token.key}`}
                                                                        className="text-xs text-muted-foreground"
                                                                    >
                                                                        {
                                                                            token.label
                                                                        }
                                                                    </Label>
                                                                    <div className="flex items-center gap-2">
                                                                        <label
                                                                            className="relative flex size-8 shrink-0 cursor-pointer items-center justify-center overflow-hidden rounded-md border border-border shadow-xs"
                                                                            style={{
                                                                                backgroundColor:
                                                                                    valid
                                                                                        ? currentValue
                                                                                        : undefined,
                                                                            }}
                                                                            title={`Pick ${token.label}`}
                                                                        >
                                                                            <input
                                                                                type="color"
                                                                                aria-label={`Pick ${editingPalette} ${token.label} color`}
                                                                                value={cssColorToHex(
                                                                                    currentValue,
                                                                                )}
                                                                                onChange={(
                                                                                    e,
                                                                                ) =>
                                                                                    updateColorToken(
                                                                                        editingPalette,
                                                                                        token.key,
                                                                                        mergePickedHexWithAlpha(
                                                                                            e
                                                                                                .target
                                                                                                .value,
                                                                                            currentValue,
                                                                                        ),
                                                                                    )
                                                                                }
                                                                                className="absolute inset-0 cursor-pointer opacity-0"
                                                                            />
                                                                        </label>
                                                                        <Input
                                                                            id={`token-${editingPalette}-${token.key}`}
                                                                            value={
                                                                                currentValue
                                                                            }
                                                                            onChange={(
                                                                                e,
                                                                            ) =>
                                                                                updateColorToken(
                                                                                    editingPalette,
                                                                                    token.key,
                                                                                    e
                                                                                        .target
                                                                                        .value,
                                                                                )
                                                                            }
                                                                            className={cn(
                                                                                'h-8 font-mono text-xs',
                                                                                (!valid ||
                                                                                    fieldError) &&
                                                                                    'border-destructive',
                                                                            )}
                                                                        />
                                                                    </div>
                                                                    {fieldError && (
                                                                        <InputError
                                                                            message={
                                                                                fieldError
                                                                            }
                                                                        />
                                                                    )}
                                                                </div>
                                                            );
                                                        },
                                                    )}
                                                </div>
                                            </div>
                                        ))}
                                    </div>
                                </div>
                            </TabsContent>

                            <TabsContent
                                value="import"
                                className="mt-0 space-y-4"
                            >
                                <div className="space-y-1.5">
                                    <div className="flex items-center justify-between">
                                        <Label htmlFor="theme-import-input">
                                            Paste CSS or JSON
                                        </Label>
                                        <Badge variant="outline">
                                            shadcn / tweakcn compatible
                                        </Badge>
                                    </div>
                                    <p className="text-xs text-muted-foreground">
                                        Paste a <code>:root</code> /{' '}
                                        <code>.dark</code> CSS block (supports
                                        oklch, hsl, bare HSL triples, rgb, and
                                        hex) or a previously exported LaraOwl
                                        JSON theme.
                                    </p>
                                    <textarea
                                        id="theme-import-input"
                                        rows={12}
                                        value={importText}
                                        onChange={(e) => {
                                            setImportText(e.target.value);
                                            setImportFeedback(null);
                                        }}
                                        placeholder={`:root {\n  --background: oklch(1 0 0);\n  --foreground: oklch(0.145 0 0);\n  --primary: oklch(0.55 0.22 264);\n  --radius: 0.75rem;\n}\n\n.dark {\n  --background: oklch(0.145 0.02 264);\n  --foreground: oklch(0.985 0 0);\n}`}
                                        className="w-full rounded-lg border border-input bg-background p-3 font-mono text-xs text-foreground placeholder:text-muted-foreground focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                                    />
                                </div>

                                {importFeedback && (
                                    <div
                                        className={cn(
                                            'rounded-lg border px-3 py-2 text-xs',
                                            importFeedback.type === 'error'
                                                ? 'border-destructive/40 bg-destructive/10 text-destructive'
                                                : 'border-emerald-500/40 bg-emerald-500/10 text-emerald-600 dark:text-emerald-400',
                                        )}
                                    >
                                        {importFeedback.message}
                                    </div>
                                )}

                                <Button
                                    type="button"
                                    onClick={handleImport}
                                    className="gap-1.5"
                                >
                                    <Upload className="size-3.5" />
                                    Parse & apply to editor
                                </Button>
                            </TabsContent>

                            <TabsContent
                                value="export"
                                className="mt-0 space-y-4"
                            >
                                <div className="flex flex-wrap items-center justify-between gap-2">
                                    <div className="inline-flex gap-1 rounded-lg border border-border bg-muted p-1">
                                        <button
                                            type="button"
                                            aria-pressed={
                                                exportFormat === 'css'
                                            }
                                            onClick={() =>
                                                setExportFormat('css')
                                            }
                                            className={cn(
                                                'rounded-md px-3 py-1 text-xs font-medium transition-colors',
                                                exportFormat === 'css'
                                                    ? 'bg-card text-foreground shadow-xs'
                                                    : 'text-muted-foreground hover:text-foreground',
                                            )}
                                        >
                                            CSS (shadcn / Tailwind v4)
                                        </button>
                                        <button
                                            type="button"
                                            aria-pressed={
                                                exportFormat === 'json'
                                            }
                                            onClick={() =>
                                                setExportFormat('json')
                                            }
                                            className={cn(
                                                'rounded-md px-3 py-1 text-xs font-medium transition-colors',
                                                exportFormat === 'json'
                                                    ? 'bg-card text-foreground shadow-xs'
                                                    : 'text-muted-foreground hover:text-foreground',
                                            )}
                                        >
                                            JSON (LaraOwl)
                                        </button>
                                    </div>

                                    <div className="flex items-center gap-2">
                                        <Button
                                            type="button"
                                            variant="outline"
                                            size="sm"
                                            onClick={() => copy(exportContent)}
                                            className="gap-1.5"
                                        >
                                            {isCopied ? (
                                                <Check className="size-3.5" />
                                            ) : (
                                                <Copy className="size-3.5" />
                                            )}
                                            {isCopied ? 'Copied' : 'Copy'}
                                        </Button>
                                        <Button
                                            type="button"
                                            variant="outline"
                                            size="sm"
                                            onClick={handleDownloadExport}
                                            className="gap-1.5"
                                        >
                                            <Download className="size-3.5" />
                                            Download
                                        </Button>
                                    </div>
                                </div>

                                <pre className="max-h-96 overflow-auto rounded-lg border border-border bg-muted/30 p-4 font-mono text-xs text-foreground">
                                    <code>{exportContent}</code>
                                </pre>
                            </TabsContent>
                        </div>
                    </Tabs>

                    <DialogFooter className="flex-row items-center justify-between border-t border-border bg-muted/20 px-6 py-3.5 sm:justify-between">
                        {mode === 'create' ? (
                            <label className="flex cursor-pointer items-center gap-2 text-xs text-muted-foreground">
                                <Checkbox
                                    checked={form.data.apply}
                                    onCheckedChange={(checked) =>
                                        form.setData('apply', Boolean(checked))
                                    }
                                />
                                Apply this theme immediately
                            </label>
                        ) : (
                            <span />
                        )}

                        <div className="flex items-center gap-2">
                            <Button
                                type="button"
                                variant="ghost"
                                onClick={() => onOpenChange(false)}
                            >
                                {mode === 'export' ? 'Close' : 'Cancel'}
                            </Button>
                            {mode !== 'export' && (
                                <Button
                                    type="submit"
                                    disabled={form.processing}
                                >
                                    {form.processing
                                        ? 'Saving...'
                                        : mode === 'edit'
                                          ? 'Save changes'
                                          : 'Create theme'}
                                </Button>
                            )}
                        </div>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
