<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Services\DeliveryInbox;
use App\Support\NativeBatch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class IngestController extends Controller
{
    /**
     * Handle incoming data from monitored projects.
     */
    public function __invoke(Request $request): JsonResponse
    {
        /** @var Project $project */
        $project = $request->attributes->get('project');

        $input = $request->isJson() ? $request->json()->all() : $request->request->all();
        $depth = max(2, min(48, (int) config('laraowl.intake.max_depth')));
        if (json_encode($input, 0, $depth) === false || $request->allFiles()) {
            return response()->json(['message' => 'Invalid ingest structure.'], 422);
        }
        $items = $input['records'] ?? $input;
        if (is_array($items) && array_is_list($items) && count($items) > max(1, (int) config('laraowl.intake.max_records'))) {
            return response()->json(['message' => 'Too many records.'], 413);
        }
        $batchId = $request->header('X-Laraowl-Batch-Id');
        if ($batchId !== null && ! Str::isUuid($batchId)) {
            return response()->json(['message' => 'Invalid batch ID.'], 422);
        }

        try {
            $records = NativeBatch::records($input);
        } catch (ValidationException $e) {
            return response()->json(['message' => 'Invalid records.', 'errors' => $e->errors()], 422);
        }

        // Only an administrator may configure an uptime destination.
        app(DeliveryInbox::class)->accept($project, $records, $batchId);

        return response()->json(['message' => 'Data ingested successfully.'], 200);
    }
}
