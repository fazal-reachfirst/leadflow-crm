<?php

namespace App\Models\Scopes;

use App\Exceptions\MissingWorkspaceContext;
use App\Support\WorkspaceContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/**
 * Limits every query on a tenant model to the active workspace. With no
 * context it throws instead of returning every workspace's rows (plan §5).
 *
 * @implements Scope<Model>
 */
class WorkspaceScope implements Scope
{
    /**
     * @throws MissingWorkspaceContext
     */
    public function apply(Builder $builder, Model $model): void
    {
        $builder->where($model->qualifyColumn('workspace_id'), app(WorkspaceContext::class)->id());
    }
}
