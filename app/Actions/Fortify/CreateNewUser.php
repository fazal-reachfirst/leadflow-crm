<?php

namespace App\Actions\Fortify;

use App\Actions\Workspaces\CreateWorkspace;
use App\Concerns\PasswordValidationRules;
use App\Concerns\ProfileValidationRules;
use App\Models\User;
use DateTimeZone;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Laravel\Fortify\Contracts\CreatesNewUsers;

class CreateNewUser implements CreatesNewUsers
{
    use PasswordValidationRules, ProfileValidationRules;

    public function __construct(private CreateWorkspace $createWorkspace) {}

    /**
     * Validate and create a newly registered user together with their first
     * workspace. Both succeed or neither does (plan §3).
     *
     * @param  array<string, string>  $input
     */
    public function create(array $input): User
    {
        Validator::make($input, [
            ...$this->profileRules(),
            'password' => $this->passwordRules(),
        ])->validate();

        return DB::transaction(function () use ($input): User {
            $user = User::create([
                'name' => $input['name'],
                'email' => $input['email'],
                'password' => $input['password'],
            ]);

            // The browser-detected timezone is a convenience; anything invalid falls back to UTC.
            $timezone = $input['timezone'] ?? '';
            $details = in_array($timezone, DateTimeZone::listIdentifiers(), true) ? ['timezone' => $timezone] : [];

            $this->createWorkspace->handle($user, CreateWorkspace::defaultNameFor($user), $details);

            return $user;
        });
    }
}
