<?php

namespace App\Exceptions;

use App\Models\Workspace;
use InvalidArgumentException;
use RuntimeException;

/**
 * Account deletion is blocked because the user is the last Owner of one or
 * more workspaces that still have other members (plan §7.4, §7.5).
 * Lists every blocking workspace so the user sees them all at once.
 */
class OwnershipTransferRequired extends RuntimeException
{
    /**
     * @param  list<Workspace>  $workspaces
     */
    public function __construct(public readonly array $workspaces)
    {
        if ($workspaces === []) {
            throw new InvalidArgumentException('At least one blocking workspace is required.');
        }

        parent::__construct(sprintf(
            'You are the last Owner of: %s. Ownership must be transferred to another member before your account can be deleted.',
            implode(', ', $this->workspaceNames()),
        ));
    }

    /**
     * @return list<string>
     */
    public function workspaceNames(): array
    {
        return array_map(fn (Workspace $workspace): string => $workspace->name, $this->workspaces);
    }
}
