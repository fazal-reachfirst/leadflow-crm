<?php

namespace App\Policies;

use App\Models\User;
use App\Models\Workspace;

class WorkspacePolicy
{
    /**
     * Members can view a workspace that hasn't been deleted.
     */
    public function view(User $user, Workspace $workspace): bool
    {
        return ! $workspace->trashed() && $user->membershipFor($workspace) !== null;
    }

    /**
     * Switching needs a real membership row and a live workspace (plan §4.5).
     */
    public function switchTo(User $user, Workspace $workspace): bool
    {
        return $this->view($user, $workspace);
    }

    /**
     * Editing workspace details is Owner-only (plan §6.1, 2026-11-16 amendment).
     */
    public function update(User $user, Workspace $workspace): bool
    {
        return ! $workspace->trashed()
            && ($user->membershipFor($workspace)?->role->canEditWorkspace() ?? false);
    }
}
