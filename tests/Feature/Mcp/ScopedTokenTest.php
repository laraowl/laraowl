<?php

use App\Mcp\Servers\LaraowlServer;
use App\Mcp\Tools\CommentOnIssue;
use App\Mcp\Tools\GetIssue;
use App\Mcp\Tools\UpdateIssueStatus;
use App\Models\Project;
use App\Models\User;

test('read-only MCP tokens read sanitized issue details but cannot update or comment', function () {
    $user = User::factory()->create();
    $project = Project::factory()->for($user->currentTeam)->create();
    $issue = $project->issues()->create(['hash' => 'sample', 'type' => 'exception', 'title' => 'Example', 'message' => 'password=PRIVATE_SENTINEL', 'status' => 'open']);
    $user->withAccessToken($user->createToken('Inspector', ['mcp:read'])->accessToken);
    LaraowlServer::actingAs($user)->tool(GetIssue::class, ['issue' => $issue->id])->assertOk()->assertSee('Example')->assertDontSee('PRIVATE_SENTINEL');
    LaraowlServer::actingAs($user)->tool(UpdateIssueStatus::class, ['issue' => $issue->id, 'status' => 'resolved'])->assertHasErrors();
    LaraowlServer::actingAs($user)->tool(CommentOnIssue::class, ['issue' => $issue->id, 'body' => 'Update'])->assertHasErrors();
    expect($issue->fresh()->status)->toBe('open')->and($issue->activities()->count())->toBe(0);
    $user->withAccessToken($user->createToken('Responder', ['mcp:read', 'mcp:triage'])->accessToken);
    LaraowlServer::actingAs($user)->tool(UpdateIssueStatus::class, ['issue' => $issue->id, 'status' => 'resolved'])->assertOk();
    expect($issue->fresh()->status)->toBe('resolved');
});

test('a token without MCP access cannot initialize the server', function () {
    $user = User::factory()->create();
    $this->withToken($user->createToken('Other', ['other'])->plainTextToken)
        ->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])->assertForbidden();
});

test('web and command line can issue scoped credentials', function () {
    $user = User::factory()->create();
    $this->actingAs($user)->post('/settings/mcp-tokens', ['name' => 'readonly', 'access' => 'read'])->assertRedirect();
    $plain = session('mcpToken');
    $this->assertNotNull($plain);
    $this->get('/settings/profile')->assertDontSee($plain);
    $this->artisan('laraowl:mcp-token', ['user' => $user->email, '--name' => 'cli', '--read-only' => true])->assertExitCode(0);
    foreach ($user->tokens as $token) {
        expect($token->abilities)->toBe(['mcp:read']);
    }
});

test('a freshly issued MCP token is shown only on the first visit to its settings', function () {
    $user = User::factory()->create();
    $this->actingAs($user)->post('/settings/mcp-tokens', ['name' => 'editor', 'access' => 'triage'])->assertRedirect();
    $plain = session('mcpToken');
    $this->assertNotNull($plain);
    $this->get('/settings/mcp-tokens')->assertOk()->assertSee($plain);
    $this->get('/settings/mcp-tokens')->assertOk()->assertDontSee($plain);
    expect($user->tokens()->sole()->abilities)->toBe(['mcp:read', 'mcp:triage']);
});
