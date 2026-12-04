<?php

namespace App\Actions\Users;

use App\Enums\WorkspaceRole;
use App\Exceptions\OwnershipTransferRequired;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMembership;
use App\Support\OwnershipAudit;
use App\Support\WorkspaceOwnership;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * Deletes a user account without leaving a workspace Owner-less (plan §7.4, D3):
 *  - Member/Admin memberships, or Owner with another Owner: membership removed.
 *  - Last Owner with other members: blocked (OwnershipTransferRequired).
 *  - Only Owner and only member: the workspace is soft-deleted.
 * All-or-nothing across every workspace, under row locks taken in ascending
 * workspace-id order (plan §7.2).
 */
class DeleteUserAccount
{
    public function __construct(
        private WorkspaceOwnership $ownership,
        private OwnershipAudit $audit,
    ) {}

    /**
     * $beforeDelete runs after every check has passed, just before the user row
     * is deleted (e.g. to log the user out: logging out after deletion would
     * re-save the remember token and recreate the row).
     *
     * @param  (Closure(): mixed)|null  $beforeDelete
     *
     * @throws OwnershipTransferRequired
     */
    public function handle(User $user, ?Closure $beforeDelete = null): void
    {
        $userId = $user->id;

        $ownedWorkspaceIds = DB::transaction(function () use ($user, $beforeDelete): array {
            $workspaceIds = WorkspaceMembership::query()
                ->where('user_id', $user->id)
                ->orderBy('workspace_id')
                ->pluck('workspace_id')
                ->all();

            // Shared lock order: workspaces (ascending id), then their memberships
            // (ascending id). Every workspace is evaluated before anything changes.
            ['memberships' => $memberships] = $this->ownership->lock($workspaceIds);

            $blocked = [];
            $toSoftDelete = [];

            foreach ($workspaceIds as $workspaceId) {
                $rows = $memberships->get($workspaceId, collect());
                $mine = $rows->firstWhere('user_id', $user->id);

                if ($mine === null || $mine->role !== WorkspaceRole::Owner) {
                    continue;
                }

                $others = $rows->where('user_id', '!=', $user->id);
                $otherOwners = $others->where('role', WorkspaceRole::Owner)->count();

                if ($others->isEmpty()) {
                    $toSoftDelete[] = $workspaceId;
                } elseif ($otherOwners === 0) {
                    $blocked[] = $workspaceId;
                }
            }

            if ($blocked !== []) {
                $workspaces = array_values(Workspace::whereKey($blocked)->orderBy('name')->get()->all());

                throw new OwnershipTransferRequired($workspaces);
            }

            $ownedWorkspaceIds = [];
            foreach ($workspaceIds as $workspaceId) {
                if ($memberships->get($workspaceId, collect())->firstWhere('user_id', $user->id)?->role === WorkspaceRole::Owner) {
                    $ownedWorkspaceIds[] = (int) $workspaceId;
                }
            }

            Workspace::whereKey($toSoftDelete)->get()->each->delete();
            WorkspaceMembership::query()->where('user_id', $user->id)->delete();

            if ($beforeDelete !== null) {
                $beforeDelete();
            }

            $user->delete();

            return $ownedWorkspaceIds;
        });

        foreach ($ownedWorkspaceIds as $workspaceId) {
            $this->audit->record(OwnershipAudit::REVOKED, $workspaceId, $userId, null, $userId, ['reason' => 'account_deleted']);
        }
    }
}
