<?php

namespace App\Policies;

use App\Enums\TeamRole;
use App\Models\Project;
use App\Models\User;

final class ProjectPolicy
{
    public function manage(User $user, Project $project): bool
    {
        return $user->teamRole($project->team)?->isAtLeast(TeamRole::Admin) ?? false;
    }

    public function delete(User $user, Project $project): bool
    {
        return $user->teamRole($project->team) === TeamRole::Owner;
    }
}
