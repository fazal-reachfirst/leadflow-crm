<?php

namespace App\Actions\Invitations;

use App\Models\Workspace;
use App\Models\WorkspaceInvitation;
use App\Notifications\WorkspaceInvitationNotification;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * Sends the invitation email synchronously after commit (D-M3-10). A mail
 * failure never undoes the invitation; it is reported without the token.
 */
class InvitationMailer
{
    public static function url(string $plainToken): string
    {
        // GET /invitations/{token} is the acceptance page (Step 5).
        return url('/invitations/'.$plainToken);
    }

    public function send(Workspace $workspace, WorkspaceInvitation $invitation, string $plainToken, string $inviterName): bool
    {
        try {
            Notification::route('mail', $invitation->email)->notify(new WorkspaceInvitationNotification(
                workspaceName: $workspace->name,
                inviterName: $inviterName,
                role: $invitation->role,
                url: self::url($plainToken),
                expiresAt: $invitation->expires_at,
            ));

            return true;
        } catch (Throwable $e) {
            // Identify the invitation by id only — never the token or the link.
            Log::warning('Invitation email could not be sent.', [
                'workspace_id' => $workspace->id,
                'invitation_id' => $invitation->id,
                'error' => $e::class,
            ]);

            return false;
        }
    }
}
