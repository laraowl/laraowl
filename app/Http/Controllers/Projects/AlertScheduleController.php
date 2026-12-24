<?php

namespace App\Http\Controllers\Projects;

use App\Models\AlertSchedule;
use App\Models\Project;
use App\Models\Team;
use App\Services\AlertCenter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class AlertScheduleController
{
    public function schedule(Request $request, Team $current_team, Project $project)
    {
        $data = $request->validate([
            'maintenance' => 'sometimes|integer|in:0,15,60,240,1440',
            'quiet_from' => 'nullable|required_with:quiet_to|date_format:H:i|different:quiet_to',
            'quiet_to' => 'nullable|required_with:quiet_from|date_format:H:i',
            'timezone' => 'required_without:maintenance|timezone|max:64',
        ]);
        if (isset($data['maintenance'])) {
            $changes = ['maintenance_until' => $data['maintenance'] ? now()->addMinutes($data['maintenance']) : null];
            $label = $data['maintenance'] ? 'Maintenance '.$data['maintenance'].'m' : 'Maintenance ended';
        } else {
            $changes = ['timezone' => $data['timezone'], 'quiet_from' => $data['quiet_from'] ?? null, 'quiet_to' => $data['quiet_to'] ?? null];
            $label = $changes['quiet_from'] ? 'Quiet hours changed' : 'Quiet hours disabled';
        }
        DB::transaction(function () use ($project, $request, $changes, $label) {
            AlertSchedule::query()->upsert([['project_id' => $project->id] + $changes], ['project_id'], array_keys($changes));
            AlertCenter::log($project->id, null, 'Schedule', $label.' · '.$request->user()->name);
        });

        return back();
    }
}
