<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * An invitation can't be used. `reason` drives the message shown to the user;
 * the token itself is never part of this exception.
 */
class InvalidInvitation extends RuntimeException
{
    public const NOT_FOUND = 'not_found';

    public const EXPIRED = 'expired';

    public const REVOKED = 'revoked';

    public const ACCEPTED = 'accepted';

    public const WORKSPACE_GONE = 'workspace_gone';

    public const EMAIL_MISMATCH = 'email_mismatch';

    public const UNVERIFIED = 'unverified';

    public function __construct(public readonly string $reason)
    {
        parent::__construct('Invitation cannot be used: '.$reason);
    }
}
