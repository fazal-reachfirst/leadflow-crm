<?php

namespace App\Actions\Workspaces;

use App\Models\User;
use App\Models\Workspace;
use Illuminate\Support\Facades\Gate;

class SwitchWorkspace
{
    /**
     * Membership is checked by the policy before anything is written.
     */
    public function handle(User $user, Workspace $workspace): void
    {
        Gate::forUser($user)->authorize('switchTo', $workspace);

        $user->forceFill(['current_workspace_id' => $workspace->id])->save();
    }
}
