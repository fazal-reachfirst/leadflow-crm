<?php

namespace Database\Seeders;

use App\Actions\Workspaces\CreateWorkspace;
use App\Actions\Workspaces\LoadSampleData;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Local/demo data only. Never runs in production and is not called by
 * DatabaseSeeder, so `db:seed` alone never adds it.
 *
 *   php artisan db:seed --class=DemoSeeder
 *
 * Uses the user in DEMO_USER_EMAIL (default demo@leadflow.test). If that user
 * doesn't exist it is created with a RANDOM password, printed once.
 * Re-running is safe: sample data is only added to a workspace with no leads.
 */
class DemoSeeder extends Seeder
{
    public function run(CreateWorkspace $createWorkspace, LoadSampleData $loadSampleData): void
    {
        if (app()->isProduction()) {
            throw new RuntimeException('DemoSeeder must not run in production.');
        }

        $email = (string) config('app.demo_user_email');
        $user = User::where('email', $email)->first();

        if ($user === null) {
            $password = Str::password(16, symbols: false);
            $user = User::create(['name' => 'Demo User', 'email' => $email, 'password' => $password]);
            $user->forceFill(['email_verified_at' => now()])->save();

            $this->command?->warn("Created {$email} with password: {$password}  (shown once, not stored anywhere else)");
        }

        $workspace = $user->workspaces()->orderBy('workspace_user.joined_at')->first()
            ?? $createWorkspace->handle($user, 'Brightside Digital');

        if ($user->current_workspace_id === null) {
            $user->forceFill(['current_workspace_id' => $workspace->id])->save();
        }

        $added = $loadSampleData->handle($workspace, $user);

        $this->command?->info($added
            ? "Sample data added to \"{$workspace->name}\" for {$email}."
            : "\"{$workspace->name}\" already has leads; nothing added.");
    }
}
