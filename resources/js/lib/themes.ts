import type {
    ThemeColorTokenKey,
    ThemeFontOption,
    ThemeTokens,
} from '@/types/theme';

export type TokenFieldDefinition = {
    key: ThemeColorTokenKey;
    label: string;
};

export type TokenGroupDefinition = {
    id: string;
    label: string;
    description: string;
    tokens: TokenFieldDefinition[];
};

export const THEME_TOKEN_GROUPS: TokenGroupDefinition[] = [
    {
        id: 'surfaces',
        label: 'Base & Surfaces',
        description: 'Page canvas, cards, popovers, and primary text colors.',
        tokens: [
            { key: 'background', label: 'Background' },
            { key: 'foreground', label: 'Foreground' },
            { key: 'card', label: 'Card' },
            { key: 'card-foreground', label: 'Card Foreground' },
            { key: 'popover', label: 'Popover' },
            { key: 'popover-foreground', label: 'Popover Foreground' },
        ],
    },
    {
        id: 'brand',
        label: 'Brand & Interactive',
        description:
            'Buttons, highlights, secondary pills, and status actions.',
        tokens: [
            { key: 'primary', label: 'Primary' },
            { key: 'primary-foreground', label: 'Primary Foreground' },
            { key: 'secondary', label: 'Secondary' },
            { key: 'secondary-foreground', label: 'Secondary Foreground' },
            { key: 'accent', label: 'Accent' },
            { key: 'accent-foreground', label: 'Accent Foreground' },
            { key: 'muted', label: 'Muted' },
            { key: 'muted-foreground', label: 'Muted Foreground' },
            { key: 'destructive', label: 'Destructive' },
            { key: 'destructive-foreground', label: 'Destructive Foreground' },
        ],
    },
    {
        id: 'controls',
        label: 'Borders & Focus',
        description: 'Dividers, form inputs, and keyboard focus rings.',
        tokens: [
            { key: 'border', label: 'Border' },
            { key: 'input', label: 'Input' },
            { key: 'ring', label: 'Focus Ring' },
        ],
    },
    {
        id: 'sidebar',
        label: 'Sidebar',
        description: 'Navigation rail surfaces, highlights, and borders.',
        tokens: [
            { key: 'sidebar', label: 'Sidebar Surface' },
            { key: 'sidebar-foreground', label: 'Sidebar Foreground' },
            { key: 'sidebar-primary', label: 'Sidebar Primary' },
            {
                key: 'sidebar-primary-foreground',
                label: 'Sidebar Primary Text',
            },
            { key: 'sidebar-accent', label: 'Sidebar Accent' },
            {
                key: 'sidebar-accent-foreground',
                label: 'Sidebar Accent Text',
            },
            { key: 'sidebar-border', label: 'Sidebar Border' },
            { key: 'sidebar-ring', label: 'Sidebar Ring' },
        ],
    },
    {
        id: 'charts',
        label: 'Charts',
        description: 'Series palette for dashboard metrics and telemetry.',
        tokens: [
            { key: 'chart-1', label: 'Chart 1' },
            { key: 'chart-2', label: 'Chart 2' },
            { key: 'chart-3', label: 'Chart 3' },
            { key: 'chart-4', label: 'Chart 4' },
            { key: 'chart-5', label: 'Chart 5' },
        ],
    },
];

export const ALL_COLOR_TOKEN_KEYS: ThemeColorTokenKey[] =
    THEME_TOKEN_GROUPS.flatMap((group) =>
        group.tokens.map((token) => token.key),
    );

export const RADIUS_PRESETS: { label: string; value: string }[] = [
    { label: 'Sharp', value: '0rem' },
    { label: 'Crisp', value: '0.125rem' },
    { label: 'Subtle', value: '0.375rem' },
    { label: 'Medium', value: '0.625rem' },
    { label: 'Rounded', value: '0.875rem' },
];

