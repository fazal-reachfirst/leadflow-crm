<?php

namespace App\Policies;

use App\Enums\WorkspaceRole;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceInvitation;
use App\Models\WorkspaceMembership;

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

    /*
    | Membership abilities (milestone-3-plan §3). These give fast UI feedback;
    | the actions re-check the same rules on locked rows.
    */

    /**
     * Every member can see the member list (read-only for Members).
     */
    public function viewMembers(User $user, Workspace $workspace): bool
    {
        return $this->view($user, $workspace);
    }

    public function changeRole(User $user, Workspace $workspace, WorkspaceMembership $target, WorkspaceRole $newRole): bool
    {
        $mine = $this->membershipIn($user, $workspace, $target);

        return $mine !== null
            && $mine->id !== $target->id
            && $mine->role->canManageMember($target->role)
            && $mine->role->canAssignRole($newRole);
    }

    public function removeMember(User $user, Workspace $workspace, WorkspaceMembership $target): bool
    {
        $mine = $this->membershipIn($user, $workspace, $target);

        return $mine !== null
            && $mine->id !== $target->id
            && $mine->role->canManageMember($target->role);
    }

    /**
     * Any member may try to leave; the last Owner is stopped by the action.
     */
    public function leave(User $user, Workspace $workspace): bool
    {
        return $this->view($user, $workspace);
    }

    /**
     * Owners invite Admins/Members; Admins invite Members; nobody invites Owners.
     */
    public function invite(User $user, Workspace $workspace, WorkspaceRole $role): bool
    {
        return ! $workspace->trashed()
            && $role !== WorkspaceRole::Owner
            && ($user->membershipFor($workspace)?->role->canAssignRole($role) ?? false);
    }

    /**
     * Owners and Admins can see pending invitations.
     */
    public function viewInvitations(User $user, Workspace $workspace): bool
    {
        return $this->invite($user, $workspace, WorkspaceRole::Member);
    }

    /**
     * Resend/revoke: Owners any invitation; Admins only Member-role ones.
     */
    public function manageInvitation(User $user, Workspace $workspace, WorkspaceInvitation $invitation): bool
    {
        return ! $workspace->trashed()
            && $invitation->workspace_id === $workspace->id
            && ($user->membershipFor($workspace)?->role->canAssignRole($invitation->role) ?? false);
    }

    public function transferOwnership(User $user, Workspace $workspace): bool
    {
        return ! $workspace->trashed()
            && ($user->membershipFor($workspace)?->role->canTransferOwnership() ?? false);
    }

    /**
     * The user's membership, provided the target belongs to the same live workspace.
     */
    private function membershipIn(User $user, Workspace $workspace, WorkspaceMembership $target): ?WorkspaceMembership
    {
        if ($workspace->trashed() || $target->workspace_id !== $workspace->id) {
            return null;
        }

        return $user->membershipFor($workspace);
    }
}
