<?php

use App\Enums\WorkspaceRole;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMembership;
use Carbon\CarbonInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

test('a workspace can be created and defaults to UTC', function () {
    $workspace = Workspace::create(['name' => 'Acme Agency', 'slug' => 'acme-agency']);

    expect($workspace->timezone)->toBe('UTC')
        ->and($workspace->fresh()->timezone)->toBe('UTC')
        ->and($workspace->onboarded_at)->toBeNull();
});

test('a workspace has no owner_id column', function () {
    expect(Schema::hasColumn('workspaces', 'owner_id'))->toBeFalse();
});

test('soft-deleted workspaces are excluded from normal relationships', function () {
    $user = User::factory()->create();
    $kept = Workspace::factory()->create();
    $deleted = Workspace::factory()->create();
    WorkspaceMembership::factory()->for($user)->for($kept)->create();
    WorkspaceMembership::factory()->for($user)->for($deleted)->create();
    $user->forceFill(['current_workspace_id' => $deleted->id])->save();

    $deleted->delete();

    expect($deleted->fresh()->trashed())->toBeTrue()
        ->and(Workspace::find($deleted->id))->toBeNull()
        ->and($user->workspaces()->pluck('workspaces.id')->all())->toBe([$kept->id])
        ->and($user->fresh()->currentWorkspace)->toBeNull()
        ->and($user->membershipFor($deleted))->toBeNull()
        // Soft delete leaves the membership row in place.
        ->and(WorkspaceMembership::where('workspace_id', $deleted->id)->exists())->toBeTrue();
});

test('workspace slugs are unique, including against soft-deleted workspaces', function () {
    $workspace = Workspace::factory()->create(['slug' => 'taken']);
    $workspace->delete();

    Workspace::factory()->create(['slug' => 'taken']);
})->throws(UniqueConstraintViolationException::class);

test('factory slugs are unique', function () {
    $slugs = Workspace::factory()->count(25)->create()->pluck('slug');

    expect($slugs->unique())->toHaveCount(25);
});

test('a membership is created with its role cast to the enum', function () {
    $membership = WorkspaceMembership::factory()->admin()->create();

    $fresh = WorkspaceMembership::find($membership->id);

    expect($fresh)->not->toBeNull()
        ->and($fresh->id)->toBeInt()->toBeGreaterThan(0)
        ->and($fresh->role)->toBe(WorkspaceRole::Admin)
        ->and($fresh->joined_at)->toBeInstanceOf(CarbonInterface::class)
        ->and($fresh->workspace)->toBeInstanceOf(Workspace::class)
        ->and($fresh->user)->toBeInstanceOf(User::class)
        ->and(DB::table('workspace_user')->value('role'))->toBe('admin');
});

test('a user can only have one membership per workspace', function () {
    $user = User::factory()->create();
    $workspace = Workspace::factory()->create();

    WorkspaceMembership::factory()->for($user)->for($workspace)->create();
    WorkspaceMembership::factory()->for($user)->for($workspace)->owner()->create();
})->throws(UniqueConstraintViolationException::class);

test('workspaces() returns only workspaces the user belongs to, with membership pivot data', function () {
    $user = User::factory()->create();
    $mine = Workspace::factory()->create();
    Workspace::factory()->create();
    $membership = WorkspaceMembership::factory()->for($user)->for($mine)->owner()->create();

    $workspaces = $user->workspaces;

    expect($workspaces)->toHaveCount(1)
        ->and($workspaces->first()->id)->toBe($mine->id)
        ->and($workspaces->first()->membership)->toBeInstanceOf(WorkspaceMembership::class)
        ->and($workspaces->first()->membership->id)->toBe($membership->id)
        ->and($workspaces->first()->membership->role)->toBe(WorkspaceRole::Owner);
});

test('workspace members() returns its users', function () {
    $workspace = Workspace::factory()->create();
    $members = User::factory()->count(2)->create();
    $members->each(fn (User $u) => WorkspaceMembership::factory()->for($u)->for($workspace)->create());
    User::factory()->create();

    expect($workspace->members()->pluck('users.id')->sort()->values()->all())
        ->toBe($members->pluck('id')->sort()->values()->all())
        ->and($workspace->memberships)->toHaveCount(2);
});

