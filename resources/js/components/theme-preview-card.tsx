import {
    Check,
    Copy,
    Download,
    Globe,
    Pencil,
    Sparkles,
    Trash2,
} from 'lucide-react';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { cn } from '@/lib/utils';
import type {
    ResolvedAppearance,
    ThemeDefinition,
    ThemeFontOption,
} from '@/types/theme';

type ThemePreviewCardProps = {
    theme: ThemeDefinition;
    fonts: ThemeFontOption[];
    previewMode: ResolvedAppearance;
    isActive: boolean;
    isInstanceDefault: boolean;
    disabled?: boolean;
    onSelect: (theme: ThemeDefinition) => void;
    onDuplicate: (theme: ThemeDefinition) => void;
    onExport: (theme: ThemeDefinition) => void;
    onEdit?: (theme: ThemeDefinition) => void;
    onDelete?: (theme: ThemeDefinition) => void;
};

export function ThemePreviewCard({
    theme,
    fonts,
    previewMode,
    isActive,
    isInstanceDefault,
    disabled = false,
    onSelect,
    onDuplicate,
    onExport,
    onEdit,
    onDelete,
}: ThemePreviewCardProps) {
    const palette = theme.tokens[previewMode];
    const fontStack =
        fonts.find((font) => font.key === theme.tokens.font)?.stack ??
        fonts[0]?.stack;

    const previewRadius = `min(${theme.tokens.radius}, 12px)`;

    return (
        <div
            className={cn(
                'group relative flex flex-col overflow-hidden rounded-xl border bg-card transition-all',
                isActive
                    ? 'border-primary ring-2 ring-primary/25'
                    : 'border-border hover:border-foreground/25',
            )}
        >
            <button
                type="button"
                disabled={disabled}
                aria-pressed={isActive}
                aria-label={`Select ${theme.name} theme`}
                onClick={() => onSelect(theme)}
                className="flex flex-1 flex-col text-left outline-none focus-visible:ring-2 focus-visible:ring-ring"
            >
                {/* Live miniature dashboard preview (phrasing elements only inside button) */}
                <span
                    aria-hidden="true"
                    className="relative block h-28 w-full overflow-hidden border-b border-border p-2.5"
                    style={{
                        backgroundColor: palette.background,
                        color: palette.foreground,
                        fontFamily: fontStack,
                    }}
                >
                    <span className="flex h-full gap-2">
                        {/* Mini sidebar */}
                        <span
                            className="flex w-11 shrink-0 flex-col justify-between border p-1.5"
                            style={{
                                backgroundColor: palette.sidebar,
                                borderColor: palette['sidebar-border'],
                                borderRadius: previewRadius,
                            }}
                        >
                            <span className="block space-y-1">
                                <span
                                    className="block h-2.5 w-full rounded-xs"
                                    style={{
                                        backgroundColor:
                                            palette['sidebar-primary'],
                                    }}
                                />
                                <span
                                    className="block h-1.5 w-4/5 rounded-xs"
                                    style={{
                                        backgroundColor:
                                            palette['sidebar-accent'],
                                    }}
                                />
                                <span
                                    className="block h-1.5 w-3/5 rounded-xs opacity-60"
                                    style={{
                                        backgroundColor:
                                            palette['sidebar-foreground'],
                                    }}
                                />
                            </span>
                            <span
                                className="block h-2 w-2 rounded-full opacity-70"
                                style={{
                                    backgroundColor:
                                        palette['sidebar-foreground'],
                                }}
                            />
                        </span>

                        {/* Mini canvas & metric cards */}
                        <span className="flex min-w-0 flex-1 flex-col gap-1.5">
                            <span
                                className="flex items-center justify-between border px-2 py-1.5"
                                style={{
                                    backgroundColor: palette.card,
                                    borderColor: palette.border,
                                    borderRadius: previewRadius,
                                }}
                            >
                                <span className="block space-y-1">
                                    <span
                                        className="block h-2 w-16 rounded-xs"
                                        style={{
                                            backgroundColor:
                                                palette['card-foreground'],
                                        }}
                                    />
                                    <span
                                        className="block h-1.5 w-10 rounded-xs opacity-70"
                                        style={{
                                            backgroundColor:
                                                palette['muted-foreground'],
                                        }}
                                    />
                                </span>
                                <span
                                    className="px-1.5 py-0.5 text-[9px] font-semibold"
                                    style={{
                                        backgroundColor: palette.primary,
                                        color: palette['primary-foreground'],
                                        borderRadius: previewRadius,
                                    }}
                                >
                                    Aa
                                </span>
                            </span>

                            <span
                                className="flex flex-1 items-end justify-between gap-1 border px-2 py-1.5"
                                style={{
                                    backgroundColor: palette.card,
                                    borderColor: palette.border,
                                    borderRadius: previewRadius,
                                }}
                            >
                                {(
                                    [
                                        'chart-1',
                                        'chart-2',
                                        'chart-3',
                                        'chart-4',
                                        'chart-5',
                                    ] as const
                                ).map((chartKey, idx) => (
                                    <span
                                        key={chartKey}
                                        className="block flex-1 rounded-xs"
                                        style={{
                                            backgroundColor: palette[chartKey],
                                            height: `${[45, 80, 62, 95, 55][idx]}%`,
                                        }}
                                    />
                                ))}
                            </span>
                        </span>
                    </span>
                </span>

                {/* Metadata */}
                <span className="flex flex-1 flex-col gap-1.5 p-3">
                    <span className="flex items-start justify-between gap-2">
                        <span className="flex min-w-0 items-center gap-1.5">
                            {isActive && (
                                <span
                                    aria-label="Active theme"
                                    className="flex size-4 shrink-0 items-center justify-center rounded-full bg-primary text-primary-foreground"
                                >
                                    <Check className="size-2.5" />
                                </span>
                            )}
                            <span className="truncate text-sm font-semibold text-foreground">
                                {theme.name}
                            </span>
                        </span>
                        <span className="flex shrink-0 items-center gap-1">
                            {isInstanceDefault && (
                                <Badge
                                    variant="secondary"
                                    className="px-1.5 py-0 text-[10px]"
                                >
                                    <Sparkles className="mr-0.5 size-2.5" />
                                    Default
                                </Badge>
                            )}
                            {!theme.is_builtin && theme.is_shared && (
                                <Badge
                                    variant="outline"
                                    className="px-1.5 py-0 text-[10px]"
                                >
                                    <Globe className="mr-0.5 size-2.5" />
                                    Shared
                                </Badge>
                            )}
                        </span>
                    </span>
                    {theme.description && (
                        <span className="line-clamp-2 text-xs text-muted-foreground">
                            {theme.description}
                        </span>
                    )}
                </span>
            </button>

            {/* Footer actions */}
            <div className="flex items-center justify-between border-t border-border/70 bg-muted/25 px-2.5 py-1.5">
                <span className="text-[11px] text-muted-foreground">
                    {theme.is_builtin ? 'Built-in' : 'Custom'}
                </span>
                <div className="flex items-center gap-0.5">
                    <Button
                        type="button"
                        variant="ghost"
                        size="sm"
                        className="h-7 px-2 text-xs text-muted-foreground hover:text-foreground"
                        title="Duplicate and customize"
                        aria-label={`Duplicate ${theme.name}`}
                        onClick={() => onDuplicate(theme)}
                    >
                        <Copy className="size-3.5" />
                    </Button>
                    <Button
                        type="button"
                        variant="ghost"
                        size="sm"
                        className="h-7 px-2 text-xs text-muted-foreground hover:text-foreground"
                        title="Export CSS or JSON"
                        aria-label={`Export ${theme.name}`}
                        onClick={() => onExport(theme)}
                    >
                        <Download className="size-3.5" />
                    </Button>
                    {theme.can_edit && onEdit && (
                        <Button
                            type="button"
                            variant="ghost"
                            size="sm"
                            className="h-7 px-2 text-xs text-muted-foreground hover:text-foreground"
                            title="Edit theme"
                            aria-label={`Edit ${theme.name}`}
                            onClick={() => onEdit(theme)}
                        >
                            <Pencil className="size-3.5" />
                        </Button>
                    )}
                    {theme.can_delete && onDelete && (
                        <Button
                            type="button"
                            variant="ghost"
                            size="sm"
                            className="h-7 px-2 text-xs text-muted-foreground hover:text-destructive"
                            title="Delete theme"
                            aria-label={`Delete ${theme.name}`}
                            onClick={() => onDelete(theme)}
                        >
                            <Trash2 className="size-3.5" />
                        </Button>
                    )}
                </div>
            </div>
        </div>
    );
}
