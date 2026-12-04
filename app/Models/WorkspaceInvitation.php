<?php

namespace App\Models;

use App\Enums\InvitationStatus;
use App\Enums\WorkspaceRole;
use App\Models\Concerns\BelongsToWorkspace;
use Carbon\CarbonImmutable;
use Database\Factories\WorkspaceInvitationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * An invitation to join a workspace (milestone-3-plan §4). Tenant-owned, so
 * every query is scoped to the active workspace. The plain token is a bearer
 * credential: only its SHA-256 hash is stored, and it is never logged.
 *
 * @property int $id
 * @property int $workspace_id
 * @property string $email
 * @property WorkspaceRole $role
 * @property string $token_hash
 * @property int|null $invited_by
 * @property string|null $pending_email
 * @property CarbonImmutable $expires_at
 * @property CarbonImmutable|null $accepted_at
 * @property int|null $accepted_by
 * @property CarbonImmutable|null $revoked_at
 * @property CarbonImmutable|null $last_sent_at
 * @property int $send_count
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read User|null $inviter
 */
#[Fillable(['email', 'role'])]
#[Hidden(['token_hash'])]
class WorkspaceInvitation extends Model
{
    /** @use HasFactory<WorkspaceInvitationFactory> */
    use BelongsToWorkspace, HasFactory;

    public const EXPIRES_AFTER_DAYS = 7;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'role' => WorkspaceRole::class,
            'expires_at' => 'datetime',
            'accepted_at' => 'datetime',
            'revoked_at' => 'datetime',
            'last_sent_at' => 'datetime',
            'send_count' => 'integer',
        ];
    }

    public static function normalizeEmail(string $email): string
    {
        return Str::lower(trim($email));
    }

    public static function hashToken(string $plainToken): string
    {
        return hash('sha256', $plainToken);
    }

    /**
     * A new random token (~285 bits). Returns [plain, hash]; store only the hash.
     *
     * @return array{0: string, 1: string}
     */
    public static function newToken(): array
    {
        $plain = Str::random(48);

        return [$plain, self::hashToken($plain)];
    }

    public function status(): InvitationStatus
    {
        return match (true) {
            $this->accepted_at !== null => InvitationStatus::Accepted,
            $this->revoked_at !== null => InvitationStatus::Revoked,
            $this->expires_at->isPast() => InvitationStatus::Expired,
            default => InvitationStatus::Pending,
        };
    }

    /**
     * Still holds the "one open invitation per email" slot (pending, or
     * expired but not yet closed).
     */
    public function isOpen(): bool
    {
        return $this->pending_email !== null && $this->accepted_at === null && $this->revoked_at === null;
    }

    /**
     * Open invitations (pending or expired-but-not-closed).
     *
     * @param  Builder<WorkspaceInvitation>  $query
     */
    public function scopeOpen(Builder $query): void
    {
        $query->whereNotNull('pending_email')->whereNull('accepted_at')->whereNull('revoked_at');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function inviter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'invited_by');
    }
}
