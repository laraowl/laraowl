<?php

namespace App\Http\Controllers\Projects;

use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Models\Team;
use App\Services\IngestKeys;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class IngestKeyController extends Controller
{
    public function store(Request $request, Team $current_team, Project $project): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'expires_in_days' => ['nullable', 'integer', 'min:1', 'max:365'],
        ]);

        return response()->json(IngestKeys::issue($project, $data['name'], $data['expires_in_days'] ?? null), 201)
            ->header('Cache-Control', 'no-store, private');
    }

    public function destroy(Team $current_team, Project $project, string $key): Response
    {
        IngestKeys::revoke($project, $key);

        return response()->noContent();
    }
}
