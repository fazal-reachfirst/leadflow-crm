<?php

namespace App\Support;

use Illuminate\Validation\Rules\Exists;

/**
 * Validation rules that respect the active workspace. Laravel's plain `exists:`
 * rule ignores Eloquent scopes, which would let a user attach another
 * workspace's record by id (plan §5, layer 5).
 */
class WorkspaceRules
{
    /**
     * The id exists in $table AND belongs to the active workspace.
     */
    public static function exists(string $table, string $column = 'id'): Exists
    {
        return (new Exists($table, $column))
            ->where('workspace_id', app(WorkspaceContext::class)->id());
    }

    /**
     * The user id belongs to a member of the active workspace.
     */
    public static function member(): Exists
    {
        return (new Exists('workspace_user', 'user_id'))
            ->where('workspace_id', app(WorkspaceContext::class)->id());
    }
}
