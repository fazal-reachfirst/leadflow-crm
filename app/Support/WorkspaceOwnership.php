<?php

namespace App\Support;

use App\Enums\ActivityType;
use App\Enums\LeadStatus;
use App\Enums\WorkspaceRole;
use App\Exceptions\LastOwnerException;
use App\Models\Lead;
use App\Models\Task;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMembership;
use Closure;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * The single implementation of the membership locking protocol
 * (milestone-3-plan §5.1, M2 §7.2). Every action that changes workspace
 * membership or roles goes through here.
 *
 * Global lock order, never reversed:
 *   1. workspaces rows, ascending id
 *   2. workspace_user rows of those workspaces, ascending id
 *   3. workspace_invitations rows, ascending id (Step 4)
 */
class WorkspaceOwnership
{
    public function __construct(private WorkspaceContext $context) {}

    /**
     * Lock the given workspaces and all their membership rows. Must run inside
     * DB::transaction(). Trashed workspaces are locked too (account deletion
     * needs them); callers that must not act on them check trashed().
     *
     * @param  array<int, int>  $workspaceIds
     * @return array{workspaces: EloquentCollection<int|string, Workspace>, memberships: Collection<int|string, EloquentCollection<int, WorkspaceMembership>>}
     */
    public function lock(array $workspaceIds): array
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('WorkspaceOwnership::lock() must be called inside a database transaction.');
        }

        $ids = array_values(array_unique(array_map('intval', $workspaceIds)));
        sort($ids);

        $workspaces = Workspace::withTrashed()->whereKey($ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');

        $memberships = WorkspaceMembership::query()
            ->whereIn('workspace_id', $ids)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->groupBy('workspace_id')
            ->toBase();

        return ['workspaces' => $workspaces, 'memberships' => $memberships];
    }

    /**
     * Throw if, after the change described by $roleAfter, the workspace would
     * have no Owner. $roleAfter returns each row's role after the change, or
     * null if the row is being removed.
     *
     * @param  Collection<int, WorkspaceMembership>  $rows  the workspace's locked rows
     * @param  Closure(WorkspaceMembership): ?WorkspaceRole  $roleAfter
     *
     * @throws LastOwnerException
     */
    public function assertOwnerRemains(Workspace $workspace, Collection $rows, Closure $roleAfter): void
    {
        $owners = $rows->filter(fn (WorkspaceMembership $row): bool => $roleAfter($row) === WorkspaceRole::Owner)->count();

        if ($owners < 1) {
            throw new LastOwnerException($workspace);
        }
    }

    /**
     * Clean-up when a user stops being a member (milestone-3-plan §5.1.1).
     * Only the user's OPEN leads (stage not Won/Lost) and OPEN tasks in this
     * workspace are unassigned; everything else is left as history. Runs
     * inside the caller's transaction and inside the workspace's context, so
     * WorkspaceScope confines every query to this workspace.
     */
    public function releaseMember(Workspace $workspace, User $member): void
    {
        $this->context->runAs($workspace, function () use ($member): void {
            $openStages = array_map(
                fn (LeadStatus $s): string => $s->value,
                array_filter(LeadStatus::cases(), fn (LeadStatus $s): bool => $s->isOpen()),
            );

            Lead::query()
                ->where('assigned_to', $member->id)
                ->whereIn('status', $openStages)
                ->orderBy('id')
                ->get()
                ->each(function (Lead $lead) use ($member): void {
                    $lead->assigned_to = null;
                    $lead->saveQuietly();
                    $lead->recordActivity(
                        ActivityType::Updated,
                        "Unassigned: {$member->name} is no longer a member of this workspace",
                        ['fields' => ['assigned_to'], 'reason' => 'member_removed'],
                    );
                });

            Task::query()->open()->where('assigned_to', $member->id)->update(['assigned_to' => null]);
        });

        if ($member->current_workspace_id === $workspace->id) {
            $member->forceFill(['current_workspace_id' => null])->save();
        }

        $member->forgetMemberships();
    }
}
