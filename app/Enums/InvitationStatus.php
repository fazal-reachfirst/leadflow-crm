<?php

namespace App\Enums;

/**
 * Derived from the invitation's timestamps, never stored (milestone-3-plan §2.1).
 */
enum InvitationStatus: string
{
    case Pending = 'pending';
    case Accepted = 'accepted';
    case Revoked = 'revoked';
    case Expired = 'expired';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Pending',
            self::Accepted => 'Accepted',
            self::Revoked => 'Revoked',
            self::Expired => 'Expired',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Pending => 'sky',
            self::Accepted => 'green',
            self::Revoked => 'zinc',
            self::Expired => 'amber',
        };
    }
}
