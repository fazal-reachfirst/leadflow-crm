<?php

namespace App\Models;

use App\Enums\ActivityType;
use App\Enums\LeadSource;
use App\Enums\LeadStatus;
use App\Models\Concerns\BelongsToWorkspace;
use Carbon\CarbonImmutable;
use Database\Factories\LeadFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Auth;

/**
 * @property int $id
 * @property int $workspace_id
 * @property int|null $assigned_to
 * @property int|null $created_by
 * @property string $name
 * @property string|null $company
 * @property string|null $email
 * @property string|null $phone
 * @property LeadSource $source
 * @property LeadStatus $status
 * @property string|null $service
 * @property string|null $estimated_value
 * @property string|null $notes
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read User|null $assignee
 */
#[Fillable(['name', 'company', 'email', 'phone', 'source', 'status', 'service', 'estimated_value', 'notes', 'assigned_to'])]
class Lead extends Model
{
    /** @use HasFactory<LeadFactory> */
    use BelongsToWorkspace, HasFactory;

    /**
     * Fields whose changes are written to the activity log.
     */
    private const TRACKED = ['name', 'company', 'email', 'phone', 'source', 'service', 'estimated_value', 'notes', 'assigned_to'];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => 'new',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'source' => LeadSource::class,
            'status' => LeadStatus::class,
            'estimated_value' => 'decimal:2',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (Lead $lead): void {
            $lead->created_by ??= static::actingUserId();
        });

        static::created(function (Lead $lead): void {
            $lead->recordActivity(ActivityType::Created, 'Lead created');
        });

        static::updated(function (Lead $lead): void {
            if ($lead->wasChanged('status')) {
                $from = $lead->getOriginal('status');
                $from = $from instanceof LeadStatus ? $from : LeadStatus::from((string) $from);

                $lead->recordActivity(
                    ActivityType::StageChanged,
                    "Stage changed from {$from->label()} to {$lead->status->label()}",
                    ['from' => $from->value, 'to' => $lead->status->value],
                );
            }

            $changed = array_values(array_intersect(self::TRACKED, array_keys($lead->getChanges())));

            if ($changed !== []) {
                $labels = array_map(fn (string $f) => str_replace('_', ' ', $f === 'assigned_to' ? 'assignee' : $f), $changed);

                $lead->recordActivity(ActivityType::Updated, 'Updated '.implode(', ', $labels), ['fields' => $changed]);
            }
        });
    }

    /**
     * @param  array<string, mixed>|null  $properties
     */
    public function recordActivity(ActivityType $type, string $description, ?array $properties = null): Activity
    {
        $activity = new Activity([
            'type' => $type,
            'description' => $description,
            'properties' => $properties,
        ]);
        $activity->lead_id = $this->id;
        $activity->user_id = static::actingUserId();
        $activity->save();

        return $activity;
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @return HasMany<Task, $this>
     */
    public function tasks(): HasMany
    {
        return $this->hasMany(Task::class);
    }

    /**
     * @return HasMany<Activity, $this>
     */
    public function activities(): HasMany
    {
        return $this->hasMany(Activity::class);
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
