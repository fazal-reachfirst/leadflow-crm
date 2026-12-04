<?php

namespace App\Actions\Workspaces;

use App\Enums\WorkspaceRole;
use App\Exceptions\LastOwnerException;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMembership;
use App\Support\OwnershipAudit;
use App\Support\WorkspaceOwnership;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * A member leaves a workspace. An Owner may leave only if another Owner
 * remains (milestone-3-plan §3, §5.1). Same clean-up as removal (§5.1.1).
 */
class LeaveWorkspace
{
    public function __construct(
        private WorkspaceOwnership $ownership,
        private OwnershipAudit $audit,
    ) {}

    /**
     * @throws AuthorizationException|LastOwnerException
     */
    public function handle(User $user, Workspace $workspace): void
    {
        $workspaceId = $workspace->id;

        $left = DB::transaction(function () use ($user, $workspaceId): WorkspaceMembership {
            ['workspaces' => $workspaces, 'memberships' => $memberships] = $this->ownership->lock([$workspaceId]);

            $locked = $workspaces->get($workspaceId);
            $rows = $memberships->get($workspaceId, collect());
            $mine = $rows->firstWhere('user_id', $user->id);

            if ($locked === null || $locked->trashed() || $mine === null) {
                throw new AuthorizationException;
            }

            $this->ownership->assertOwnerRemains(
                $locked,
                $rows,
                fn (WorkspaceMembership $row): ?WorkspaceRole => $row->id === $mine->id ? null : $row->role,
            );

            $this->ownership->releaseMember($locked, $user);
            $mine->delete();

            return $mine;
        });

        if ($left->role === WorkspaceRole::Owner) {
            $this->audit->record(OwnershipAudit::REVOKED, $workspaceId, $user->id, null, $user->id, ['reason' => 'left']);
        }
    }
}
