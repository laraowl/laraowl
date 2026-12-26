<?php

use App\Models\InstanceSetting;
use App\Models\Theme;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    InstanceSetting::flushCache();
});

test('appearance settings page displays built-in and visible custom themes', function () {
    $operator = User::factory()->create();
    $otherUser = User::factory()->create();

    $ownTheme = Theme::factory()->for($operator)->create(['name' => 'My Private Theme']);
    $sharedTheme = Theme::factory()->for($otherUser)->shared()->create(['name' => 'Shared Team Theme']);
    Theme::factory()->for($otherUser)->create(['name' => 'Other Private Theme']);

    $this->actingAs($operator)
        ->get(route('appearance.edit'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('settings/appearance')
            ->where('canManageInstanceDefault', true)
            ->where('theme.active.slug', 'default')
            ->where('theme.appearance', 'dark')
            ->has('fonts', count(config('themes.fonts')))
            ->has('envDefault')
            ->has('themes', count(config('themes.presets')) + 2)
            ->where('themes', function ($themes) use ($ownTheme, $sharedTheme): bool {
                $slugs = collect($themes)->pluck('slug')->all();

                return in_array('default', $slugs, true)
                    && in_array('minimal-mono', $slugs, true)
                    && in_array($ownTheme->slug, $slugs, true)
                    && in_array($sharedTheme->slug, $slugs, true);
            }),
        );
});

test('non-operator does not receive envDefault on appearance settings page', function () {
    User::factory()->create(); // operator
    $member = User::factory()->create();

    $this->actingAs($member)
        ->get(route('appearance.edit'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('canManageInstanceDefault', false)
            ->where('envDefault', null),
        );
});

test('user can update their appearance mode and selected theme', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->from(route('appearance.edit'))
        ->patch(route('appearance.update'), [
            'appearance' => 'light',
            'theme' => 'minimal-mono',
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('appearance.edit'));

    $user->refresh();

    expect($user->appearance)->toBe('light')
        ->and($user->theme)->toBe('minimal-mono');
});

test('user can reset theme and appearance back to instance default', function () {
    $user = User::factory()->create([
        'theme' => 'minimal-mono',
        'appearance' => 'light',
    ]);

    $this->actingAs($user)
        ->patch(route('appearance.update'), ['theme' => null, 'appearance' => null])
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    $user->refresh();

    expect($user->theme)->toBeNull()
        ->and($user->appearance)->toBeNull();
});

test('user cannot select an invalid appearance or another user private theme', function () {
    $owner = User::factory()->create();
    $otherUser = User::factory()->create();
    $privateTheme = Theme::factory()->for($owner)->create(['is_shared' => false]);

    $this->actingAs($otherUser)
        ->patch(route('appearance.update'), [
            'appearance' => 'ultraviolet',
            'theme' => $privateTheme->slug,
        ])
        ->assertSessionHasErrors(['appearance', 'theme']);
});

test('server-rendered html includes inline theme tokens and appearance attributes', function () {
    $user = User::factory()->create([
        'theme' => 'minimal-mono',
        'appearance' => 'light',
    ]);

    $response = $this->actingAs($user)->get(route('appearance.edit'));

    $response->assertOk()
        ->assertSee('data-theme="minimal-mono"', false)
        ->assertSee('data-appearance="light"', false)
        ->assertSee('<style id="laraowl-theme">:root[data-theme]{', false)
        ->assertSee('--radius: 0.125rem;', false);
});

test('guest sign-in page uses instance default and validates appearance cookie', function () {
    config([
        'themes.default' => 'minimal-mono',
        'themes.default_appearance' => 'dark',
    ]);

    $this->get('/login')
        ->assertOk()
        ->assertSee('data-theme="minimal-mono"', false)
        ->assertSee('data-appearance="dark"', false);

    $this->withUnencryptedCookie('appearance', 'light')
        ->get('/login')
        ->assertOk()
        ->assertSee('data-appearance="light"', false);

    $this->withUnencryptedCookie('appearance', 'invalid-mode')
        ->get('/login')
        ->assertOk()
        ->assertSee('data-appearance="dark"', false);
});

test('authenticated user appearance preference takes precedence over appearance cookie', function () {
    $user = User::factory()->create(['appearance' => 'dark']);

    $this->actingAs($user)
        ->withUnencryptedCookie('appearance', 'light')
        ->get(route('appearance.edit'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('theme.appearance', 'dark'),
        );
});

test('instance operator can set and reset instance default theme', function () {
    config([
        'themes.default' => 'minimal-mono',
        'themes.default_appearance' => 'light',
    ]);

    $operator = User::factory()->create();
    $member = User::factory()->create();
    $customTheme = Theme::factory()->for($operator)->create([
        'name' => 'Acme Brand',
        'is_shared' => false,
    ]);

    $this->actingAs($operator)
        ->patch(route('appearance.instance-default.update'), [
            'theme' => $customTheme->slug,
            'appearance' => 'system',
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    expect($customTheme->refresh()->is_shared)->toBeTrue()
        ->and(InstanceSetting::getValue('default_theme'))->toBe($customTheme->slug)
        ->and(InstanceSetting::getValue('default_appearance'))->toBe('system');

    $this->actingAs($member)
        ->get(route('appearance.edit'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('theme.active.slug', $customTheme->slug)
            ->where('theme.appearance', 'system')
            ->where('theme.followingInstanceDefault', true),
        );

    // Operator resets back to environment defaults
    $this->actingAs($operator)
        ->delete(route('appearance.instance-default.reset'))
        ->assertRedirect();

    expect(InstanceSetting::hasValue('default_theme'))->toBeFalse()
        ->and(InstanceSetting::hasValue('default_appearance'))->toBeFalse();

    $this->actingAs($member)
        ->get(route('appearance.edit'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('theme.active.slug', 'minimal-mono')
            ->where('theme.appearance', 'light'),
        );
});

test('non-operator cannot update or reset instance default theme', function () {
    User::factory()->create(); // operator
    $member = User::factory()->create();

    $this->actingAs($member)
        ->patch(route('appearance.instance-default.update'), [
            'theme' => 'minimal-mono',
            'appearance' => 'light',
        ])
        ->assertForbidden();

    $this->actingAs($member)
        ->delete(route('appearance.instance-default.reset'))
        ->assertForbidden();
});

test('config default theme applies when no instance setting or user preference is set and falls back when invalid', function () {
    config([
        'themes.default' => 'minimal-mono',
        'themes.default_appearance' => 'light',
    ]);

    $user = User::factory()->create();

    $this->actingAs($user)
        ->get(route('appearance.edit'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('theme.active.slug', 'minimal-mono')
            ->where('theme.appearance', 'light'),
        );

    config(['themes.default' => 'does-not-exist']);

    $this->actingAs($user)
        ->get(route('appearance.edit'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('theme.active.slug', 'default'),
        );
});

test('unset instance settings do not cause write amplification on database cache store', function () {
    config(['cache.default' => 'database']);
    Cache::store('database')->clear();

    // Warm once so the empty settings array is cached
    InstanceSetting::allCached();

    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    $this->get('/login')->assertOk();

    $writes = array_filter(
        $queries,
        fn (string $sql): bool => preg_match('/^\s*(insert|update|delete|replace)\b/i', $sql) === 1,
    );

    expect($writes)->toBeEmpty()
        ->and(count($queries))->toBeLessThanOrEqual(4);
});

test('instance settings fall back to database when cache store throws', function () {
    InstanceSetting::query()->create([
        'key' => 'default_theme',
        'value' => 'minimal-mono',
    ]);

    Cache::shouldReceive('get')->once()->andThrow(new RuntimeException('Cache unavailable'));

    expect(InstanceSetting::getValue('default_theme', 'default'))->toBe('minimal-mono');
});

test('all built-in presets define every configured color token', function () {
    $expectedTokens = config('themes.color_tokens');

    foreach (config('themes.presets') as $slug => $preset) {
        expect(array_keys($preset['tokens']['light']))->toEqualCanonicalizing($expectedTokens, "Light tokens mismatch for {$slug}")
            ->and(array_keys($preset['tokens']['dark']))->toEqualCanonicalizing($expectedTokens, "Dark tokens mismatch for {$slug}");
    }
});
