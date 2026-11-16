<?php

use App\Actions\Users\DeleteUserAccount;
use App\Actions\Workspaces\CreateWorkspace;
use App\Enums\WorkspaceRole;
use App\Exceptions\OwnershipTransferRequired;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMembership;
use App\Support\WorkspaceContext;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

test('registration creates the user, an owned workspace and sets it current', function () {
    $this->post(route('register.store'), [
        'name' => 'Jane Smith',
        'email' => 'jane@example.com',
        'password' => 'password',
        'password_confirmation' => 'password',
    ])->assertRedirect(route('dashboard', absolute: false));

    $user = User::where('email', 'jane@example.com')->firstOrFail();
    $workspace = $user->currentWorkspace;

    expect($workspace?->name)->toBe("Jane's Workspace")
        ->and($workspace->slug)->toBe('janes-workspace')
        ->and($user->membershipFor($workspace)?->role)->toBe(WorkspaceRole::Owner);
});

test('registration rolls back completely when workspace creation fails', function () {
    Notification::fake();
    $this->mock(CreateWorkspace::class)->shouldReceive('handle')->andThrow(new RuntimeException('boom'));

    $this->withoutExceptionHandling();

    expect(fn () => $this->post(route('register.store'), [
        'name' => 'Jane Smith',
        'email' => 'jane@example.com',
        'password' => 'password',
        'password_confirmation' => 'password',
    ]))->toThrow(RuntimeException::class);

    expect(User::count())->toBe(0)
        ->and(Workspace::count())->toBe(0)
        ->and(WorkspaceMembership::count())->toBe(0);
    Notification::assertNothingSent();
});

test('duplicate workspace names get unique slugs', function () {
    $action = app(CreateWorkspace::class);
    $a = $action->handle(User::factory()->create(), 'Acme');
    $b = $action->handle(User::factory()->create(), 'Acme');

    expect($a->slug)->toBe('acme')->and($b->slug)->toBe('acme-2');
});

test('a user without a workspace is sent to onboarding, which does not loop', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->get(route('dashboard'))->assertRedirect(route('onboarding.workspace'));
    $this->actingAs($user)->get(route('onboarding.workspace'))->assertOk();
});

test('onboarding creates a workspace and makes the user its owner', function () {
    $user = User::factory()->create(['name' => 'Sam Lee']);

    Livewire::actingAs($user)->test('pages::onboarding.create-workspace')
        ->assertSet('name', "Sam's Workspace")
        ->set('name', 'Lee Plumbing')
        ->call('create')
        ->assertRedirect(route('dashboard'));

    $user->refresh();
    expect($user->currentWorkspace->name)->toBe('Lee Plumbing')
        ->and($user->membershipFor($user->currentWorkspace)?->role)->toBe(WorkspaceRole::Owner);
});

test('a user who already has a workspace is redirected away from onboarding', function () {
    $user = User::factory()->withWorkspace()->create();

    Livewire::actingAs($user)->test('pages::onboarding.create-workspace')->assertRedirect(route('dashboard'));
});

test('a stale current_workspace_id falls back to a real membership and is corrected', function () {
    $user = User::factory()->withWorkspace()->create();
    $mine = $user->currentWorkspace;
    $foreign = Workspace::factory()->create();
    $user->forceFill(['current_workspace_id' => $foreign->id])->save();

    $this->actingAs($user)->get(route('dashboard'))->assertOk()->assertSee($mine->name);

    expect($user->fresh()->current_workspace_id)->toBe($mine->id);
});

test('a soft-deleted current workspace is never used', function () {
    $user = User::factory()->withWorkspace()->create();
    $user->currentWorkspace->delete();

    $this->actingAs($user)->get(route('dashboard'))->assertRedirect(route('onboarding.workspace'));
    expect($user->fresh()->current_workspace_id)->toBeNull();
});

test('a member can switch into their own workspace', function () {
    $user = User::factory()->withWorkspace()->create();
    $second = Workspace::factory()->create();
    WorkspaceMembership::factory()->for($user)->for($second)->member()->create();

    $this->actingAs($user)->post(route('workspaces.switch', $second))->assertRedirect(route('dashboard'));

    expect($user->fresh()->current_workspace_id)->toBe($second->id);
});

test('switching into a workspace you do not belong to is forbidden', function () {
    $user = User::factory()->withWorkspace()->create();
    $before = $user->current_workspace_id;
    $foreign = Workspace::factory()->create();

    $this->actingAs($user)->post(route('workspaces.switch', $foreign))->assertForbidden();

    expect($user->fresh()->current_workspace_id)->toBe($before);
});

test('only owners can update workspace settings', function (WorkspaceRole $role, bool $allowed) {
    $user = User::factory()->withWorkspace($role)->create();
    $this->actingAs($user)->get(route('workspace.settings'))->assertOk();

    // Livewire::test bypasses route middleware, so set the context explicitly.
    app(WorkspaceContext::class)->set($user->currentWorkspace);

    $test = Livewire::actingAs($user)->test('pages::workspace.settings')
        ->set('name', 'Renamed')
        ->call('save');

    $allowed ? $test->assertHasNoErrors() : $test->assertForbidden();
    expect($user->currentWorkspace->fresh()->name === 'Renamed')->toBe($allowed);
})->with([
    'owner' => [WorkspaceRole::Owner, true],
    'admin' => [WorkspaceRole::Admin, false],
    'member' => [WorkspaceRole::Member, false],
]);

test('deleting the last owner of a workspace with other members is blocked', function () {
    $owner = User::factory()->withWorkspace()->create();
    WorkspaceMembership::factory()->for($owner->currentWorkspace)->member()->create();

    expect(fn () => app(DeleteUserAccount::class)->handle($owner))->toThrow(OwnershipTransferRequired::class);
    expect($owner->fresh())->not->toBeNull()
        ->and($owner->currentWorkspace->fresh()->trashed())->toBeFalse();
});

test('the delete-account modal shows the ownership error and keeps the account', function () {
    $owner = User::factory()->withWorkspace()->create();
    WorkspaceMembership::factory()->for($owner->currentWorkspace)->member()->create();

    Livewire::actingAs($owner)->test('pages::settings.delete-user-modal')
        ->set('password', 'password')
        ->call('deleteUser')
        ->assertHasErrors('ownership');

    expect($owner->fresh())->not->toBeNull();
    $this->assertAuthenticated();
});

test('a sole owner and member can delete their account; the workspace is soft-deleted', function () {
    $owner = User::factory()->withWorkspace()->create();
    $workspace = $owner->currentWorkspace;

    app(DeleteUserAccount::class)->handle($owner);

    expect($owner->fresh())->toBeNull()
        ->and(Workspace::withTrashed()->find($workspace->id)?->trashed())->toBeTrue();
});

test('an owner with a co-owner can delete their account and the workspace keeps an owner', function () {
    $owner = User::factory()->withWorkspace()->create();
    $workspace = $owner->currentWorkspace;
    WorkspaceMembership::factory()->for($workspace)->owner()->create();

    app(DeleteUserAccount::class)->handle($owner);

    expect($owner->fresh())->toBeNull()
        ->and($workspace->fresh()->trashed())->toBeFalse()
        ->and($workspace->memberships()->where('role', 'owner')->count())->toBe(1);
});

test('a member can delete their account and the workspace is untouched', function () {
    $member = User::factory()->withWorkspace(WorkspaceRole::Member)->create();
    $workspace = $member->currentWorkspace;

    app(DeleteUserAccount::class)->handle($member);

    expect($member->fresh())->toBeNull()->and($workspace->fresh()->trashed())->toBeFalse();
});
