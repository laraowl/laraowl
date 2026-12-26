<?php

namespace App\Services;

use App\Models\InstanceSetting;
use App\Models\Theme;
use App\Models\User;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class ThemeService
{
    public const INSTANCE_THEME_KEY = 'default_theme';

    public const INSTANCE_APPEARANCE_KEY = 'default_appearance';

    /** @var list<string> */
    public const APPEARANCES = ['light', 'dark', 'system'];

    /**
     * Hex color pattern (#rgb, #rgba, #rrggbb, #rrggbbaa).
     */
    private const HEX_COLOR_PATTERN = '/^#(?:[0-9a-fA-F]{3}|[0-9a-fA-F]{4}|[0-9a-fA-F]{6}|[0-9a-fA-F]{8})$/';

    /**
     * Modern CSS color function pattern with strict numeric components.
     */
    private const FUNCTION_COLOR_PATTERN = '/^(?:oklch|oklab|hsl|hsla|rgb|rgba|lab|lch)\(\s*(?:[+-]?(?:\d+\.?\d*|\.\d+)(?:%|deg|rad|turn|grad)?|none)(?:(?:\s*,\s*|\s+)(?:[+-]?(?:\d+\.?\d*|\.\d+)(?:%|deg|rad|turn|grad)?|none)){2}(?:(?:\s*\/\s*|\s*,\s*)(?:[+-]?(?:\d+\.?\d*|\.\d+)%?|none))?\s*\)$/i';

    /**
     * Safe CSS radius length pattern (supports 0, 0rem, 0px, 0em, and positive lengths).
     */
    private const RADIUS_PATTERN = '/^(?:0(?:\.0+)?(?:rem|px|em)?|(?:0?\.\d+|[1-9]\d*(?:\.\d+)?)(?:rem|px|em))$/';

    /**
     * Request-scoped memoization caches.
     */
    private ?string $memoInstanceDefaultSlug = null;

    private ?string $memoInstanceDefaultAppearance = null;

    /** @var array<string, Theme|null> */
    private array $memoCustomThemesBySlug = [];

    /** @var array<string, string> */
    private array $memoResolvedAppearance = [];

    /** @var array<string, array<string, mixed>> */
    private array $memoResolvedTheme = [];

    /**
     * Reset all per-request memoized values.
     */
    public function resetMemo(): void
    {
        $this->memoInstanceDefaultSlug = null;
        $this->memoInstanceDefaultAppearance = null;
        $this->memoCustomThemesBySlug = [];
        $this->memoResolvedAppearance = [];
        $this->memoResolvedTheme = [];
    }

    /**
     * Return all built-in preset themes keyed by slug.
     *
     * @return array<string, array<string, mixed>>
     */
    public function presets(): array
    {
        $presets = config('themes.presets', []);
        $result = [];

        foreach ($presets as $slug => $preset) {
            $result[$slug] = [
                'id' => null,
                'slug' => (string) $slug,
                'name' => (string) ($preset['name'] ?? Str::headline((string) $slug)),
                'description' => $preset['description'] ?? null,
                'is_builtin' => true,
                'is_shared' => true,
                'is_owner' => false,
                'is_instance_default' => false,
                'can_edit' => false,
                'can_delete' => false,
                'updated_at' => null,
                'tokens' => $this->normalizeTokens($preset['tokens'] ?? []),
            ];
        }

        return $result;
    }

    /**
     * Check whether the given slug belongs to a built-in preset.
     */
    public function isBuiltin(string $slug): bool
    {
        return array_key_exists($slug, config('themes.presets', []));
    }

    /**
     * Return all curated font options for the frontend.
     *
     * @return list<array{key: string, label: string, stack: string}>
     */
    public function fontOptions(): array
    {
        $fonts = config('themes.fonts', []);
        $options = [];

        foreach ($fonts as $key => $font) {
            $options[] = [
                'key' => (string) $key,
                'label' => (string) ($font['label'] ?? $key),
                'stack' => (string) ($font['stack'] ?? 'sans-serif'),
            ];
        }

        return $options;
    }

    /**
     * Resolve the CSS font-family stack for a font key.
     */
    public function fontStack(string $fontKey): string
    {
        $fonts = config('themes.fonts', []);

        return (string) ($fonts[$fontKey]['stack'] ?? $fonts['nunito-sans']['stack'] ?? 'sans-serif');
    }

    /**
     * Return the active instance default theme slug.
     */
    public function instanceDefaultThemeSlug(): string
    {
        if ($this->memoInstanceDefaultSlug !== null) {
            return $this->memoInstanceDefaultSlug;
        }

        $configured = InstanceSetting::getValue(
            self::INSTANCE_THEME_KEY,
            (string) config('themes.default', 'default'),
        );

        if (is_string($configured) && $configured !== '') {
            if ($this->isBuiltin($configured)) {
                return $this->memoInstanceDefaultSlug = $configured;
            }

            if ($this->findCustomThemeBySlug($configured) !== null) {
                return $this->memoInstanceDefaultSlug = $configured;
            }
        }

        return $this->memoInstanceDefaultSlug = 'default';
    }

    /**
     * Return the active instance default appearance mode.
     */
    public function instanceDefaultAppearance(): string
    {
        if ($this->memoInstanceDefaultAppearance !== null) {
            return $this->memoInstanceDefaultAppearance;
        }

        $configured = InstanceSetting::getValue(
            self::INSTANCE_APPEARANCE_KEY,
            (string) config('themes.default_appearance', 'dark'),
        );

        if (is_string($configured) && in_array($configured, self::APPEARANCES, true)) {
            return $this->memoInstanceDefaultAppearance = $configured;
        }

        return $this->memoInstanceDefaultAppearance = 'dark';
    }

    /**
     * Determine whether an operator has saved a database override for instance defaults.
     */
    public function hasInstanceDefaultOverride(): bool
    {
        return InstanceSetting::hasValue(self::INSTANCE_THEME_KEY)
            || InstanceSetting::hasValue(self::INSTANCE_APPEARANCE_KEY);
    }

    /**
     * Persist instance-wide default theme and appearance settings transactionally.
     */
    public function setInstanceDefaults(string $themeSlug, string $appearance): void
    {
        DB::transaction(function () use ($themeSlug, $appearance): void {
            if (! $this->isBuiltin($themeSlug)) {
                $customTheme = Theme::query()->where('slug', $themeSlug)->lockForUpdate()->first();

                if ($customTheme !== null && ! $customTheme->is_shared) {
                    $customTheme->update(['is_shared' => true]);
                }
            }

            InstanceSetting::setValue(self::INSTANCE_THEME_KEY, $themeSlug);
            InstanceSetting::setValue(self::INSTANCE_APPEARANCE_KEY, $appearance);
        });

        $this->resetMemo();
    }

    /**
     * Clear operator overrides so the instance reverts to .env / config defaults.
     */
    public function resetInstanceDefaults(): void
    {
        DB::transaction(function (): void {
            InstanceSetting::setValue(self::INSTANCE_THEME_KEY, null);
            InstanceSetting::setValue(self::INSTANCE_APPEARANCE_KEY, null);
        });

        $this->resetMemo();
    }

    /**
     * Resolve the appearance mode for the incoming request.
     */
    public function resolveAppearance(Request $request): string
    {
        $user = $request->user();
        $cookie = $user === null ? (string) $request->cookie('appearance', '') : '';
        $cacheKey = ($user !== null ? "u:{$user->id}:{$user->appearance}" : "g:{$cookie}");

        if (isset($this->memoResolvedAppearance[$cacheKey])) {
            return $this->memoResolvedAppearance[$cacheKey];
        }

        if ($user !== null && is_string($user->appearance) && in_array($user->appearance, self::APPEARANCES, true)) {
            return $this->memoResolvedAppearance[$cacheKey] = $user->appearance;
        }

        if ($user === null && in_array($cookie, self::APPEARANCES, true)) {
            return $this->memoResolvedAppearance[$cacheKey] = $cookie;
        }

        return $this->memoResolvedAppearance[$cacheKey] = $this->instanceDefaultAppearance();
    }

    /**
     * Resolve the active theme definition for the incoming request.
     *
     * @return array<string, mixed>
     */
    public function resolveTheme(Request $request): array
    {
        $user = $request->user();
        $cacheKey = $user !== null ? "u:{$user->id}:{$user->theme}" : 'guest';

        if (isset($this->memoResolvedTheme[$cacheKey])) {
            return $this->memoResolvedTheme[$cacheKey];
        }

        $instanceDefaultSlug = $this->instanceDefaultThemeSlug();

        if ($user !== null && is_string($user->theme) && $user->theme !== '') {
            $resolved = $this->findVisibleBySlug($user->theme, $user, $instanceDefaultSlug);

            if ($resolved !== null) {
                return $this->memoResolvedTheme[$cacheKey] = $resolved;
            }
        }

        $instanceTheme = $this->findVisibleBySlug($instanceDefaultSlug, $user, $instanceDefaultSlug);

        if ($instanceTheme !== null) {
            return $this->memoResolvedTheme[$cacheKey] = $instanceTheme;
        }

        $default = $this->presets()['default'];
        $default['is_instance_default'] = $instanceDefaultSlug === 'default';

        return $this->memoResolvedTheme[$cacheKey] = $default;
    }

    /**
     * Find a built-in or visible custom theme by slug.
     *
     * @return array<string, mixed>|null
     */
    public function findVisibleBySlug(string $slug, ?User $user = null, ?string $instanceDefaultSlug = null): ?array
    {
        $instanceDefaultSlug ??= $this->instanceDefaultThemeSlug();
        $presets = $this->presets();

        if (isset($presets[$slug])) {
            $preset = $presets[$slug];
            $preset['is_instance_default'] = $slug === $instanceDefaultSlug;

            return $preset;
        }

        $theme = $this->findCustomThemeBySlug($slug);

        if ($theme === null) {
            return null;
        }

        $isVisible = $theme->is_shared
            || $slug === $instanceDefaultSlug
            || ($user !== null && $theme->user_id === $user->id);

        if (! $isVisible) {
            return null;
        }

        return $this->formatCustomTheme($theme, $user, $instanceDefaultSlug);
    }

    /**
     * Return all built-in and custom themes visible to the given user.
     *
     * @return list<array<string, mixed>>
     */
    public function availableFor(?User $user): array
    {
        $instanceDefaultSlug = $this->instanceDefaultThemeSlug();
        $themes = [];

        foreach ($this->presets() as $slug => $preset) {
            $preset['is_instance_default'] = $slug === $instanceDefaultSlug;
            $themes[] = $preset;
        }

        try {
            $customThemes = Theme::query()
                ->visibleTo($user, $instanceDefaultSlug)
                ->orderBy('name')
                ->get();
        } catch (QueryException) {
            return $themes;
        }

        foreach ($customThemes as $theme) {
            $this->memoCustomThemesBySlug[$theme->slug] = $theme;
            $themes[] = $this->formatCustomTheme($theme, $user, $instanceDefaultSlug);
        }

        return $themes;
    }

    /**
     * Build the compact Inertia shared payload for the active theme.
     *
     * @return array<string, mixed>
     */
    public function sharedPayload(Request $request): array
    {
        $user = $request->user();
        $activeTheme = $this->resolveTheme($request);
        $appearance = $this->resolveAppearance($request);
        $instanceDefaultTheme = $this->instanceDefaultThemeSlug();
        $instanceDefaultAppearance = $this->instanceDefaultAppearance();

        $followingTheme = $user === null
            || $user->theme === null
            || ($activeTheme['slug'] === $instanceDefaultTheme && $user->theme !== $activeTheme['slug']);
        $followingAppearance = $user === null || $user->appearance === null;

        return [
            'active' => [
                'slug' => $activeTheme['slug'],
                'name' => $activeTheme['name'],
                'is_builtin' => $activeTheme['is_builtin'],
                'fontStack' => $this->fontStack($activeTheme['tokens']['font']),
                'tokens' => $activeTheme['tokens'],
            ],
            'appearance' => $appearance,
            'followingInstanceDefault' => $followingTheme && $followingAppearance,
            'instanceDefault' => [
                'theme' => $instanceDefaultTheme,
                'appearance' => $instanceDefaultAppearance,
            ],
        ];
    }

    /**
     * Normalize and sanitize a theme token structure against the default preset.
     *
     * @param  array<string, mixed>  $tokens
     * @return array{radius: string, font: string, light: array<string, string>, dark: array<string, string>}
     */
    public function normalizeTokens(array $tokens): array
    {
        $defaults = config('themes.presets.default.tokens');
        $colorTokenNames = config('themes.color_tokens', []);

        $radius = $tokens['radius'] ?? $defaults['radius'];
        $normalizedRadius = self::isValidRadius($radius)
            ? self::normalizeRadius((string) $radius)
            : self::normalizeRadius((string) $defaults['radius']);

        $font = $tokens['font'] ?? $defaults['font'];
        $normalizedFont = self::isValidFont($font) ? (string) $font : (string) $defaults['font'];

        $normalizedLight = [];
        $normalizedDark = [];

        foreach ($colorTokenNames as $tokenName) {
            $lightValue = $tokens['light'][$tokenName] ?? null;
            $darkValue = $tokens['dark'][$tokenName] ?? null;

            $normalizedLight[$tokenName] = self::isValidColor($lightValue)
                ? trim((string) $lightValue)
                : (string) $defaults['light'][$tokenName];

            $normalizedDark[$tokenName] = self::isValidColor($darkValue)
                ? trim((string) $darkValue)
                : (string) $defaults['dark'][$tokenName];
        }

        return [
            'radius' => $normalizedRadius,
            'font' => $normalizedFont,
            'light' => $normalizedLight,
            'dark' => $normalizedDark,
        ];
    }

    /**
     * Render a strictly validated CSS block for inline <style> hydration.
     *
     * @param  array<string, mixed>  $theme
     */
    public function toCss(array $theme): string
    {
        $tokens = $this->normalizeTokens($theme['tokens'] ?? []);
        $fontStack = $this->fontStack($tokens['font']);

        $rootDeclarations = [
            "--radius: {$tokens['radius']};",
            "--theme-font-sans: {$fontStack};",
        ];

        foreach ($tokens['light'] as $name => $value) {
            $rootDeclarations[] = "--{$name}: {$value};";
        }

        $darkDeclarations = [];

        foreach ($tokens['dark'] as $name => $value) {
            $darkDeclarations[] = "--{$name}: {$value};";
        }

        return ':root[data-theme]{'
            .implode('', $rootDeclarations)
            .'}:root[data-theme].dark{'
            .implode('', $darkDeclarations)
            .'}';
    }

    /**
     * Generate a unique custom theme slug that does not collide with presets or DB records.
     */
    public function generateUniqueSlug(string $name, ?int $ignoreId = null): string
    {
        $base = Str::slug($name);

        if ($base === '') {
            $base = 'custom-theme';
        }

        $base = Str::limit($base, 85, '');
        $candidate = $base;
        $suffix = 2;

        while (
            $this->isBuiltin($candidate) ||
            Theme::query()
                ->where('slug', $candidate)
                ->when($ignoreId !== null, fn ($query) => $query->where('id', '!=', $ignoreId))
                ->exists()
        ) {
            $candidate = "{$base}-{$suffix}";
            $suffix++;
        }

        return $candidate;
    }

    /**
     * Clean up user and instance references when a custom theme is deleted.
     */
    public function handleThemeDeleted(Theme $theme): void
    {
        User::query()
            ->where('theme', $theme->slug)
            ->update(['theme' => null]);

        if (InstanceSetting::getValue(self::INSTANCE_THEME_KEY) === $theme->slug) {
            InstanceSetting::setValue(self::INSTANCE_THEME_KEY, null);
        }

        $this->resetMemo();
    }

    /**
     * Clear other users' theme selections when a shared theme is made private.
     */
    public function handleThemeUnshared(Theme $theme): void
    {
        User::query()
            ->where('theme', $theme->slug)
            ->when($theme->user_id !== null, fn ($query) => $query->where('id', '!=', $theme->user_id))
            ->update(['theme' => null]);

        $this->resetMemo();
    }

    /**
     * Validation rules for custom theme tokens.
     *
     * @return array<string, mixed>
     */
    public static function tokenValidationRules(): array
    {
        $fontKeys = array_keys(config('themes.fonts', []));
        $colorTokens = config('themes.color_tokens', []);

        $rules = [
            'tokens' => ['required', 'array'],
            'tokens.radius' => [
                'required',
                'string',
                'max:16',
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (! self::isValidRadius($value)) {
                        $fail('The radius must be a valid CSS length (e.g. 0rem, 0.5rem, 12px).');
                    }
                },
            ],
            'tokens.font' => ['required', 'string', Rule::in($fontKeys)],
            'tokens.light' => ['required', 'array'],
            'tokens.dark' => ['required', 'array'],
        ];

        $colorValidator = function (string $attribute, mixed $value, Closure $fail): void {
            if (! self::isValidColor($value)) {
                $fail("The {$attribute} value must be a valid CSS color (hex, oklch, hsl, or rgb).");
            }
        };

        foreach ($colorTokens as $token) {
            $rules["tokens.light.{$token}"] = ['required', 'string', 'max:64', $colorValidator];
            $rules["tokens.dark.{$token}"] = ['required', 'string', 'max:64', $colorValidator];
        }

        return $rules;
    }

    /**
     * Validate a CSS color value against strict allowlisted formats.
     */
    public static function isValidColor(mixed $value): bool
    {
        if (! is_string($value)) {
            return false;
        }

        $trimmed = trim($value);

        if ($trimmed === '' || strlen($trimmed) > 64) {
            return false;
        }

        return preg_match(self::HEX_COLOR_PATTERN, $trimmed) === 1
            || preg_match(self::FUNCTION_COLOR_PATTERN, $trimmed) === 1;
    }

    /**
     * Validate a CSS border-radius value.
     */
    public static function isValidRadius(mixed $value): bool
    {
        if (! is_string($value)) {
            return false;
        }

        $trimmed = trim($value);

        if ($trimmed === '' || strlen($trimmed) > 16) {
            return false;
        }

        return preg_match(self::RADIUS_PATTERN, $trimmed) === 1;
    }

    /**
     * Normalize zero border-radius values to `0rem` so CSS `calc()` stays valid.
     */
    public static function normalizeRadius(string $value): string
    {
        $trimmed = trim($value);

        if (preg_match('/^0(?:\.0+)?(?:rem|px|em)?$/', $trimmed) === 1) {
            return '0rem';
        }

        return $trimmed;
    }

    /**
     * Validate a font stack key.
     */
    public static function isValidFont(mixed $value): bool
    {
        return is_string($value) && array_key_exists($value, config('themes.fonts', []));
    }

    /**
     * Format a custom Eloquent theme into the standard serialized structure.
     *
     * @return array<string, mixed>
     */
    protected function formatCustomTheme(Theme $theme, ?User $user, ?string $instanceDefaultSlug = null): array
    {
        $instanceDefaultSlug ??= $this->instanceDefaultThemeSlug();
        $isOwner = $user !== null && $theme->user_id === $user->id;

        return [
            'id' => $theme->id,
            'slug' => $theme->slug,
            'name' => $theme->name,
            'description' => $theme->description,
            'is_builtin' => false,
            'is_shared' => $theme->is_shared,
            'is_owner' => $isOwner,
            'is_instance_default' => $theme->slug === $instanceDefaultSlug,
            'can_edit' => $user !== null && $user->can('update', $theme),
            'can_delete' => $user !== null && $user->can('delete', $theme),
            'updated_at' => $theme->updated_at?->toISOString(),
            'tokens' => $this->normalizeTokens($theme->tokens ?? []),
        ];
    }

    /**
     * Look up a custom theme by slug safely with per-request memoization.
     */
    protected function findCustomThemeBySlug(string $slug): ?Theme
    {
        if (array_key_exists($slug, $this->memoCustomThemesBySlug)) {
            return $this->memoCustomThemesBySlug[$slug];
        }

        try {
            $theme = Theme::query()->where('slug', $slug)->first();
        } catch (QueryException) {
            return null;
        }

        return $this->memoCustomThemesBySlug[$slug] = $theme;
    }
}