test('memberships() returns the user\'s membership records', function () {
    $user = User::factory()->create();
    WorkspaceMembership::factory()->for($user)->count(2)->create();
    WorkspaceMembership::factory()->create();

    expect($user->memberships)->toHaveCount(2)
        ->each->toBeInstanceOf(WorkspaceMembership::class);
});

test('currentWorkspace() follows current_workspace_id', function () {
    $user = User::factory()->create();
    $workspace = Workspace::factory()->create();

    expect($user->currentWorkspace)->toBeNull();

    $user->forceFill(['current_workspace_id' => $workspace->id])->save();

    expect($user->fresh()->currentWorkspace->id)->toBe($workspace->id);
});

test('current_workspace_id is nulled when the workspace is hard deleted', function () {
    $user = User::factory()->create();
    $workspace = Workspace::factory()->create();
    WorkspaceMembership::factory()->for($user)->for($workspace)->create();
    $user->forceFill(['current_workspace_id' => $workspace->id])->save();

    $workspace->forceDelete();

    expect($user->fresh()->current_workspace_id)->toBeNull()
        ->and(WorkspaceMembership::count())->toBe(0);
});

test('membershipFor() returns the correct membership', function () {
    $user = User::factory()->create();
    $a = Workspace::factory()->create();
    $b = Workspace::factory()->create();
    WorkspaceMembership::factory()->for($user)->for($a)->member()->create();
    $inB = WorkspaceMembership::factory()->for($user)->for($b)->owner()->create();

    $membership = $user->membershipFor($b);

    expect($membership?->id)->toBe($inB->id)
        ->and($membership?->role)->toBe(WorkspaceRole::Owner);
});

test('membershipFor() returns null for non-members', function () {
    $user = User::factory()->create();
    $workspace = Workspace::factory()->create();
    WorkspaceMembership::factory()->for($workspace)->owner()->create();

    expect($user->membershipFor($workspace))->toBeNull();
});

test('membershipFor() memoises per user instance, not globally', function () {
    $user = User::factory()->create();
    $workspace = Workspace::factory()->create();
    $membership = WorkspaceMembership::factory()->for($user)->for($workspace)->create();

    DB::enableQueryLog();
    $first = $user->membershipFor($workspace);
    $second = $user->membershipFor($workspace);
    $queriesForOneInstance = count(DB::getQueryLog());

    expect($first)->toBe($second)
        ->and($queriesForOneInstance)->toBe(1);

    // A different instance of the same user queries again and sees current data.
    $membership->delete();
    $other = User::find($user->id);
    DB::flushQueryLog();

    expect($other->membershipFor($workspace))->toBeNull()
        ->and(count(DB::getQueryLog()))->toBe(1)
        // The original instance still has its memo until it is cleared.
        ->and($user->membershipFor($workspace))->toBe($first);

    $user->forgetMemberships();

    expect($user->membershipFor($workspace))->toBeNull();
});

test('membershipFor() memoises null results too', function () {
    $user = User::factory()->create();
    $workspace = Workspace::factory()->create();

    DB::enableQueryLog();
    $user->membershipFor($workspace);
    $user->membershipFor($workspace);

    expect(count(DB::getQueryLog()))->toBe(1);
});

test('current_workspace_id cannot be mass assigned on the user', function () {
    $workspace = Workspace::factory()->create();

    $user = User::create([
        'name' => 'Test',
        'email' => 'mass@example.com',
        'password' => 'password',
        'current_workspace_id' => $workspace->id,
    ]);

    expect($user->fresh()->current_workspace_id)->toBeNull();

    $user->fill(['current_workspace_id' => $workspace->id]);

    expect($user->current_workspace_id)->toBeNull()
        ->and($user->getFillable())->not->toContain('current_workspace_id');
});

test('membership mass assignment cannot set the id', function () {
    $membership = new WorkspaceMembership(['id' => 999, 'role' => WorkspaceRole::Member]);

    expect($membership->id)->toBeNull();
});
