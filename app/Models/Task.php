<?php

namespace App\Models;

use App\Enums\ActivityType;
use App\Enums\TaskPriority;
use App\Exceptions\CrossWorkspaceWriteException;
use App\Models\Concerns\BelongsToWorkspace;
use App\Support\WorkspaceContext;
use Carbon\CarbonImmutable;
use Database\Factories\TaskFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Auth;

/**
 * @property int $id
 * @property int $workspace_id
 * @property int|null $lead_id
 * @property int|null $assigned_to
 * @property int|null $created_by
 * @property string $title
 * @property string|null $description
 * @property CarbonImmutable $due_date
 * @property TaskPriority $priority
 * @property CarbonImmutable|null $completed_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Lead|null $lead
 * @property-read User|null $assignee
 */
#[Fillable(['title', 'description', 'due_date', 'priority', 'lead_id', 'assigned_to'])]
class Task extends Model
{
    /** @use HasFactory<TaskFactory> */
    use BelongsToWorkspace, HasFactory;

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'priority' => 'medium',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'due_date' => 'date',
            'priority' => TaskPriority::class,
            'completed_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (Task $task): void {
            $task->created_by ??= static::actingUserId();
        });

        // Defence in depth on top of validation: the lead must be in this workspace.
        static::saving(function (Task $task): void {
            if ($task->lead_id !== null && $task->isDirty('lead_id') && ! Lead::query()->whereKey($task->lead_id)->exists()) {
                throw CrossWorkspaceWriteException::onCreate('Task lead', $task->workspace_id ?? 0, (int) $task->lead_id);
            }
        });

        static::created(function (Task $task): void {
            $task->lead?->recordActivity(ActivityType::TaskCreated, "Task added: {$task->title}", ['task_id' => $task->id]);
        });
    }

    public function isCompleted(): bool
    {
        return $this->completed_at !== null;
    }

    public function isOverdue(): bool
    {
        return ! $this->isCompleted() && $this->due_date->toDateString() < static::localToday()->toDateString();
    }

    public function isDueToday(): bool
    {
        return $this->due_date->toDateString() === static::localToday()->toDateString();
    }

    public function isUpcoming(): bool
    {
        return $this->due_date->toDateString() > static::localToday()->toDateString();
    }

    /**
     * Today in the active workspace's timezone (UTC with no context). Due dates
     * are calendar dates, so "today" and "overdue" follow the business's clock.
     */
    public static function localToday(): CarbonImmutable
    {
        $context = app(WorkspaceContext::class);

        return $context->has() ? $context->current()->today() : CarbonImmutable::today();
    }

    public function complete(): void
    {
        if ($this->isCompleted()) {
            return;
        }

        $this->forceFill(['completed_at' => now()])->save();

        $this->lead?->recordActivity(ActivityType::TaskCompleted, "Task completed: {$this->title}", ['task_id' => $this->id]);
    }

    public function reopen(): void
    {
        $this->forceFill(['completed_at' => null])->save();
    }

    /**
     * @param  Builder<Task>  $query
     */
    public function scopeOpen(Builder $query): void
    {
        $query->whereNull('completed_at');
    }

    /**
     * @param  Builder<Task>  $query
     */
    public function scopeOverdue(Builder $query): void
    {
        $query->whereNull('completed_at')->whereDate('due_date', '<', static::localToday()->toDateString());
    }

    /**
     * @param  Builder<Task>  $query
     */
    public function scopeDueToday(Builder $query): void
    {
        $query->whereNull('completed_at')->whereDate('due_date', static::localToday()->toDateString());
    }

    /**
     * @return BelongsTo<Lead, $this>
     */
    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    /**
     * The authenticated user's id, or null in the console, seeders and jobs.
     */
    public static function actingUserId(): ?int
    {
        $user = Auth::user();

        return $user instanceof User ? $user->id : null;
    }
}
