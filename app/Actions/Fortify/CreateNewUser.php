<?php

namespace App\Actions\Fortify;

use App\Actions\Invitations\AcceptInvitation;
use App\Actions\Workspaces\CreateWorkspace;
use App\Concerns\PasswordValidationRules;
use App\Concerns\ProfileValidationRules;
use App\Exceptions\InvalidInvitation;
use App\Models\User;
use DateTimeZone;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\CreatesNewUsers;

class CreateNewUser implements CreatesNewUsers
{
    use PasswordValidationRules, ProfileValidationRules;

    public function __construct(
        private CreateWorkspace $createWorkspace,
        private AcceptInvitation $acceptInvitation,
    ) {}

    /**
     * Validate and create a newly registered user, atomically with either:
     *  - their own first workspace (plan §3), or
     *  - membership of the workspace that invited them (milestone-3-plan §4.5),
     *    when the submitted invitation token validates server-side for this
     *    exact (normalised) email. Hidden fields are never trusted on their own.
     *
     * @param  array<string, string>  $input
     */
    public function create(array $input): User
    {
        $this->ensureNotThrottled();

        Validator::make($input, [
            ...$this->profileRules(),
            'password' => $this->passwordRules(),
        ])->validate();

        $user = $this->register($input);

        // Count successful sign-ups only (D-M3-15: 5 per IP per hour).
        RateLimiter::hit($this->throttleKey(), 3600);

        return $user;
    }

    public const MAX_REGISTRATIONS_PER_HOUR = 5;

    private function throttleKey(): string
    {
        return 'register:'.request()->ip();
    }

    /**
     * @throws ValidationException
     */
    private function ensureNotThrottled(): void
    {
        if (RateLimiter::tooManyAttempts($this->throttleKey(), self::MAX_REGISTRATIONS_PER_HOUR)) {
            $minutes = (int) ceil(RateLimiter::availableIn($this->throttleKey()) / 60);

            throw ValidationException::withMessages([
                'email' => __('Too many accounts have been created from this network. Please try again in :minutes minutes.', ['minutes' => $minutes]),
            ]);
        }
    }

    /**
     * @param  array<string, string>  $input
     */
    private function register(array $input): User
    {
        $token = trim((string) ($input['invitation'] ?? ''));

        if ($token !== '') {
            try {
                // One transaction: invitation checks under lock → user → membership
                // → email verified. Any failure rolls all of it back.
                return DB::transaction(fn (): User => $this->acceptInvitation->forNewUser(
                    $token,
                    $input['email'],
                    fn (): User => $this->createUser($input),
                ));
            } catch (InvalidInvitation) {
                // Invalid, expired, revoked, used, or a different email: fall back to
                // normal registration (own workspace, email NOT verified).
                Session::flash('status', __('That invitation could not be used, so we created your own workspace instead.'));
            }
        }

        return DB::transaction(function () use ($input): User {
            $user = $this->createUser($input);

            // The browser-detected timezone is a convenience; anything invalid falls back to UTC.
            $timezone = $input['timezone'] ?? '';
            $details = in_array($timezone, DateTimeZone::listIdentifiers(), true) ? ['timezone' => $timezone] : [];

            $this->createWorkspace->handle($user, CreateWorkspace::defaultNameFor($user), $details);

            return $user;
        });
    }

    /**
     * @param  array<string, string>  $input
     */
    private function createUser(array $input): User
    {
        return User::create([
            'name' => $input['name'],
            'email' => $input['email'],
            'password' => $input['password'],
        ]);
    }
}
