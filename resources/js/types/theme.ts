export type Appearance = 'light' | 'dark' | 'system';
export type ResolvedAppearance = 'light' | 'dark';

export type ThemeColorTokenKey =
    | 'background'
    | 'foreground'
    | 'card'
    | 'card-foreground'
    | 'popover'
    | 'popover-foreground'
    | 'primary'
    | 'primary-foreground'
    | 'secondary'
    | 'secondary-foreground'
    | 'muted'
    | 'muted-foreground'
    | 'accent'
    | 'accent-foreground'
    | 'destructive'
    | 'destructive-foreground'
    | 'border'
    | 'input'
    | 'ring'
    | 'chart-1'
    | 'chart-2'
    | 'chart-3'
    | 'chart-4'
    | 'chart-5'
    | 'sidebar'
    | 'sidebar-foreground'
    | 'sidebar-primary'
    | 'sidebar-primary-foreground'
    | 'sidebar-accent'
    | 'sidebar-accent-foreground'
    | 'sidebar-border'
    | 'sidebar-ring';

export type ThemeColorTokens = Record<ThemeColorTokenKey, string>;

export type ThemeTokens = {
    radius: string;
    font: string;
    light: ThemeColorTokens;
    dark: ThemeColorTokens;
};

export type ThemeFontOption = {
    key: string;
    label: string;
    stack: string;
};

export type ThemeDefinition = {
    id: number | null;
    slug: string;
    name: string;
    description: string | null;
    is_builtin: boolean;
    is_shared: boolean;
    is_owner: boolean;
    is_instance_default: boolean;
    can_edit: boolean;
    can_delete: boolean;
    updated_at: string | null;
    tokens: ThemeTokens;
};

export type SharedThemeData = {
    active: {
        slug: string;
        name: string;
        is_builtin: boolean;
        fontStack: string;
        tokens: ThemeTokens;
    };
    appearance: Appearance;
    followingInstanceDefault: boolean;
    instanceDefault: {
        theme: string;
        appearance: Appearance;
    };
};
