<?php

namespace App\Actions\Workspaces;

use App\Enums\WorkspaceRole;
use App\Exceptions\LastOwnerException;
use App\Models\User;
use App\Models\WorkspaceMembership;
use App\Support\OwnershipAudit;
use App\Support\WorkspaceOwnership;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * Remove another member from a workspace (milestone-3-plan §5.1, §5.1.1).
 * Owners can remove anyone except the last Owner; Admins can remove Members
 * only; nobody removes themselves here (that is LeaveWorkspace).
 */
class RemoveMember
{
    public function __construct(
        private WorkspaceOwnership $ownership,
        private OwnershipAudit $audit,
    ) {}

    /**
     * @throws AuthorizationException|LastOwnerException|ModelNotFoundException
     */
    public function handle(User $actor, WorkspaceMembership $target): void
    {
        $workspaceId = $target->workspace_id;

        $removed = DB::transaction(function () use ($actor, $target, $workspaceId): WorkspaceMembership {
            ['workspaces' => $workspaces, 'memberships' => $memberships] = $this->ownership->lock([$workspaceId]);

            $workspace = $workspaces->get($workspaceId);
            $rows = $memberships->get($workspaceId, collect());

            $targetRow = $rows->firstWhere('id', $target->id) ?? throw (new ModelNotFoundException)->setModel(WorkspaceMembership::class, [$target->id]);
            $actorRow = $rows->firstWhere('user_id', $actor->id);

            if ($workspace === null || $workspace->trashed() || $actorRow === null) {
                throw new AuthorizationException;
            }

            if ($actorRow->id === $targetRow->id) {
                throw new AuthorizationException(__('Use "Leave workspace" to remove yourself.'));
            }

            if (! $actorRow->role->canManageMember($targetRow->role)) {
                throw new AuthorizationException;
            }

            $this->ownership->assertOwnerRemains(
                $workspace,
                $rows,
                fn (WorkspaceMembership $row): ?WorkspaceRole => $row->id === $targetRow->id ? null : $row->role,
            );

            $member = User::query()->whereKey($targetRow->user_id)->firstOrFail();
            $this->ownership->releaseMember($workspace, $member);
            $targetRow->delete();

            return $targetRow;
        });

        $actor->forgetMemberships();

        if ($removed->role === WorkspaceRole::Owner) {
            $this->audit->record(OwnershipAudit::REVOKED, $workspaceId, $removed->user_id, null, $actor->id, ['reason' => 'removed']);
        }
    }
}
