<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Laravel\Fortify\Contracts\PasskeyUser;
use Laravel\Fortify\PasskeyAuthenticatable;
use Laravel\Fortify\TwoFactorAuthenticatable;
use Throwable;

/**
 * @property int $id
 * @property string $name
 * @property string $email
 * @property Carbon|null $email_verified_at
 * @property int|null $current_workspace_id
 * @property string $password
 * @property string|null $two_factor_secret
 * @property string|null $two_factor_recovery_codes
 * @property Carbon|null $two_factor_confirmed_at
 * @property string|null $remember_token
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'two_factor_secret', 'two_factor_recovery_codes', 'remember_token'])]
class User extends Authenticatable implements MustVerifyEmail, PasskeyUser
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable, PasskeyAuthenticatable, TwoFactorAuthenticatable;

    /**
     * Per-instance memo for membershipFor(), keyed by workspace id.
     *
     * @var array<int|string, WorkspaceMembership|null>
     */
    protected array $membershipCache = [];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
        ];
    }

    /**
     * Workspaces this user belongs to. Soft-deleted workspaces are excluded.
     *
     * @return BelongsToMany<Workspace, $this, WorkspaceMembership, 'membership'>
     */
    public function workspaces(): BelongsToMany
    {
        return $this->belongsToMany(Workspace::class, 'workspace_user')
            ->using(WorkspaceMembership::class)
            ->as('membership')
            ->withPivot(['id', 'role', 'joined_at'])
            ->withTimestamps();
    }

    /**
     * @return HasMany<WorkspaceMembership, $this>
     */
    public function memberships(): HasMany
    {
        return $this->hasMany(WorkspaceMembership::class);
    }

    /**
     * The active workspace pointer. Membership is re-checked elsewhere; this is not proof of access.
     *
     * @return BelongsTo<Workspace, $this>
     */
    public function currentWorkspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class, 'current_workspace_id');
    }

    /**
     * Send the verification email without ever breaking sign-up (Step 7).
     * The account is already saved when this runs; if the mail server fails,
     * we log it (no secrets) and flash a flag so the verify page can offer
     * "Resend" instead of showing an error page.
     */
    public function sendEmailVerificationNotification(): void
    {
        try {
            $this->notify(new VerifyEmail);
        } catch (Throwable $e) {
            Log::warning('Verification email could not be sent.', ['user_id' => $this->id, 'error' => $e::class]);

            if (app()->bound('session')) {
                // Kept until the verify page shows it (it may be several redirects away).
                session()->put('verification_email_failed', true);
            }
        }
    }

    /**
     * The workspace this user should be working in: their saved preference if
     * it is still a live membership, otherwise their oldest live membership.
     * Read-only; EnsureWorkspace persists the fallback. Never trusts
     * current_workspace_id on its own (plan §4.2).
     */
    public function resolveWorkspace(): ?Workspace
    {
        $preferred = $this->current_workspace_id === null
            ? null
            : $this->workspaces()->whereKey($this->current_workspace_id)->first();

        return $preferred ?? $this->workspaces()
            ->orderBy('workspace_user.joined_at')
            ->orderBy('workspace_user.id')
            ->first();
    }

    /**
     * This user's membership in $workspace, or null if they are not a member
     * (or the workspace is soft-deleted). Queried from workspace_user and
     * memoised on this instance only, for the rest of the request.
     */
    public function membershipFor(Workspace $workspace): ?WorkspaceMembership
    {
        $key = $workspace->getKey();

        if (! array_key_exists($key, $this->membershipCache)) {
            $this->membershipCache[$key] = $this->memberships()
                ->where('workspace_id', $key)
                ->whereHas('workspace')
                ->first();
        }

        return $this->membershipCache[$key];
    }

    /**
     * Drop memoised memberships, e.g. after this user's role changes in the same request.
     */
    public function forgetMemberships(): void
    {
        $this->membershipCache = [];
    }

    /**
     * Get the user's initials
     */
    public function initials(): string
    {
        $initials = Str::initials($this->name, true);

        return Str::length($initials) > 1
            ? Str::substr($initials, 0, 1).Str::substr($initials, -1)
            : $initials;
    }
}