const HEX_COLOR_RE =
    /^#(?:[0-9a-fA-F]{3}|[0-9a-fA-F]{4}|[0-9a-fA-F]{6}|[0-9a-fA-F]{8})$/;
const FUNCTION_COLOR_RE =
    /^(?:oklch|oklab|hsl|hsla|rgb|rgba|lab|lch)\(\s*(?:[+-]?(?:\d+\.?\d*|\.\d+)(?:%|deg|rad|turn|grad)?|none)(?:(?:\s*,\s*|\s+)(?:[+-]?(?:\d+\.?\d*|\.\d+)(?:%|deg|rad|turn|grad)?|none)){2}(?:(?:\s*\/\s*|\s*,\s*)(?:[+-]?(?:\d+\.?\d*|\.\d+)%?|none))?\s*\)$/i;
const BARE_HSL_RE =
    /^[+-]?(?:\d+\.?\d*|\.\d+)\s+[+-]?(?:\d+\.?\d*|\.\d+)%\s+[+-]?(?:\d+\.?\d*|\.\d+)%(?:\s*\/\s*[+-]?(?:\d+\.?\d*|\.\d+)%?)?$/;
const RADIUS_RE =
    /^(?:0(?:\.0+)?(?:rem|px|em)?|(?:0?\.\d+|[1-9]\d*(?:\.\d+)?)(?:rem|px|em))$/;
const ZERO_RADIUS_RE = /^0(?:\.0+)?(?:rem|px|em)?$/;

const STYLE_ELEMENT_ID = 'laraowl-theme';
const DEFAULT_FONT_STACK =
    "'Nunito Sans Variable', 'Instrument Sans', ui-sans-serif, system-ui, sans-serif";

export function cloneThemeTokens(tokens: ThemeTokens): ThemeTokens {
    return {
        radius: tokens.radius,
        font: tokens.font,
        light: { ...tokens.light },
        dark: { ...tokens.dark },
    };
}

export function isValidCssColor(value: string): boolean {
    const trimmed = value.trim();

    if (!trimmed || trimmed.length > 64) {
        return false;
    }

    return HEX_COLOR_RE.test(trimmed) || FUNCTION_COLOR_RE.test(trimmed);
}

export function isValidRadius(value: string): boolean {
    const trimmed = value.trim();

    return (
        trimmed.length > 0 && trimmed.length <= 16 && RADIUS_RE.test(trimmed)
    );
}

export function normalizeRadius(value: string): string {
    const trimmed = value.trim();

    if (ZERO_RADIUS_RE.test(trimmed)) {
        return '0rem';
    }

    return trimmed;
}

function normalizeImportedColor(rawValue: string): string | null {
    const trimmed = rawValue.trim();

    if (isValidCssColor(trimmed)) {
        return trimmed;
    }

    // Support shadcn v3 bare HSL triples like "222.2 84% 4.9%"
    if (BARE_HSL_RE.test(trimmed)) {
        const wrapped = `hsl(${trimmed})`;

        return isValidCssColor(wrapped) ? wrapped : null;
    }

    return null;
}

export function resolveFontStack(
    fontKey: string,
    fontsOrStack?: ThemeFontOption[] | string,
): string {
    if (typeof fontsOrStack === 'string' && fontsOrStack.trim()) {
        return fontsOrStack;
    }

    if (Array.isArray(fontsOrStack)) {
        return (
            fontsOrStack.find((font) => font.key === fontKey)?.stack ??
            fontsOrStack[0]?.stack ??
            DEFAULT_FONT_STACK
        );
    }

    return DEFAULT_FONT_STACK;
}

