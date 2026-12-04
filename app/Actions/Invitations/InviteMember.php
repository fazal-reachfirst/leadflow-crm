<?php

namespace App\Actions\Invitations;

use App\Enums\WorkspaceRole;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceInvitation;
use App\Support\WorkspaceContext;
use App\Support\WorkspaceOwnership;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Invite someone to a workspace by email (milestone-3-plan §4.3).
 * Owners may invite Admins or Members; Admins may invite Members; nobody can
 * invite an Owner (D-M3-1). Lock order: workspace → memberships → invitations.
 */
class InviteMember
{
    public const PER_INVITER_PER_HOUR = 20;

    public const PER_WORKSPACE_PER_DAY = 50;

    public function __construct(
        private WorkspaceOwnership $ownership,
        private WorkspaceContext $context,
        private InvitationMailer $mailer,
    ) {}

    /**
     * @throws AuthorizationException|ValidationException
     */
    public function handle(User $inviter, Workspace $workspace, string $email, WorkspaceRole $role): SentInvitation
    {
        $email = WorkspaceInvitation::normalizeEmail($email);

        Validator::make(['email' => $email], ['email' => ['required', 'string', 'email:rfc', 'max:255']])->validate();

        if ($role === WorkspaceRole::Owner) {
            throw new AuthorizationException(__('Owners cannot be invited. Invite them, then make them an Owner.'));
        }

        $this->throttle($inviter, $workspace);

        [$plain, $hash] = WorkspaceInvitation::newToken();

        try {
            $invitation = DB::transaction(fn (): WorkspaceInvitation => $this->create($inviter, $workspace, $email, $role, $hash));
        } catch (UniqueConstraintViolationException) {
            // A concurrent request created the same open invitation first.
            throw ValidationException::withMessages(['email' => __('This person already has a pending invitation. Use Resend instead.')]);
        }

        $sent = $this->mailer->send($workspace, $invitation, $plain, $inviter->name);

        return new SentInvitation($invitation, $plain, $sent);
    }

    private function create(User $inviter, Workspace $workspace, string $email, WorkspaceRole $role, string $hash): WorkspaceInvitation
    {
        // Levels 1 + 2: workspace row, then its memberships.
        ['workspaces' => $workspaces, 'memberships' => $memberships] = $this->ownership->lock([$workspace->id]);
        $locked = $workspaces->get($workspace->id);
        $rows = $memberships->get($workspace->id, collect());

        $inviterRow = $rows->firstWhere('user_id', $inviter->id);

        // Re-check authorization on locked rows.
        if ($locked === null || $locked->trashed() || $inviterRow === null || ! $inviterRow->role->canAssignRole($role)) {
            throw new AuthorizationException;
        }

        $alreadyMember = User::query()
            ->whereRaw('lower(email) = ?', [$email])
            ->whereIn('id', $rows->pluck('user_id'))
            ->exists();

        if ($alreadyMember) {
            throw ValidationException::withMessages(['email' => __('This person is already a member of the workspace.')]);
        }

        return $this->context->runAs($locked, function () use ($inviter, $email, $role, $hash): WorkspaceInvitation {
            // Level 3: this email's open invitations in this workspace.
            $open = WorkspaceInvitation::query()->open()->where('email', $email)->orderBy('id')->lockForUpdate()->get();

            foreach ($open as $existing) {
                if ($existing->expires_at->isFuture()) {
                    throw ValidationException::withMessages(['email' => __('This person already has a pending invitation. Use Resend instead.')]);
                }

                // Expired but still holding the slot: close it so a new one can be sent.
                $existing->forceFill(['pending_email' => null])->save();
            }

            $invitation = new WorkspaceInvitation(['email' => $email, 'role' => $role]);
            $invitation->forceFill([
                'token_hash' => $hash,
                'invited_by' => $inviter->id,
                'pending_email' => $email,
                'expires_at' => now()->addDays(WorkspaceInvitation::EXPIRES_AFTER_DAYS),
                'last_sent_at' => now(),
                'send_count' => 1,
            ])->save();

            return $invitation;
        });
    }

    /**
     * @throws ValidationException
     */
    private function throttle(User $inviter, Workspace $workspace): void
    {
        $perUser = 'invites:user:'.$inviter->id;
        $perWorkspace = 'invites:workspace:'.$workspace->id;

        if (RateLimiter::tooManyAttempts($perUser, self::PER_INVITER_PER_HOUR)
            || RateLimiter::tooManyAttempts($perWorkspace, self::PER_WORKSPACE_PER_DAY)) {
            throw ValidationException::withMessages(['email' => __('Too many invitations sent. Please try again later.')]);
        }

        RateLimiter::hit($perUser, 3600);
        RateLimiter::hit($perWorkspace, 86400);
    }
}
