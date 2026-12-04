<?php

namespace App\Actions\Workspaces;

use App\Actions\Workspaces\Concerns\ConfirmsOwnerGrant;
use App\Enums\WorkspaceRole;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMembership;
use App\Notifications\OwnershipTransferredNotification;
use App\Support\OwnershipAudit;
use App\Support\WorkspaceOwnership;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Throwable;

/**
 * Hands ownership of a workspace to an existing member (milestone-3-plan §5.2).
 *
 * The recipient is promoted first, then the previous Owner optionally steps
 * down to Admin, all in one locked transaction, so the workspace always keeps
 * at least one Owner. Two entry points share the same locked core:
 *  - handle():     an Owner in the app, with password confirmation (§3.2);
 *  - asOperator(): the support command (§5.3, M2 §7.5), with operator + ticket.
 */
class TransferOwnership
{
    use ConfirmsOwnerGrant;

    public function __construct(
        private WorkspaceOwnership $ownership,
        private OwnershipAudit $audit,
    ) {}

    /**
     * @throws AuthorizationException|ValidationException|ModelNotFoundException
     */
    public function handle(User $actor, Workspace $workspace, WorkspaceMembership $recipient, ?string $password, bool $stayOwner = false): void
    {
        $this->confirmPassword($actor, $password);

        [$recipientUserId] = $this->transfer(
            $workspace,
            fn ($rows) => $rows->firstWhere('id', $recipient->id),
            function ($rows) use ($actor): WorkspaceMembership {
                $actorRow = $rows->firstWhere('user_id', $actor->id);

                if ($actorRow === null || ! $actorRow->role->canTransferOwnership()) {
                    throw new AuthorizationException;
                }

                return $actorRow;
            },
            demoteFrom: ! $stayOwner,
        );

        $actor->forgetMemberships();

        $this->audit->record(OwnershipAudit::TRANSFERRED, $workspace->id, $actor->id, $recipientUserId, $actor->id, [
            'previous_owner_stays_owner' => $stayOwner,
        ]);

        $this->notify($workspace, $recipientUserId, $actor->id);
    }

    /**
     * Support/operator transfer (no password; the operator and ticket are
     * recorded instead). $currentOwner, when given, must be an Owner of the
     * workspace and is demoted to Admin.
     *
     * @throws ModelNotFoundException|AuthorizationException
     */
    public function asOperator(Workspace $workspace, User $recipient, ?User $currentOwner, string $operator, string $ticket): void
    {
        if (trim($operator) === '' || trim($ticket) === '') {
            throw new InvalidArgumentException('Both an operator and a ticket reference are required.');
        }

        [$recipientUserId, $previousOwnerId] = $this->transfer(
            $workspace,
            fn ($rows) => $rows->firstWhere('user_id', $recipient->id),
            function ($rows) use ($currentOwner): ?WorkspaceMembership {
                if ($currentOwner === null) {
                    return null;
                }

                $row = $rows->firstWhere('user_id', $currentOwner->id);

                if ($row === null || $row->role !== WorkspaceRole::Owner) {
                    throw new AuthorizationException(__(':email is not an Owner of this workspace.', ['email' => $currentOwner->email]));
                }

                return $row;
            },
            demoteFrom: $currentOwner !== null,
        );

        $this->audit->record(OwnershipAudit::TRANSFERRED, $workspace->id, $previousOwnerId, $recipientUserId, null, [
            'operator' => $operator,
            'ticket' => $ticket,
            'via' => 'console',
        ]);

        $this->notify($workspace, $recipientUserId, $previousOwnerId);
    }

    /**
     * The locked core shared by both entry points.
     *
     * @param  callable(Collection<int, WorkspaceMembership>): ?WorkspaceMembership  $findRecipient
     * @param  callable(Collection<int, WorkspaceMembership>): ?WorkspaceMembership  $findFrom
     * @return array{0: int, 1: ?int} [recipient user id, previous owner user id]
     */
    private function transfer(Workspace $workspace, callable $findRecipient, callable $findFrom, bool $demoteFrom): array
    {
        $workspaceId = $workspace->id;

        return DB::transaction(function () use ($workspaceId, $findRecipient, $findFrom, $demoteFrom): array {
            ['workspaces' => $workspaces, 'memberships' => $memberships] = $this->ownership->lock([$workspaceId]);

            $locked = $workspaces->get($workspaceId);
            $rows = $memberships->get($workspaceId, collect());

            if ($locked === null || $locked->trashed()) {
                throw new AuthorizationException(__('This workspace no longer exists.'));
            }

            // Re-read on locked rows. The recipient must be a member of THIS
            // workspace: a membership from anywhere else is not among these rows.
            $fromRow = $findFrom($rows);
            $recipientRow = $findRecipient($rows) ?? throw (new ModelNotFoundException)->setModel(WorkspaceMembership::class);

            if ($fromRow !== null && $recipientRow->id === $fromRow->id) {
                throw new AuthorizationException(__('Choose another member to transfer ownership to.'));
            }

            $recipientRow->role = WorkspaceRole::Owner;
            $recipientRow->save();

            if ($demoteFrom && $fromRow !== null) {
                $fromRow->role = WorkspaceRole::Admin;
                $fromRow->save();
            }

            // Always true after promoting first; kept as a guard against future edits.
            $this->ownership->assertOwnerRemains($locked, $rows, fn (WorkspaceMembership $row): WorkspaceRole => $row->role);

            return [$recipientRow->user_id, $fromRow?->user_id];
        });
    }

    /**
     * Email both parties after commit. A mail failure never undoes the transfer.
     */
    private function notify(Workspace $workspace, int $newOwnerId, ?int $previousOwnerId): void
    {
        $users = User::query()->whereKey(array_filter([$newOwnerId, $previousOwnerId]))->get();

        foreach ($users as $user) {
            try {
                $user->notify(new OwnershipTransferredNotification(
                    workspaceName: $workspace->name,
                    isNewOwner: $user->id === $newOwnerId,
                ));
            } catch (Throwable $e) {
                Log::warning('Ownership transfer email could not be sent.', [
                    'workspace_id' => $workspace->id,
                    'user_id' => $user->id,
                    'error' => $e::class,
                ]);
            }
        }
    }
}
