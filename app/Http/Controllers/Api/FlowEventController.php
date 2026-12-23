<?php

namespace App\Http\Controllers\Api;

use App\Services\FlowLedger;
use App\Services\TelemetryStore;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class FlowEventController
{
    public function __invoke(Request $request, FlowLedger $ledger): JsonResponse
    {
        $project = $request->attributes->get('project');
        if (! $request->isJson()) {
            return response()->json(['message' => 'Expected JSON.'], 415);
        }
        if (strlen($request->getContent()) > 16384) {
            return response()->json(['message' => 'Flow event too large.'], 413);
        }
        $health = $request->is('api/flows/health');
        $key = 'flow:'.($health ? 'health' : 'events').':'.$project->id;
        if (! RateLimiter::attempt($key, $health ? 120 : config('laraowl.flow_per_minute'), fn () => true, 60)) {
            return response()->json(['message' => 'Flow intake busy.'], 429, ['Retry-After' => max(1, RateLimiter::availableIn($key))]);
        }

        $id = ['required', 'string', 'regex:/^[A-Za-z0-9._:-]{1,96}$/D'];
        $data = validator($request->json()->all(), [
            'environment' => ['required', 'string', 'regex:/^[a-z0-9._-]{1,64}$/D'],
            'service' => ['required', 'string', 'regex:/^[a-z0-9._-]{1,80}$/D'],
            'occurred_ms' => ['required', 'integer', 'min:'.(FlowLedger::nowMs() - 2592000000), 'max:'.(FlowLedger::nowMs() + 60000)],
        ] + ($health ? ['healthy' => 'required|boolean'] : [
            'definition' => 'required|in:fulfilment', 'version' => ['required', 'integer', Rule::in([FlowLedger::VERSION])],
            'run_id' => $id, 'event_id' => $id, 'step' => ['required', Rule::in([...array_keys(FlowLedger::STEPS), 'failed'])],
            'attempt' => 'sometimes|integer|min:1|max:100000', 'trace_id' => 'nullable|string|max:36', 'release' => 'nullable|string|regex:/^[A-Za-z0-9._:-]{1,128}$/D',
        ]))->validate();
        if ($health) {
            $ledger->health($project, $data);

            return response()->json(['received' => true]);
        }
        if (isset($data['trace_id']) && ! TelemetryStore::hex($data['trace_id'])) {
            throw ValidationException::withMessages(['trace_id' => 'Invalid trace ID.']);
        }
        $data['version'] = (int) $data['version'];
        $ledger->record($project, $data);

        return response()->json(['received' => true]);
    }
}
