<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\ProcessIngestedRecords;
use App\Models\Project;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class IngestController extends Controller
{
    /**
     * Handle incoming data from monitored projects.
     */
    public function __invoke(Request $request): JsonResponse
    {
        /** @var Project $project */
        $project = $request->attributes->get('project');

        $input = $request->all();
        $data = array_key_exists('records', $input) ? $input['records'] : $input;

        if (! is_array($data)) {
            return response()->json(['message' => 'Invalid payload structure.'], 422);
        }

        // Support both single record and collection of records
        $records = isset($data[0]) ? $data : [$data];

        // Auto-update project URL if not set
        if (! $project->url && isset($input['app_url'])) {
            $project->update(['url' => $input['app_url']]);
        }

        ProcessIngestedRecords::dispatch($project, $records);

        return response()->json(['message' => 'Data ingested successfully.'], 200);
    }
}
