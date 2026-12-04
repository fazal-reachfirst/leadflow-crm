<?php

namespace App\Actions\Workspaces;

use App\Actions\Workspaces\Concerns\ConfirmsOwnerGrant;
use App\Enums\WorkspaceRole;
use App\Exceptions\LastOwnerException;
use App\Models\User;
use App\Models\WorkspaceMembership;
use App\Support\OwnershipAudit;
use App\Support\WorkspaceOwnership;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Change another member's role (milestone-3-plan §3, §5.1).
 * Owners manage every role; Admins can only manage Members and only assign
 * Member; nobody changes their own role here. Promoting to Owner needs the
 * actor's password. A change that would leave no Owner is refused.
 */
class ChangeMemberRole
{
    use ConfirmsOwnerGrant;

    public function __construct(
        private WorkspaceOwnership $ownership,
        private OwnershipAudit $audit,
    ) {}

    /**
     * @throws AuthorizationException|LastOwnerException|ValidationException|ModelNotFoundException
     */
    public function handle(User $actor, WorkspaceMembership $target, WorkspaceRole $newRole, ?string $password = null): WorkspaceMembership
    {
        if ($newRole === WorkspaceRole::Owner) {
            $this->confirmPassword($actor, $password);
        }

        $workspaceId = $target->workspace_id;

        [$membership, $previousRole] = DB::transaction(function () use ($actor, $target, $newRole, $workspaceId): array {
            ['workspaces' => $workspaces, 'memberships' => $memberships] = $this->ownership->lock([$workspaceId]);

            $workspace = $workspaces->get($workspaceId);
            $rows = $memberships->get($workspaceId, collect());

            // Re-read everything under the lock; decisions never use pre-lock data.
            $targetRow = $rows->firstWhere('id', $target->id) ?? throw (new ModelNotFoundException)->setModel(WorkspaceMembership::class, [$target->id]);
            $actorRow = $rows->firstWhere('user_id', $actor->id);

            if ($workspace === null || $workspace->trashed() || $actorRow === null) {
                throw new AuthorizationException;
            }

            if ($actorRow->id === $targetRow->id) {
                throw new AuthorizationException(__('You cannot change your own role.'));
            }

            if (! $actorRow->role->canManageMember($targetRow->role) || ! $actorRow->role->canAssignRole($newRole)) {
                throw new AuthorizationException;
            }

            $previousRole = $targetRow->role;

            if ($previousRole === $newRole) {
                return [$targetRow, $previousRole];
            }

            $this->ownership->assertOwnerRemains(
                $workspace,
                $rows,
                fn (WorkspaceMembership $row): WorkspaceRole => $row->id === $targetRow->id ? $newRole : $row->role,
            );

            $targetRow->role = $newRole;
            $targetRow->save();

            return [$targetRow, $previousRole];
        });

        $actor->forgetMemberships();

        if ($previousRole !== WorkspaceRole::Owner && $newRole === WorkspaceRole::Owner) {
            $this->audit->record(OwnershipAudit::GRANTED, $workspaceId, null, $membership->user_id, $actor->id);
        } elseif ($previousRole === WorkspaceRole::Owner && $newRole !== WorkspaceRole::Owner) {
            $this->audit->record(OwnershipAudit::REVOKED, $workspaceId, $membership->user_id, null, $actor->id);
        }

        return $membership;
    }
}
