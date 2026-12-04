<?php

namespace App\Actions\Workspaces\Concerns;

use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

/**
 * Granting Owner (promotion or transfer) requires the acting Owner to
 * re-enter their current password, every time (milestone-3-plan §3.2).
 * Checked BEFORE any row locks are taken, so a slow hash never holds a lock.
 */
trait ConfirmsOwnerGrant
{
    /**
     * @throws ValidationException
     */
    protected function confirmPassword(User $actor, ?string $password): void
    {
        if ($password === null || $password === '' || ! Hash::check($password, $actor->password)) {
            throw ValidationException::withMessages([
                'password' => __('The password is incorrect.'),
            ]);
        }
    }
}
