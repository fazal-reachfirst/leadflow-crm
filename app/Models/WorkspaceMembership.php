<?php

namespace App\Models;

use App\Enums\WorkspaceRole;
use Carbon\CarbonImmutable;
use Database\Factories\WorkspaceMembershipFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\Pivot;

/**
 * One row of workspace_user: a user's membership and role in a workspace.
 *
 * A custom pivot, so belongsToMany relationships hydrate it, that also works
 * as an ordinary model with its own id, casts, relationships and factory.
 *
 * @property int $id
 * @property int $workspace_id
 * @property int $user_id
 * @property WorkspaceRole $role
 * @property CarbonImmutable $joined_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class WorkspaceMembership extends Pivot
{
    /** @use HasFactory<WorkspaceMembershipFactory> */
    use HasFactory;

    protected $table = 'workspace_user';

    /**
     * Pivots default to a non-incrementing key; this table has a real id.
     *
     * @var bool
     */
    public $incrementing = true;

    /**
     * Pivot models are unguarded by default; restrict mass assignment explicitly.
     *
     * @var list<string>
     */
    protected $fillable = ['workspace_id', 'user_id', 'role', 'joined_at'];

    /**
     * @var list<string>
     */
    protected $guarded = ['id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'role' => WorkspaceRole::class,
            'joined_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Workspace, $this>
     */
    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
