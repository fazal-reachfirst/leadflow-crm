<?php

namespace App\Actions\Workspaces;

use App\Enums\WorkspaceRole;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMembership;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Creates a workspace with $owner as its first Owner and makes it their
 * current workspace (plan §3). Runs in a transaction; nests inside callers'.
 */
class CreateWorkspace
{
    private const MAX_SLUG_ATTEMPTS = 3;

    /**
     * @param  array{timezone?: string, country?: string|null, industry?: string|null, website?: string|null}  $details
     */
    public function handle(User $owner, string $name, array $details = []): Workspace
    {
        $attempt = 0;

        while (true) {
            try {
                return DB::transaction(fn (): Workspace => $this->create($owner, $name, $details));
            } catch (UniqueConstraintViolationException $e) {
                // A concurrent insert took the slug between the check and the write.
                if (++$attempt >= self::MAX_SLUG_ATTEMPTS) {
                    throw $e;
                }
            }
        }
    }

    /**
     * @param  array{timezone?: string, country?: string|null, industry?: string|null, website?: string|null}  $details
     */
    private function create(User $owner, string $name, array $details): Workspace
    {
        $workspace = Workspace::create([
            ...$details,
            'name' => $name,
            'slug' => $this->uniqueSlug($name),
        ]);

        WorkspaceMembership::create([
            'workspace_id' => $workspace->id,
            'user_id' => $owner->id,
            'role' => WorkspaceRole::Owner,
            'joined_at' => now(),
        ]);

        $owner->forceFill(['current_workspace_id' => $workspace->id])->save();
        $owner->forgetMemberships();

        return $workspace;
    }

    private function uniqueSlug(string $name): string
    {
        $base = Str::limit(Str::slug($name), 120, '') ?: 'workspace';
        $slug = $base;
        $suffix = 2;

        // withTrashed: the unique index also covers soft-deleted workspaces.
        while (Workspace::withTrashed()->where('slug', $slug)->exists()) {
            $slug = $base.'-'.$suffix++;
        }

        return $slug;
    }

    public static function defaultNameFor(User $user): string
    {
        $first = Str::of($user->name)->trim()->explode(' ')->first() ?: $user->name;

        return Str::limit($first, 100, '')."'s Workspace";
    }
}
