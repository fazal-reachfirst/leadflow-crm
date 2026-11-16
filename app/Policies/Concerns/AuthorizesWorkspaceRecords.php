<?php

namespace App\Policies\Concerns;

use App\Models\User;
use App\Support\WorkspaceContext;
use Illuminate\Database\Eloquent\Model;

/**
 * Shared checks for tenant-owned records (plan §5, layer 3): the user must be a
 * verified member of the active workspace, and the record must belong to it.
 * Per D4, every member can use all CRM data in their workspace.
 */
trait AuthorizesWorkspaceRecords
{
    protected function isMemberOfCurrentWorkspace(User $user): bool
    {
        $context = app(WorkspaceContext::class);

        return $context->has() && $user->membershipFor($context->current()) !== null;
    }

    protected function ownsRecord(User $user, Model $record): bool
    {
        $context = app(WorkspaceContext::class);

        return $this->isMemberOfCurrentWorkspace($user)
            && (int) $record->getAttribute('workspace_id') === $context->id();
    }
}
