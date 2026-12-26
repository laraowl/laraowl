<?php

namespace App\Http\Controllers\Projects;

use App\Models\Project;
use App\Models\Team;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

final class ReleaseController
{
    // Keep existing bookmarks and previously sent alerts working.
    public function __invoke(Request $request, Team $current_team, Project $project): RedirectResponse
    {
        $identity = ['nullable', 'string', 'regex:/\A[a-f0-9]{64}\z/'];

        return redirect()->route('insights', [
            'current_team' => $current_team, 'project' => $project, 'tab' => 'releases',
        ] + $request->validate(['scope' => $identity, 'release' => $identity]));
    }
}
