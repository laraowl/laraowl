<?php

use App\Enums\TeamRole;
use App\Models\Project;
use App\Models\User;
use App\Support\CloudPromotion;
use Inertia\Testing\AssertableInertia as Assert;

test('only Community managers see the offer on the selected team', function (TeamRole $role) {
    $owner = User::factory()->create();
    $team = $owner->currentTeam;
    $project = Project::factory()->create(['team_id' => $team->id]);
    $user = $owner;
    if ($role !== TeamRole::Owner) {
        $user = User::factory()->create();
        $team->members()->attach($user, ['role' => $role->value]);
    }

    $this->actingAs($user);
    $settings = $role === TeamRole::Member ? 'settings?tab=alerts&section=preferences' : 'settings';
    foreach (['dashboard', 'storage', $settings] as $path) {
        $this->get("/$team->slug/$project->slug/$path")->assertOk()->assertInertia(function (Assert $page) use ($role, $path) {
            $page->where('currentTeam.role', $role->value);
            if ($role === TeamRole::Member) {
                $page->missing('currentTeam.cloudPromotion');
            } elseif ($path === 'storage') {
                $page->where('currentTeam.cloudPromotion', fn ($value) => in_array($value, ['available', 'low-space'], true));
            } else {
                $page->where('currentTeam.cloudPromotion', 'available');
            }
        });
    }
})->with(TeamRole::cases());

test('Cloud suppresses the offer for owners', function (bool $publicGateway) {
    config(['cloud.public_gateway' => $publicGateway]);
    $owner = User::factory()->create();
    $team = $owner->currentTeam;
    $project = Project::factory()->create(['team_id' => $team->id]);
    $this->actingAs($owner);
    foreach (['dashboard', 'storage', 'settings'] as $path) {
        $this->get("/$team->slug/$project->slug/$path")->assertOk()
            ->assertInertia(fn (Assert $page) => $page->missing('currentTeam.cloudPromotion'));
    }
})->with([
    'hosted' => true,
    'private Cloud' => false,
]);

test('storage suggestions require a valid volume with at most 15 percent free', function () {
    expect(CloudPromotion::lowSpace(1000, 151))->toBeFalse()
        ->and(CloudPromotion::lowSpace(1000, 150))->toBeTrue()
        ->and(CloudPromotion::lowSpace(1000, 0))->toBeTrue()
        ->and(CloudPromotion::lowSpace(0, 0))->toBeFalse()
        ->and(CloudPromotion::lowSpace(false, 0))->toBeFalse()
        ->and(CloudPromotion::lowSpace(1000, false))->toBeFalse()
        ->and(CloudPromotion::lowSpace(1000, -1))->toBeFalse();
});
