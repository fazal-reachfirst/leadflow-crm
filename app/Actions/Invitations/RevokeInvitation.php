<?php

namespace App\Actions\Invitations;

use App\Models\User;
use App\Models\Workspace;
use App\Support\WorkspaceContext;
use App\Support\WorkspaceOwnership;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Revoke an open invitation; its link stops working (milestone-3-plan §4.3).
 */
class RevokeInvitation
{
    public function __construct(
        private WorkspaceOwnership $ownership,
        private WorkspaceContext $context,
    ) {}

    /**
     * @throws AuthorizationException|ValidationException|ModelNotFoundException
     */
    public function handle(User $actor, Workspace $workspace, int $invitationId): void
    {
        DB::transaction(function () use ($actor, $workspace, $invitationId): void {
            $invitation = InvitationLock::lockForManagement($this->ownership, $this->context, $actor, $workspace, $invitationId);

            if (! $invitation->isOpen()) {
                throw ValidationException::withMessages(['invitation' => __('This invitation is already closed.')]);
            }

            $this->context->runAs($workspace, fn () => $invitation->forceFill([
                'revoked_at' => now(),
                'pending_email' => null,
            ])->save());
        });
    }
}
