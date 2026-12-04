<?php

namespace App\Actions\Invitations;

use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceInvitation;
use App\Support\WorkspaceContext;
use App\Support\WorkspaceOwnership;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

/**
 * Resend an open invitation with a NEW token and a fresh 7-day expiry; the old
 * link stops working immediately (milestone-3-plan §4.2, §4.3).
 */
class ResendInvitation
{
    public function __construct(
        private WorkspaceOwnership $ownership,
        private WorkspaceContext $context,
        private InvitationMailer $mailer,
    ) {}

    /**
     * @throws AuthorizationException|ValidationException|ModelNotFoundException
     */
    public function handle(User $actor, Workspace $workspace, int $invitationId): SentInvitation
    {
        $key = 'invites:resend:'.$invitationId;

        if (RateLimiter::tooManyAttempts($key, 1)) {
            throw ValidationException::withMessages(['invitation' => __('Please wait a minute before resending this invitation.')]);
        }

        [$plain, $hash] = WorkspaceInvitation::newToken();

        $invitation = DB::transaction(function () use ($actor, $workspace, $invitationId, $hash): WorkspaceInvitation {
            $invitation = InvitationLock::lockForManagement($this->ownership, $this->context, $actor, $workspace, $invitationId);

            if (! $invitation->isOpen()) {
                throw ValidationException::withMessages(['invitation' => __('This invitation can no longer be resent.')]);
            }

            return $this->context->runAs($workspace, function () use ($invitation, $hash): WorkspaceInvitation {
                $invitation->forceFill([
                    'token_hash' => $hash,
                    'expires_at' => now()->addDays(WorkspaceInvitation::EXPIRES_AFTER_DAYS),
                    'last_sent_at' => now(),
                    'send_count' => $invitation->send_count + 1,
                ])->save();

                return $invitation;
            });
        });

        RateLimiter::hit($key, 60);

        $sent = $this->mailer->send($workspace, $invitation, $plain, $actor->name);

        return new SentInvitation($invitation, $plain, $sent);
    }
}
