<?php

namespace App\Actions\Invitations;

use App\Models\WorkspaceInvitation;

/**
 * Result of creating or resending an invitation. The plain token exists only
 * here, for this one request: it is used for the email and the one-time
 * "copy link", and is never stored or logged.
 */
final readonly class SentInvitation
{
    public function __construct(
        public WorkspaceInvitation $invitation,
        public string $plainToken,
        public bool $emailSent,
    ) {}

    public function url(): string
    {
        return InvitationMailer::url($this->plainToken);
    }
}