export function buildThemeCss(
    tokens: ThemeTokens,
    fontsOrStack?: ThemeFontOption[] | string,
    pretty = false,
): string {
    const fontStack = resolveFontStack(tokens.font, fontsOrStack);
    const radius = isValidRadius(tokens.radius)
        ? normalizeRadius(tokens.radius)
        : tokens.radius;

    const sep = pretty ? '\n    ' : '';
    const rootLines = [
        `--radius: ${radius};`,
        `--theme-font-sans: ${fontStack};`,
        ...ALL_COLOR_TOKEN_KEYS.map((key) => `--${key}: ${tokens.light[key]};`),
    ];

    const darkLines = ALL_COLOR_TOKEN_KEYS.map(
        (key) => `--${key}: ${tokens.dark[key]};`,
    );

    if (pretty) {
        return `:root {\n    ${rootLines.join(sep)}\n}\n\n.dark {\n    ${darkLines.join(sep)}\n}\n`;
    }

    return `:root[data-theme]{${rootLines.join('')}}:root[data-theme].dark{${darkLines.join('')}}`;
}

export function applyThemeToDocument(
    tokens: ThemeTokens,
    fontsOrStack?: ThemeFontOption[] | string,
    slug?: string,
): void {
    if (typeof document === 'undefined') {
        return;
    }

    const css = buildThemeCss(tokens, fontsOrStack, false);
    let styleEl = document.getElementById(
        STYLE_ELEMENT_ID,
    ) as HTMLStyleElement | null;

    if (!styleEl) {
        styleEl = document.createElement('style');
        styleEl.id = STYLE_ELEMENT_ID;
        document.head.appendChild(styleEl);
    }

    if (styleEl.textContent !== css) {
        styleEl.textContent = css;
    }

    if (slug && document.documentElement.dataset.theme !== slug) {
        document.documentElement.dataset.theme = slug;
    } else if (!document.documentElement.dataset.theme) {
        document.documentElement.dataset.theme = 'preview';
    }
}

export function themeToJson(theme: {
    name: string;
    description?: string | null;
    tokens: ThemeTokens;
}): string {
    return JSON.stringify(
        {
            name: theme.name,
            description: theme.description ?? '',
            tokens: theme.tokens,
        },
        null,
        2,
    );
}

export type ThemeImportResult = {
    tokens: ThemeTokens;
    name?: string;
    description?: string;
    importedCount: number;
    skippedKeys: string[];
    error?: string;
};

function extractCssVariables(block: string): Record<string, string> {
    const vars: Record<string, string> = {};
    const varRegex = /--([a-z0-9-]+)\s*:\s*([^;{}]+);?/gi;

    let match: RegExpExecArray | null;

    while ((match = varRegex.exec(block)) !== null) {
        vars[match[1].toLowerCase()] = match[2].trim();
    }

    return vars;
}

