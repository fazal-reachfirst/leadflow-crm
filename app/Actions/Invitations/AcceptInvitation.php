<?php

namespace App\Actions\Invitations;

use App\Enums\InvitationStatus;
use App\Exceptions\InvalidInvitation;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceInvitation;
use App\Models\WorkspaceMembership;
use App\Support\WorkspaceContext;
use App\Support\WorkspaceOwnership;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * Accept an invitation (milestone-3-plan §4.4, §4.5).
 *
 * Lock order: workspace → its memberships → the invitation (§5.1). Every
 * check (status, expiry, workspace alive, normalised email match) runs on the
 * locked rows; a token can therefore be used exactly once.
 */
class AcceptInvitation
{
    public function __construct(
        private FindInvitationByToken $finder,
        private WorkspaceOwnership $ownership,
        private WorkspaceContext $context,
    ) {}

    /**
     * An existing, signed-in user accepts. Their verified email must match.
     *
     * @throws InvalidInvitation
     */
    public function handle(User $user, string $plainToken): Workspace
    {
        if (! $user->hasVerifiedEmail()) {
            throw new InvalidInvitation(InvalidInvitation::UNVERIFIED);
        }

        return DB::transaction(fn (): Workspace => $this->accept($plainToken, $user->email, fn (): User => $user));
    }

    /**
     * Registration through an invitation (§4.5). Validates the invitation for
     * $email under lock, and only then creates the user (via $createUser),
     * the membership, and marks the email verified — all in the CALLER's
     * transaction, so any failure leaves no partial records.
     *
     * @param  Closure(): User  $createUser
     *
     * @throws InvalidInvitation
     */
    public function forNewUser(string $plainToken, string $email, Closure $createUser): User
    {
        $user = null;

        $this->accept($plainToken, $email, function () use ($createUser, &$user): User {
            return $user = $createUser();
        });

        /** @var User $user */
        // Verified only now: token, status, expiry, email match and membership all succeeded.
        $user->forceFill(['email_verified_at' => now()])->save();

        return $user;
    }

    /**
     * @param  Closure(): User  $resolveUser  called only after every check passed
     */
    private function accept(string $plainToken, string $email, Closure $resolveUser): Workspace
    {
        $found = $this->finder->find($plainToken) ?? throw new InvalidInvitation(InvalidInvitation::NOT_FOUND);

        ['workspaces' => $workspaces] = $this->ownership->lock([$found->workspace_id]);
        $workspace = $workspaces->get($found->workspace_id);

        if ($workspace === null || $workspace->trashed()) {
            throw new InvalidInvitation(InvalidInvitation::WORKSPACE_GONE);
        }

        return $this->context->runAs($workspace, function () use ($workspace, $found, $email, $resolveUser): Workspace {
            $invitation = WorkspaceInvitation::query()->lockForUpdate()->find($found->id)
                ?? throw new InvalidInvitation(InvalidInvitation::NOT_FOUND);

            match ($invitation->status()) {
                InvitationStatus::Accepted => throw new InvalidInvitation(InvalidInvitation::ACCEPTED),
                InvitationStatus::Revoked => throw new InvalidInvitation(InvalidInvitation::REVOKED),
                InvitationStatus::Expired => throw new InvalidInvitation(InvalidInvitation::EXPIRED),
                InvitationStatus::Pending => null,
            };

            if (WorkspaceInvitation::normalizeEmail($email) !== $invitation->email) {
                throw new InvalidInvitation(InvalidInvitation::EMAIL_MISMATCH);
            }

            $user = $resolveUser();

            $alreadyMember = WorkspaceMembership::query()
                ->where('workspace_id', $workspace->id)
                ->where('user_id', $user->id)
                ->exists();

            if (! $alreadyMember) {
                WorkspaceMembership::create([
                    'workspace_id' => $workspace->id,
                    'user_id' => $user->id,
                    'role' => $invitation->role,
                    'joined_at' => now(),
                ]);
            }

            $invitation->forceFill([
                'accepted_at' => now(),
                'accepted_by' => $user->id,
                'pending_email' => null,
            ])->save();

            $user->forceFill(['current_workspace_id' => $workspace->id])->save();
            $user->forgetMemberships();

            return $workspace;
        });
    }
}
