<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Default Theme & Appearance
    |--------------------------------------------------------------------------
    |
    | The baseline theme slug and color mode used for guests and users who have
    | not selected a personal preference. An instance operator can override
    | these defaults from Settings → Appearance without editing .env.
    |
    */

    'default' => env('LARAOWL_THEME', 'default'),

    'default_appearance' => env('LARAOWL_APPEARANCE', 'dark'),

    /*
    |--------------------------------------------------------------------------
    | Custom Theme Quota
    |--------------------------------------------------------------------------
    |
    | Maximum number of custom themes a single user may create.
    |
    */

    'max_per_user' => max(1, (int) env('LARAOWL_MAX_THEMES_PER_USER', 50)),

    /*
    |--------------------------------------------------------------------------
    | Supported Color Tokens
    |--------------------------------------------------------------------------
    |
    | Authoritative list of shadcn / Tailwind CSS v4 color variables supported
    | by LaraOwl themes in both light and dark modes.
    |
    */

    'color_tokens' => [
        'background',
        'foreground',
        'card',
        'card-foreground',
        'popover',
        'popover-foreground',
        'primary',
        'primary-foreground',
        'secondary',
        'secondary-foreground',
        'muted',
        'muted-foreground',
        'accent',
        'accent-foreground',
        'destructive',
        'destructive-foreground',
        'border',
        'input',
        'ring',
        'chart-1',
        'chart-2',
        'chart-3',
        'chart-4',
        'chart-5',
        'sidebar',
        'sidebar-foreground',
        'sidebar-primary',
        'sidebar-primary-foreground',
        'sidebar-accent',
        'sidebar-accent-foreground',
        'sidebar-border',
        'sidebar-ring',
    ],

    /*
    |--------------------------------------------------------------------------
    | Curated Font Stacks
    |--------------------------------------------------------------------------
    |
    | Safe, self-contained font stacks available to built-in and custom themes.
    |
    */

    'fonts' => [
        'nunito-sans' => [
            'label' => 'Nunito Sans',
            'stack' => "'Nunito Sans Variable', 'Instrument Sans', ui-sans-serif, system-ui, sans-serif",
        ],
        'instrument-sans' => [
            'label' => 'Instrument Sans',
            'stack' => "'Instrument Sans', ui-sans-serif, system-ui, sans-serif",
        ],
        'system-ui' => [
            'label' => 'System UI',
            'stack' => "ui-sans-serif, system-ui, -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif",
        ],
        'geometric' => [
            'label' => 'Geometric Sans',
            'stack' => "'Avenir Next', 'Century Gothic', ui-sans-serif, system-ui, sans-serif",
        ],
        'serif' => [
            'label' => 'Editorial Serif',
            'stack' => "ui-serif, Georgia, Cambria, 'Times New Roman', Times, serif",
        ],
        'mono' => [
            'label' => 'Monospace',
            'stack' => "ui-monospace, 'SFMono-Regular', Menlo, Monaco, Consolas, 'Liberation Mono', monospace",
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Built-In Theme Presets
    |--------------------------------------------------------------------------
    |
    | First-party themes shipped with LaraOwl. The "default" preset preserves
    | LaraOwl's original visual design. Contributors can add new presets here.
    |
    */

    'presets' => [
        'default' => [
            'name' => 'LaraOwl Default',
            'description' => 'The classic neutral LaraOwl monitoring palette.',
            'tokens' => [
                'radius' => '0.875rem',
                'font' => 'nunito-sans',
                'light' => [
                    'background' => 'oklch(1 0 0)',
                    'foreground' => 'oklch(0.145 0 0)',
                    'card' => 'oklch(1 0 0)',
                    'card-foreground' => 'oklch(0.145 0 0)',
                    'popover' => 'oklch(1 0 0)',
                    'popover-foreground' => 'oklch(0.145 0 0)',
                    'primary' => 'oklch(0.205 0 0)',
                    'primary-foreground' => 'oklch(0.985 0 0)',
                    'secondary' => 'oklch(0.97 0 0)',
                    'secondary-foreground' => 'oklch(0.205 0 0)',
                    'muted' => 'oklch(0.97 0 0)',
                    'muted-foreground' => 'oklch(0.556 0 0)',
                    'accent' => 'oklch(0.97 0 0)',
                    'accent-foreground' => 'oklch(0.205 0 0)',
                    'destructive' => 'oklch(0.577 0.245 27.325)',
                    'destructive-foreground' => 'oklch(0.985 0 0)',
                    'border' => 'oklch(0.922 0 0)',
                    'input' => 'oklch(0.922 0 0)',
                    'ring' => 'oklch(0.708 0 0)',
                    'chart-1' => 'oklch(0.785 0.115 274.713)',
                    'chart-2' => 'oklch(0.585 0.233 277.117)',
                    'chart-3' => 'oklch(0.511 0.262 276.966)',
                    'chart-4' => 'oklch(0.457 0.24 277.023)',
                    'chart-5' => 'oklch(0.398 0.195 277.366)',
                    'sidebar' => 'oklch(0.985 0 0)',
                    'sidebar-foreground' => 'oklch(0.145 0 0)',
                    'sidebar-primary' => 'oklch(0.205 0 0)',
                    'sidebar-primary-foreground' => 'oklch(0.985 0 0)',
                    'sidebar-accent' => 'oklch(0.97 0 0)',
                    'sidebar-accent-foreground' => 'oklch(0.205 0 0)',
                    'sidebar-border' => 'oklch(0.922 0 0)',
                    'sidebar-ring' => 'oklch(0.708 0 0)',
                ],
                'dark' => [
                    'background' => '#050505',
                    'foreground' => 'oklch(0.985 0 0)',
                    'card' => 'oklch(0.205 0 0)',
                    'card-foreground' => 'oklch(0.985 0 0)',
                    'popover' => 'oklch(0.205 0 0)',
                    'popover-foreground' => 'oklch(0.985 0 0)',
                    'primary' => 'oklch(0.922 0 0)',
                    'primary-foreground' => 'oklch(0.205 0 0)',
                    'secondary' => 'oklch(0.269 0 0)',
                    'secondary-foreground' => 'oklch(0.985 0 0)',
                    'muted' => 'oklch(0.269 0 0)',
                    'muted-foreground' => 'oklch(0.708 0 0)',
                    'accent' => 'oklch(0.269 0 0)',
                    'accent-foreground' => 'oklch(0.985 0 0)',
                    'destructive' => 'oklch(0.704 0.191 22.216)',
                    'destructive-foreground' => 'oklch(0.985 0 0)',
                    'border' => 'oklch(1 0 0 / 10%)',
                    'input' => 'oklch(1 0 0 / 15%)',
                    'ring' => 'oklch(0.556 0 0)',
                    'chart-1' => 'oklch(0.785 0.115 274.713)',
                    'chart-2' => 'oklch(0.585 0.233 277.117)',
                    'chart-3' => 'oklch(0.511 0.262 276.966)',
                    'chart-4' => 'oklch(0.457 0.24 277.023)',
                    'chart-5' => 'oklch(0.398 0.195 277.366)',
                    'sidebar' => 'oklch(0.205 0 0)',
                    'sidebar-foreground' => 'oklch(0.985 0 0)',
                    'sidebar-primary' => 'oklch(0.488 0.243 264.376)',
                    'sidebar-primary-foreground' => 'oklch(0.985 0 0)',
                    'sidebar-accent' => 'oklch(0.269 0 0)',
                    'sidebar-accent-foreground' => 'oklch(0.985 0 0)',
                    'sidebar-border' => 'oklch(1 0 0 / 10%)',
                    'sidebar-ring' => 'oklch(0.556 0 0)',
                ],
            ],
        ],

        'minimal-mono' => [
            'name' => 'Minimal Mono',
            'description' => 'High-contrast monochrome palette with sharp corners and monospace typography.',
            'tokens' => [
                'radius' => '0.125rem',
                'font' => 'mono',
                'light' => [
                    'background' => 'oklch(0.975 0 0)',
                    'foreground' => 'oklch(0.12 0 0)',
                    'card' => 'oklch(1 0 0)',
                    'card-foreground' => 'oklch(0.12 0 0)',
                    'popover' => 'oklch(1 0 0)',
                    'popover-foreground' => 'oklch(0.12 0 0)',
                    'primary' => 'oklch(0.14 0 0)',
                    'primary-foreground' => 'oklch(0.99 0 0)',
                    'secondary' => 'oklch(0.935 0 0)',
                    'secondary-foreground' => 'oklch(0.14 0 0)',
                    'muted' => 'oklch(0.94 0 0)',
                    'muted-foreground' => 'oklch(0.45 0 0)',
                    'accent' => 'oklch(0.92 0 0)',
                    'accent-foreground' => 'oklch(0.12 0 0)',
                    'destructive' => 'oklch(0.55 0.22 25)',
                    'destructive-foreground' => 'oklch(0.99 0 0)',
                    'border' => 'oklch(0.84 0 0)',
                    'input' => 'oklch(0.86 0 0)',
                    'ring' => 'oklch(0.25 0 0)',
                    'chart-1' => 'oklch(0.18 0 0)',
                    'chart-2' => 'oklch(0.34 0 0)',
                    'chart-3' => 'oklch(0.49 0 0)',
                    'chart-4' => 'oklch(0.63 0 0)',
                    'chart-5' => 'oklch(0.75 0 0)',
                    'sidebar' => 'oklch(0.955 0 0)',
                    'sidebar-foreground' => 'oklch(0.14 0 0)',
                    'sidebar-primary' => 'oklch(0.14 0 0)',
                    'sidebar-primary-foreground' => 'oklch(0.99 0 0)',
                    'sidebar-accent' => 'oklch(0.91 0 0)',
                    'sidebar-accent-foreground' => 'oklch(0.12 0 0)',
                    'sidebar-border' => 'oklch(0.84 0 0)',
                    'sidebar-ring' => 'oklch(0.25 0 0)',
                ],
                'dark' => [
                    'background' => 'oklch(0.115 0 0)',
                    'foreground' => 'oklch(0.94 0 0)',
                    'card' => 'oklch(0.155 0 0)',
                    'card-foreground' => 'oklch(0.94 0 0)',
                    'popover' => 'oklch(0.155 0 0)',
                    'popover-foreground' => 'oklch(0.94 0 0)',
                    'primary' => 'oklch(0.95 0 0)',
                    'primary-foreground' => 'oklch(0.115 0 0)',
                    'secondary' => 'oklch(0.21 0 0)',
                    'secondary-foreground' => 'oklch(0.94 0 0)',
                    'muted' => 'oklch(0.20 0 0)',
                    'muted-foreground' => 'oklch(0.66 0 0)',
                    'accent' => 'oklch(0.23 0 0)',
                    'accent-foreground' => 'oklch(0.96 0 0)',
                    'destructive' => 'oklch(0.66 0.20 24)',
                    'destructive-foreground' => 'oklch(0.98 0 0)',
                    'border' => 'oklch(1 0 0 / 14%)',
                    'input' => 'oklch(1 0 0 / 17%)',
                    'ring' => 'oklch(0.75 0 0)',
                    'chart-1' => 'oklch(0.90 0 0)',
                    'chart-2' => 'oklch(0.74 0 0)',
                    'chart-3' => 'oklch(0.58 0 0)',
                    'chart-4' => 'oklch(0.45 0 0)',
                    'chart-5' => 'oklch(0.34 0 0)',
                    'sidebar' => 'oklch(0.135 0 0)',
                    'sidebar-foreground' => 'oklch(0.92 0 0)',
                    'sidebar-primary' => 'oklch(0.95 0 0)',
                    'sidebar-primary-foreground' => 'oklch(0.115 0 0)',
                    'sidebar-accent' => 'oklch(0.21 0 0)',
                    'sidebar-accent-foreground' => 'oklch(0.96 0 0)',
                    'sidebar-border' => 'oklch(1 0 0 / 14%)',
                    'sidebar-ring' => 'oklch(0.75 0 0)',
                ],
            ],
        ],
    ],
];
