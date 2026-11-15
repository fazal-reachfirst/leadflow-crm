<?php

namespace App\Enums;

/**
 * A member's role inside one workspace (plan §6.1).
 *
 * These helpers describe what a role may do in principle. Rules that depend on
 * other memberships, such as "a workspace always keeps at least one Owner",
 * belong to the ownership service, not this enum.
 */
enum WorkspaceRole: string
{
    case Owner = 'owner';
    case Admin = 'admin';
    case Member = 'member';

    /**
     * Every role can view the workspace, switch into it and use its data.
     */
    public function canAccessWorkspace(): bool
    {
        return true;
    }

    /**
     * Edit workspace details on the settings page (Owner and Admin, per §6.1).
     */
    public function canEditWorkspace(): bool
    {
        return $this === self::Owner || $this === self::Admin;
    }

    /**
     * Change the role of, or remove, a member who currently holds $target.
     * Owners manage every role, Admins manage Members only, Members manage no one.
     */
    public function canManageMember(self $target): bool
    {
        return match ($this) {
            self::Owner => true,
            self::Admin => $target === self::Member,
            self::Member => false,
        };
    }

    /**
     * Give a member the $role role. Admins may only assign Member.
     */
    public function canAssignRole(self $role): bool
    {
        return $this->canManageMember($role);
    }

    /**
     * Transfer ownership to another member.
     */
    public function canTransferOwnership(): bool
    {
        return $this === self::Owner;
    }

    public function isOwner(): bool
    {
        return $this === self::Owner;
    }

    public function label(): string
    {
        return match ($this) {
            self::Owner => 'Owner',
            self::Admin => 'Admin',
            self::Member => 'Member',
        };
    }
}
