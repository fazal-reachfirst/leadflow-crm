<?php

namespace App\Actions\Invitations;

use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceInvitation;
use App\Support\WorkspaceContext;
use App\Support\WorkspaceOwnership;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Shared locking for resend/revoke (milestone-3-plan §5.1): workspace row →
 * its memberships → the invitation row, then re-check on locked data that the
 * actor may manage an invitation of that role (Owner: any; Admin: Member only).
 * Must run inside a transaction.
 */
final class InvitationLock
{
    /**
     * @throws AuthorizationException|ModelNotFoundException
     */
    public static function lockForManagement(WorkspaceOwnership $ownership, WorkspaceContext $context, User $actor, Workspace $workspace, int $invitationId): WorkspaceInvitation
    {
        ['workspaces' => $workspaces, 'memberships' => $memberships] = $ownership->lock([$workspace->id]);
        $locked = $workspaces->get($workspace->id);
        $actorRow = $memberships->get($workspace->id, collect())->firstWhere('user_id', $actor->id);

        if ($locked === null || $locked->trashed() || $actorRow === null) {
            throw new AuthorizationException;
        }

        // Scoped to this workspace: another workspace's id is simply not found.
        $invitation = $context->runAs($locked, fn () => WorkspaceInvitation::query()->lockForUpdate()->findOrFail($invitationId));

        if (! $actorRow->role->canAssignRole($invitation->role)) {
            throw new AuthorizationException;
        }

        return $invitation;
    }
}