function matchFontStackToKey(
    rawStack: string,
    fonts: ThemeFontOption[],
): string | null {
    const normalize = (value: string) =>
        value.replace(/['"]/g, '').replace(/\s+/g, ' ').trim().toLowerCase();
    const target = normalize(rawStack);

    for (const font of fonts) {
        if (
            normalize(font.stack) === target ||
            font.key.toLowerCase() === target ||
            font.label.toLowerCase() === target
        ) {
            return font.key;
        }
    }

    return null;
}

function resolveSelectorTargets(selectorList: string): ('light' | 'dark')[] {
    const targets = new Set<'light' | 'dark'>();

    for (const part of selectorList.split(',')) {
        const selector = part.trim();

        if (!selector) {
            continue;
        }

        // Ignore negated dark selectors like :root:not(.dark) when checking for dark
        const withoutNot = selector.replace(/:not\([^)]*\)/gi, '');

        if (/\.dark\b/.test(withoutNot)) {
            targets.add('dark');
        } else if (/:root\b|^html\b/.test(withoutNot)) {
            targets.add('light');
        }
    }

    return Array.from(targets);
}

export function parseImportedTheme(
    input: string,
    baseTokens: ThemeTokens,
    fonts: ThemeFontOption[],
): ThemeImportResult {
    const trimmed = input.trim();
    const nextTokens = cloneThemeTokens(baseTokens);
    const skippedKeys: string[] = [];
    let importedCount = 0;

    if (!trimmed) {
        return {
            tokens: nextTokens,
            importedCount: 0,
            skippedKeys,
            error: 'Paste shadcn/tweakcn CSS or a LaraOwl JSON theme first.',
        };
    }

    const tokenKeySet = new Set<string>(ALL_COLOR_TOKEN_KEYS);
    const fontKeySet = new Set(fonts.map((font) => font.key));

    // Try JSON first
    if (trimmed.startsWith('{')) {
        try {
            const parsed = JSON.parse(trimmed) as Record<string, unknown>;
            const tokenSource =
                (parsed.tokens as Record<string, unknown> | undefined) ??
                parsed;

            if (
                typeof tokenSource.radius === 'string' &&
                isValidRadius(tokenSource.radius)
            ) {
                nextTokens.radius = normalizeRadius(tokenSource.radius);
                importedCount++;
            } else if (tokenSource.radius !== undefined) {
                skippedKeys.push('radius');
            }

            if (
                typeof tokenSource.font === 'string' &&
                fontKeySet.has(tokenSource.font)
            ) {
                nextTokens.font = tokenSource.font;
                importedCount++;
            } else if (tokenSource.font !== undefined) {
                skippedKeys.push('font');
            }

            for (const mode of ['light', 'dark'] as const) {
                const palette = tokenSource[mode];

                if (palette && typeof palette === 'object') {
                    for (const [key, raw] of Object.entries(
                        palette as Record<string, unknown>,
                    )) {
                        if (!tokenKeySet.has(key)) {
                            skippedKeys.push(`${mode}.${key}`);
                            continue;
                        }

                        if (typeof raw === 'string') {
                            const normalized = normalizeImportedColor(raw);

                            if (normalized) {
                                nextTokens[mode][key as ThemeColorTokenKey] =
                                    normalized;
                                importedCount++;
                                continue;
                            }
                        }

                        skippedKeys.push(`${mode}.${key}`);
                    }
                }
            }

            if (importedCount === 0) {
                return {
                    tokens: nextTokens,
                    importedCount: 0,
                    skippedKeys,
                    error: 'No valid theme tokens were found in the JSON payload.',
                };
            }

            return {
                tokens: nextTokens,
                name:
                    typeof parsed.name === 'string' && parsed.name.trim()
                        ? parsed.name.trim()
                        : undefined,
                description:
                    typeof parsed.description === 'string'
                        ? parsed.description.trim()
                        : undefined,
                importedCount,
                skippedKeys,
            };
        } catch {
            return {
                tokens: nextTokens,
                importedCount: 0,
                skippedKeys,
                error: 'Invalid JSON syntax. Please check braces and quotes.',
            };
        }
    }

    // Parse CSS blocks (:root { ... } and .dark { ... })
    const cleanedCss = trimmed.replace(/\/\*[\s\S]*?\*\//g, '');
    const blockRegex = /([^{}]+)\{([^{}]+)\}/g;

    let foundBlocks = false;
    let blockMatch: RegExpExecArray | null;

    const applyVars = (
        vars: Record<string, string>,
        modes: ('light' | 'dark')[],
    ) => {
        for (const [key, rawValue] of Object.entries(vars)) {
            if (key === 'radius') {
                if (isValidRadius(rawValue)) {
                    nextTokens.radius = normalizeRadius(rawValue);
                    importedCount++;
                } else {
                    skippedKeys.push('--radius');
                }

                continue;
            }

            if (key === 'theme-font-sans' || key === 'font-sans') {
                const matchedFont = matchFontStackToKey(rawValue, fonts);

                if (matchedFont) {
                    nextTokens.font = matchedFont;
                    importedCount++;
                } else {
                    skippedKeys.push(`--${key}`);
                }

                continue;
            }

            if (!tokenKeySet.has(key)) {
                skippedKeys.push(`--${key}`);
                continue;
            }

            const normalized = normalizeImportedColor(rawValue);

            if (normalized) {
                for (const mode of modes) {
                    nextTokens[mode][key as ThemeColorTokenKey] = normalized;
                    importedCount++;
                }
            } else {
                skippedKeys.push(`--${key}`);
            }
        }
    };

    while ((blockMatch = blockRegex.exec(cleanedCss)) !== null) {
        const targets = resolveSelectorTargets(blockMatch[1]);

        if (targets.length === 0) {
            continue;
        }

        foundBlocks = true;
        applyVars(extractCssVariables(blockMatch[2]), targets);
    }

    // Fallback: raw variable declarations without :root wrapper
    if (!foundBlocks) {
        applyVars(extractCssVariables(cleanedCss), ['light']);
    }

    if (importedCount === 0) {
        return {
            tokens: nextTokens,
            importedCount: 0,
            skippedKeys,
            error: 'No supported CSS variables found. Paste a :root / .dark block from shadcn or tweakcn.',
        };
    }

    return {
        tokens: nextTokens,
        importedCount,
        skippedKeys,
    };
}

let colorCanvasCtx: CanvasRenderingContext2D | null = null;

function resolveRgbaComponents(
    color: string,
): [number, number, number, number] {
    if (typeof document === 'undefined') {
        return [128, 128, 128, 255];
    }

    try {
        if (!colorCanvasCtx) {
            const canvas = document.createElement('canvas');
            canvas.width = 1;
            canvas.height = 1;
            colorCanvasCtx = canvas.getContext('2d', {
                willReadFrequently: true,
            });
        }

        if (!colorCanvasCtx) {
            return [128, 128, 128, 255];
        }

        colorCanvasCtx.clearRect(0, 0, 1, 1);
        colorCanvasCtx.fillStyle = color.trim();
        colorCanvasCtx.fillRect(0, 0, 1, 1);

        const [r, g, b, a] = colorCanvasCtx.getImageData(0, 0, 1, 1).data;

        return [r, g, b, a];
    } catch {
        return [128, 128, 128, 255];
    }
}

/**
 * Resolve any CSS color string (including oklch/hsl/rgb) into a #rrggbb hex
 * value for the native HTML color picker input.
 */
export function cssColorToHex(color: string): string {
    const trimmed = color.trim();

    if (/^#[0-9a-fA-F]{6}$/.test(trimmed)) {
        return trimmed.toLowerCase();
    }

    if (/^#[0-9a-fA-F]{3}$/.test(trimmed)) {
        const [, r, g, b] = trimmed;

        return `#${r}${r}${g}${g}${b}${b}`.toLowerCase();
    }

    const [r, g, b] = resolveRgbaComponents(trimmed);

    return '#' + [r, g, b].map((v) => v.toString(16).padStart(2, '0')).join('');
}

/**
 * Apply a picked #rrggbb hex color while preserving any existing alpha channel
 * from the previous color value (e.g. translucent borders like `oklch(1 0 0 / 14%)`).
 */
export function mergePickedHexWithAlpha(
    pickedHex: string,
    previousColor: string,
): string {
    const trimmed = previousColor.trim();
    const hasAlpha =
        trimmed.includes('/') ||
        /^#(?:[0-9a-fA-F]{4}|[0-9a-fA-F]{8})$/.test(trimmed) ||
        /^(?:rgba|hsla)\(/i.test(trimmed);

    if (!hasAlpha) {
        return pickedHex;
    }

    const [, , , alphaByte] = resolveRgbaComponents(trimmed);

    if (alphaByte >= 255) {
        return pickedHex;
    }

    const alphaHex = alphaByte.toString(16).padStart(2, '0');

    return `${pickedHex.toLowerCase()}${alphaHex}`;
}
