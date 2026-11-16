<?php

namespace App\Actions\Users;

use App\Enums\WorkspaceRole;
use App\Exceptions\OwnershipTransferRequired;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMembership;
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
        DB::transaction(function () use ($user, $beforeDelete): void {
            $workspaceIds = WorkspaceMembership::query()
                ->where('user_id', $user->id)
                ->orderBy('workspace_id')
                ->pluck('workspace_id')
                ->all();

            // Lock the workspaces first, then every membership in them, in id order.
            Workspace::withTrashed()->whereKey($workspaceIds)->orderBy('id')->lockForUpdate()->get();
            $memberships = WorkspaceMembership::query()
                ->whereIn('workspace_id', $workspaceIds)
                ->orderBy('workspace_id')->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->groupBy('workspace_id');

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

            Workspace::whereKey($toSoftDelete)->get()->each->delete();
            WorkspaceMembership::query()->where('user_id', $user->id)->delete();

            if ($beforeDelete !== null) {
                $beforeDelete();
            }

            $user->delete();
        });
    }
}
