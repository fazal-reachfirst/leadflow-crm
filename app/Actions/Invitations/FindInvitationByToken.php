<?php

namespace App\Actions\Invitations;

use App\Models\WorkspaceInvitation;

/**
 * Look an invitation up by its plain token (milestone-3-plan §4.6, D-M3-9).
 *
 * The person opening the link is not a member yet, so there is no workspace
 * context. This is the ONE allowlisted WorkspaceScope bypass on an HTTP path:
 * the unguessable token (only its SHA-256 hash is stored) IS the authorization.
 */
class FindInvitationByToken
{
    public function find(string $plainToken): ?WorkspaceInvitation
    {
        // Plain tokens are exactly 48 alphanumerics; reject anything else cheaply.
        if (! preg_match('/^[A-Za-z0-9]{48}$/', $plainToken)) {
            return null;
        }

        // workspace-scope-bypass: token lookup before membership exists; the token hash is the authorization (D-M3-9).
        return WorkspaceInvitation::withoutWorkspaceScope()
            ->with('workspace', 'inviter:id,name')
            ->where('token_hash', WorkspaceInvitation::hashToken($plainToken))
            ->first();
    }
}
