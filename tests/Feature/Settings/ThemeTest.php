<?php

use App\Models\InstanceSetting;
use App\Models\Theme;
use App\Models\User;
use App\Services\ThemeService;

beforeEach(function () {
    InstanceSetting::flushCache();
});

function validThemeTokens(array $overrides = []): array
{
    $base = config('themes.presets.default.tokens');

    return array_replace_recursive($base, $overrides);
}

test('guests are redirected from all theme management endpoints', function () {
    $theme = Theme::factory()->shared()->create();

    $this->get(route('appearance.edit'))->assertRedirect('/login');
    $this->patch(route('appearance.update'), ['appearance' => 'light'])->assertRedirect('/login');
    $this->post(route('themes.store'), ['name' => 'Guest Theme'])->assertRedirect('/login');
    $this->patch(route('themes.update', $theme), ['name' => 'Guest Edit'])->assertRedirect('/login');
    $this->delete(route('themes.destroy', $theme))->assertRedirect('/login');
});

test('user can create a custom theme and apply it immediately', function () {
    $user = User::factory()->create();

    $tokens = validThemeTokens([
        'radius' => '0.5rem',
        'font' => 'mono',
        'light' => ['primary' => '#2563eb'],
        'dark' => ['primary' => 'oklch(0.72 0.18 250)'],
    ]);

    $this->actingAs($user)
        ->post(route('themes.store'), [
            'name' => 'Acme Custom',
            'description' => 'Matched to our brand guidelines.',
            'is_shared' => true,
            'apply' => true,
            'tokens' => $tokens,
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    $theme = Theme::query()->where('slug', 'acme-custom')->first();

    expect($theme)->not->toBeNull()
        ->and($theme->user_id)->toBe($user->id)
        ->and($theme->is_shared)->toBeTrue()
        ->and($theme->tokens['radius'])->toBe('0.5rem')
        ->and($theme->tokens['font'])->toBe('mono')
        ->and($theme->tokens['light']['primary'])->toBe('#2563eb')
        ->and($user->refresh()->theme)->toBe('acme-custom');
});

test('custom theme slugs never collide with built-in presets or existing themes and handle non-latin names', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->post(route('themes.store'), [
            'name' => 'Default',
            'apply' => false,
            'tokens' => validThemeTokens(),
        ])
        ->assertSessionHasNoErrors();

    $this->actingAs($user)
        ->post(route('themes.store'), [
            'name' => 'Default',
            'apply' => false,
            'tokens' => validThemeTokens(),
        ])
        ->assertSessionHasNoErrors();

    $this->actingAs($user)
        ->post(route('themes.store'), [
            'name' => '日本語テーマ',
            'apply' => false,
            'tokens' => validThemeTokens(),
        ])
        ->assertSessionHasNoErrors();

    $slugs = Theme::query()->where('user_id', $user->id)->orderBy('id')->pluck('slug')->all();

    expect($slugs)->toBe(['default-2', 'default-3', 'custom-theme']);
});

test('user can update their own custom theme without changing its slug', function () {
    $user = User::factory()->create();
    $theme = Theme::factory()->for($user)->create(['name' => 'Initial', 'slug' => 'initial']);

    $this->actingAs($user)
        ->patch(route('themes.update', $theme), [
            'name' => 'Updated Name',
            'description' => 'Refined palette',
            'is_shared' => true,
            'tokens' => validThemeTokens(['radius' => '1rem']),
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    $theme->refresh();

    expect($theme->name)->toBe('Updated Name')
        ->and($theme->slug)->toBe('initial')
        ->and($theme->description)->toBe('Refined palette')
        ->and($theme->is_shared)->toBeTrue()
        ->and($theme->tokens['radius'])->toBe('1rem');
});

test('unsharing a custom theme clears other users dangling theme selections', function () {
    $owner = User::factory()->create();
    $other = User::factory()->create();
    $theme = Theme::factory()->for($owner)->shared()->create();

    $owner->forceFill(['theme' => $theme->slug])->save();
    $other->forceFill(['theme' => $theme->slug])->save();

    $this->actingAs($owner)
        ->patch(route('themes.update', $theme), [
            'name' => $theme->name,
            'is_shared' => false,
            'tokens' => validThemeTokens(),
        ])
        ->assertSessionHasNoErrors();

    expect($owner->refresh()->theme)->toBe($theme->slug)
        ->and($other->refresh()->theme)->toBeNull();
});

test('private themes return 404 to other users and operators, while shared themes return 403 to non-operators', function () {
    $operator = User::factory()->create();
    $owner = User::factory()->create();
    $other = User::factory()->create();

    $privateTheme = Theme::factory()->for($owner)->create(['is_shared' => false]);
    $sharedTheme = Theme::factory()->for($owner)->shared()->create();

    // Private theme: 404 to prevent slug probing (both other users and operator)
    $this->actingAs($other)
        ->patch(route('themes.update', $privateTheme), ['name' => 'Probe', 'tokens' => validThemeTokens()])
        ->assertNotFound();
    $this->actingAs($other)
        ->delete(route('themes.destroy', $privateTheme))
        ->assertNotFound();
    $this->actingAs($operator)
        ->delete(route('themes.destroy', $privateTheme))
        ->assertNotFound();

    // Shared theme: 403 to another non-operator member
    $this->actingAs($other)
        ->patch(route('themes.update', $sharedTheme), ['name' => 'Hijacked', 'tokens' => validThemeTokens()])
        ->assertForbidden();
    $this->actingAs($other)
        ->delete(route('themes.destroy', $sharedTheme))
        ->assertForbidden();

    // Operator CAN edit another user's shared theme
    $this->actingAs($operator)
        ->patch(route('themes.update', $sharedTheme), ['name' => 'Operator Tuned', 'is_shared' => true, 'tokens' => validThemeTokens()])
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    expect($sharedTheme->refresh()->name)->toBe('Operator Tuned');
});

test('non-operator cannot edit or delete a member-owned theme while it is the active instance default', function () {
    $operator = User::factory()->create();
    $member = User::factory()->create();
    $memberTheme = Theme::factory()->for($member)->shared()->create();

    $this->actingAs($operator)
        ->patch(route('appearance.instance-default.update'), [
            'theme' => $memberTheme->slug,
            'appearance' => 'dark',
        ])
        ->assertSessionHasNoErrors();

    $this->actingAs($member)
        ->patch(route('themes.update', $memberTheme), [
            'name' => 'Vandalized',
            'is_shared' => true,
            'tokens' => validThemeTokens(),
        ])
        ->assertForbidden();

    $this->actingAs($member)
        ->delete(route('themes.destroy', $memberTheme))
        ->assertForbidden();

    // Operator cannot unshare the active instance default either
    $this->actingAs($operator)
        ->patch(route('themes.update', $memberTheme), [
            'name' => $memberTheme->name,
            'is_shared' => false,
            'tokens' => validThemeTokens(),
        ])
        ->assertSessionHasErrors('is_shared');

    expect($memberTheme->fresh())->not->toBeNull();
});

test('deleting a custom theme resets active users and clears instance default back to env fallback', function () {
    config(['themes.default' => 'minimal-mono']);

    $operator = User::factory()->create();
    $member = User::factory()->create();
    $theme = Theme::factory()->for($operator)->shared()->create();

    $operator->forceFill(['theme' => $theme->slug])->save();
    $member->forceFill(['theme' => $theme->slug])->save();
    InstanceSetting::setValue('default_theme', $theme->slug);

    $this->actingAs($operator)
        ->delete(route('themes.destroy', $theme))
        ->assertRedirect();

    expect($theme->fresh())->toBeNull()
        ->and($operator->refresh()->theme)->toBeNull()
        ->and($member->refresh()->theme)->toBeNull()
        ->and(InstanceSetting::hasValue('default_theme'))->toBeFalse()
        ->and(app(ThemeService::class)->instanceDefaultThemeSlug())->toBe('minimal-mono');
});

test('deleting a user deletes their private custom themes while preserving shared themes', function () {
    $operator = User::factory()->create();
    $member = User::factory()->create();

    $privateTheme = Theme::factory()->for($member)->create(['is_shared' => false]);
    $sharedTheme = Theme::factory()->for($member)->shared()->create();

    $member->delete();

    expect($privateTheme->fresh())->toBeNull()
        ->and($sharedTheme->fresh())->not->toBeNull()
        ->and($sharedTheme->fresh()->user_id)->toBeNull();

    // Operator can still manage orphaned shared themes
    $this->actingAs($operator)
        ->delete(route('themes.destroy', $sharedTheme))
        ->assertRedirect();

    expect($sharedTheme->fresh())->toBeNull();
});

test('user cannot exceed configured custom theme quota', function () {
    config(['themes.max_per_user' => 2]);

    $user = User::factory()->create();
    Theme::factory()->count(2)->for($user)->create();

    $this->actingAs($user)
        ->post(route('themes.store'), [
            'name' => 'Third Theme',
            'tokens' => validThemeTokens(),
        ])
        ->assertSessionHasErrors('name');
});

test('custom theme accepts zero radius variants and normalizes them to 0rem', function (string $zeroRadius) {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->post(route('themes.store'), [
            'name' => 'Square '.$zeroRadius,
            'apply' => false,
            'tokens' => validThemeTokens(['radius' => $zeroRadius]),
        ])
        ->assertSessionHasNoErrors();

    $theme = Theme::query()->latest('id')->first();

    expect($theme->tokens['radius'])->toBe('0rem');
})->with(['0', '0rem', '0px', '0em', '0.0rem']);

test('custom theme rejects unsafe and malformed css color values', function (string $badColor) {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->post(route('themes.store'), [
            'name' => 'Invalid Color',
            'tokens' => validThemeTokens([
                'light' => ['background' => $badColor],
            ]),
        ])
        ->assertSessionHasErrors('tokens.light.background');
})->with([
    'css breakout' => '#fff; } body { display: none; }',
    'url function' => 'url(https://evil.example/track.png)',
    'expression' => 'expression(alert(1))',
    'script tag' => '</style><script>alert(1)</script>',
    'invalid keyword' => 'javascript:alert(1)',
    'malformed oklch numbers' => 'oklch(--- +++ ---)',
]);

test('custom theme rejects invalid radius and unknown font stack', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->post(route('themes.store'), [
            'name' => 'Bad Layout Tokens',
            'tokens' => validThemeTokens([
                'radius' => '10px; color: red',
                'font' => 'comic-sans-evil',
            ]),
        ])
        ->assertSessionHasErrors(['tokens.radius', 'tokens.font']);
});

test('custom theme accepts valid hex, oklch, hsl, and rgb color formats', function (string $validColor) {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->post(route('themes.store'), [
            'name' => 'Valid Color Test',
            'tokens' => validThemeTokens([
                'dark' => ['primary' => $validColor],
            ]),
        ])
        ->assertSessionHasNoErrors();
})->with([
    'hex 6' => '#3b82f6',
    'hex 3' => '#fff',
    'hex 8 alpha' => '#3b82f680',
    'oklch' => 'oklch(0.68 0.20 264)',
    'oklch with alpha' => 'oklch(1 0 0 / 12%)',
    'hsl space syntax' => 'hsl(222.2 84% 4.9%)',
    'rgba' => 'rgba(15, 23, 42, 0.9)',
]);

test('toCss sanitizes malicious tokens written directly to the database', function () {
    $service = app(ThemeService::class);

    $css = $service->toCss([
        'tokens' => [
            'radius' => '0; } </style><script>alert(1)</script>',
            'font' => 'evil-font',
            'light' => [
                'background' => '#fff; } </style><script>alert(1)</script>',
            ],
            'dark' => [
                'background' => 'url(https://evil.example/x)',
            ],
        ],
    ]);

    expect($css)
        ->not->toContain('<script>')
        ->not->toContain('</style>')
        ->not->toContain('url(')
        ->toContain('--radius: 0.875rem;')
        ->toContain('--background: oklch(1 0 0);');
});
