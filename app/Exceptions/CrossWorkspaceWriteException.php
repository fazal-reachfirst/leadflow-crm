<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * A write would put a record in, or move it to, a workspace other than the
 * active one (plan §5: BelongsToWorkspace creating/updating guards).
 */
class CrossWorkspaceWriteException extends RuntimeException
{
    public static function onCreate(string $model, int $contextWorkspaceId, int $givenWorkspaceId): self
    {
        return new self(sprintf(
            'Cannot create %s in workspace %d while the active workspace is %d.',
            $model,
            $givenWorkspaceId,
            $contextWorkspaceId,
        ));
    }

    public static function onUpdate(string $model, int $originalWorkspaceId, int $newWorkspaceId): self
    {
        return new self(sprintf(
            'Cannot move %s from workspace %d to workspace %d; workspace_id is immutable.',
            $model,
            $originalWorkspaceId,
            $newWorkspaceId,
        ));
    }
}
