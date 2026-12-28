<?php

use App\Models\Project;
use App\Services\IngestService;
use App\Services\RecordService;

test('user stats resolve real email from user detail records', function () {
    $project = Project::factory()->create();

    // Ingested, because the users list now ranks over the rollup's user buckets.
    app(IngestService::class)->ingest($project, [
        [
            't' => 'user',
            'id' => 123,
            'name' => 'Ada Lovelace',
            'username' => 'ada@example.com',
        ],
        [
            't' => 'request',
            '_group' => 'request-user-123',
            'user' => 123,
            'status_code' => 200,
            'duration' => 25,
        ],
    ]);

    $stats = app(RecordService::class)->getUserStats($project, '24h');
    $user = $stats['users']->items()[0];

    expect($user->user_name)->toBe('Ada Lovelace')
        ->and($user->user_email)->toBe('ada@example.com')
        ->and((string) $user->user_id)->toBe('123');
});

test('dashboard active users resolve real email from user detail records', function () {
    $project = Project::factory()->create();

    // Ingested rather than inserted, because the top-users panel now ranks over
    // the rollup's user buckets instead of grouping raw JSON.
    app(IngestService::class)->ingest($project, [
        [
            't' => 'user',
            'id' => 456,
            'name' => 'Grace Hopper',
            'username' => 'grace@example.com',
        ],
        [
            't' => 'request',
            '_group' => 'request-user-456',
            'user' => 456,
            'status_code' => 200,
            'duration' => 25,
        ],
    ]);

    $stats = app(RecordService::class)->getDashboardStats($project, '24h');
    $user = $stats['active_users']->first();

    expect($user->user_identifier)->toBe('Grace Hopper')
        ->and($user->user_email)->toBe('grace@example.com')
        ->and((string) $user->user_id)->toBe('456');
});

test('user history resolves real email from user detail records', function () {
    $project = Project::factory()->create();

    // Populate both the indexed user key and the hourly lookup used by history.
    app(IngestService::class)->ingest($project, [
        ['t' => 'user', 'id' => 789, 'name' => 'Katherine Johnson', 'username' => 'katherine@example.com'],
        ['t' => 'request', 'user' => 789, 'status_code' => 200, 'duration' => 25],
    ]);

    $history = app(RecordService::class)->getUserHistory($project, md5('789'), '24h');

    expect($history['user_name'])->toBe('Katherine Johnson')
        ->and($history['user_email'])->toBe('katherine@example.com')
        ->and((string) $history['user_id'])->toBe('789');
});

test('profile lookup breaks timestamp ties by id within the current project', function () {
    $this->freezeTime();
    $project = Project::factory()->create();
    app(IngestService::class)->ingest($project, [
        ['t' => 'request', 'user' => 9, 'status_code' => 200],
        ['t' => 'user', 'id' => 9, 'name' => 'Old'],
        ['t' => 'user', 'id' => '9', 'name' => 'Current'],
    ]);
    app(IngestService::class)->ingest(Project::factory()->create(), [
        ['t' => 'user', 'id' => 9, 'name' => 'Other'],
    ]);

    expect(app(RecordService::class)->getUserStats($project, '24h')['users']->items()[0]->user_name)->toBe('Current');
});

test('user profiles respect the latest SDK fields and keep the supplied identifier', function () {
    $project = Project::factory()->create();
    $service = app(RecordService::class);
    $ingest = app(IngestService::class);
    $ingest->ingest($project, [
        ['t' => 'user', 'id' => 'account-42', 'name' => 'Ada', 'email' => 'ada@example.test'],
        ['t' => 'request', 'user' => 'account-42', 'status_code' => 200],
    ]);
    $profile = fn () => $service->getUserStats($project, '24h')['users']->items()[0];
    expect($profile()->user_email)->toBe('ada@example.test')
        ->and($profile()->user_name)->toBe('Ada')
        ->and($profile()->user_id)->toBe('account-42');

    $ingest->ingest($project, [['t' => 'user', 'id' => 'account-42']]);
    expect($profile()->user_name)->toBe('account-42')
        ->and($profile()->user_email)->toBe('');
});
