<?php

namespace Database\Factories;

use App\Enums\WorkspaceRole;
use App\Models\WorkspaceInvitation;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Invitations are tenant-owned: create them inside an active WorkspaceContext.
 *
 * @extends Factory<WorkspaceInvitation>
 */
class WorkspaceInvitationFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $email = WorkspaceInvitation::normalizeEmail(fake()->unique()->safeEmail());

        return [
            'email' => $email,
            'role' => WorkspaceRole::Member,
            'token_hash' => WorkspaceInvitation::newToken()[1],
            'pending_email' => $email,
            'expires_at' => now()->addDays(WorkspaceInvitation::EXPIRES_AFTER_DAYS),
            'last_sent_at' => now(),
            'send_count' => 1,
        ];
    }

    public function admin(): static
    {
        return $this->state(fn () => ['role' => WorkspaceRole::Admin]);
    }

    /**
     * Store a known token's hash, for tests that need the plain token.
     */
    public function withToken(string $plainToken): static
    {
        return $this->state(fn () => ['token_hash' => WorkspaceInvitation::hashToken($plainToken)]);
    }

    public function expired(): static
    {
        return $this->state(fn () => ['expires_at' => now()->subDay()]);
    }

    public function revoked(): static
    {
        return $this->state(fn () => ['revoked_at' => now(), 'pending_email' => null]);
    }

    public function accepted(): static
    {
        return $this->state(fn () => ['accepted_at' => now(), 'pending_email' => null]);
    }
}
