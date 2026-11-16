<?php

namespace App\Models\Concerns;

use App\Exceptions\CrossWorkspaceWriteException;
use App\Models\Scopes\WorkspaceScope;
use App\Models\Workspace;
use App\Support\WorkspaceContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Makes a model tenant-owned (plan §5):
 *  - every query is scoped to the active workspace (fails closed with no context);
 *  - workspace_id is filled from the context on create, and a different explicit
 *    value throws;
 *  - workspace_id is immutable afterwards.
 *
 * workspace_id must never be in the model's $fillable.
 *
 * @mixin Model
 */
trait BelongsToWorkspace
{
    public static function bootBelongsToWorkspace(): void
    {
        static::addGlobalScope(new WorkspaceScope);

        static::creating(function (Model $model): void {
            $contextId = app(WorkspaceContext::class)->id();
            $given = $model->getAttribute('workspace_id');

            if ($given !== null && (int) $given !== $contextId) {
                throw CrossWorkspaceWriteException::onCreate(class_basename($model), $contextId, (int) $given);
            }

            $model->setAttribute('workspace_id', $contextId);
        });

        static::updating(function (Model $model): void {
            if ($model->isDirty('workspace_id')) {
                throw CrossWorkspaceWriteException::onUpdate(
                    class_basename($model),
                    (int) $model->getOriginal('workspace_id'),
                    (int) $model->getAttribute('workspace_id'),
                );
            }
        });
    }

    /**
     * @return BelongsTo<Workspace, $this>
     */
    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    /**
     * The one sanctioned bypass (plan §5.1). Only for console commands,
     * seeders and the future platform-admin panel, with a reason comment.
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeWithoutWorkspaceScope(Builder $query): Builder
    {
        return $query->withoutGlobalScope(WorkspaceScope::class);
    }
}
