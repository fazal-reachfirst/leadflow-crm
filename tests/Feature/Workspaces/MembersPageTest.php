<?php

use App\Enums\LeadStatus;
use App\Enums\WorkspaceRole;
use App\Models\Lead;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMembership;
use App\Support\WorkspaceContext;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

function teamMember(Workspace $workspace, WorkspaceRole $role, array $attributes = []): User
{
    return User::factory()->withWorkspace($role, $workspace)->create($attributes);
}

function teamRow(User $user, Workspace $workspace): WorkspaceMembership
{
    return WorkspaceMembership::query()->where('user_id', $user->id)->where('workspace_id', $workspace->id)->firstOrFail();
}

/**
 * Livewire::test() skips route middleware, so set the context like EnsureWorkspace would.
 */
function membersPageAs(User $user, Workspace $workspace)
{
    app(WorkspaceContext::class)->set($workspace);

    return Livewire::actingAs($user)->test('pages::workspace.members');
}

beforeEach(function () {
    $this->ws = Workspace::factory()->create(['name' => 'Acme']);
    $this->owner = teamMember($this->ws, WorkspaceRole::Owner, ['name' => 'Olivia Owner', 'email' => 'olivia@example.com']);
    $this->admin = teamMember($this->ws, WorkspaceRole::Admin, ['name' => 'Adam Admin', 'email' => 'adam@example.com']);
    $this->member = teamMember($this->ws, WorkspaceRole::Member, ['name' => 'Mia Member', 'email' => 'mia@example.com']);
});

test('every role can open the team page over HTTP', function (string $who) {
    $this->actingAs($this->{$who})->get(route('workspace.members'))
        ->assertOk()
        ->assertSee('Olivia Owner')->assertSee('adam@example.com')->assertSee('Mia Member');
})->with(['owner', 'admin', 'member']);

test('the team page lists only this workspace\'s members', function () {
    $other = Workspace::factory()->create();
    teamMember($other, WorkspaceRole::Owner, ['name' => 'Stranger Danger']);

    $this->actingAs($this->owner)->get(route('workspace.members'))->assertOk()->assertDontSee('Stranger Danger');
});

test('the list shows only name, email, role and joined date', function () {
    $this->owner->forceFill(['two_factor_secret' => encrypt('secret-value'), 'two_factor_confirmed_at' => now()])->save();

    $page = membersPageAs($this->owner, $this->ws);
    $member = $page->instance()->members->first();

    // Exactly the selected columns are loaded; nothing else from the user record.
    expect(array_keys($member->getAttributes()))->toEqualCanonicalizing([
        'id', 'workspace_id', 'user_id', 'role', 'joined_at', 'member_name', 'member_email',
    ]);

    // And nothing personal travels in the Livewire snapshot.
    $snapshot = json_encode($page->snapshot);
    expect($snapshot)->not->toContain('olivia@example.com')
        ->not->toContain('two_factor')
        ->not->toContain('email_verified');

    $page->assertSee('Joined')->assertDontSee('secret-value');
});

test('members see a read-only list', function () {
    membersPageAs($this->member, $this->ws)
        ->assertDontSeeHtml('data-test="member-menu-')
        ->call('changeRole', teamRow($this->admin, $this->ws)->id, 'member')->assertForbidden();

    membersPageAs($this->member, $this->ws)->call('confirmRemove', teamRow($this->admin, $this->ws)->id)->assertForbidden();
});

test('admins can remove members but cannot manage owners or admins', function () {
    $other = teamMember($this->ws, WorkspaceRole::Admin);

    $page = membersPageAs($this->admin, $this->ws)
        ->assertSeeHtml('data-test="member-menu-'.teamRow($this->member, $this->ws)->id.'"')
        ->assertDontSeeHtml('data-test="member-menu-'.teamRow($this->owner, $this->ws)->id.'"')
        ->assertDontSeeHtml('data-test="member-menu-'.teamRow($other, $this->ws)->id.'"');

    $page->call('changeRole', teamRow($this->member, $this->ws)->id, 'admin')->assertForbidden();
    membersPageAs($this->admin, $this->ws)->call('confirmRemove', teamRow($this->owner, $this->ws)->id)->assertForbidden();
    membersPageAs($this->admin, $this->ws)->call('confirmRemove', teamRow($other, $this->ws)->id)->assertForbidden();

    membersPageAs($this->admin, $this->ws)
        ->call('confirmRemove', teamRow($this->member, $this->ws)->id)
        ->call('remove')
        ->assertHasNoErrors();

    expect(WorkspaceMembership::where('user_id', $this->member->id)->exists())->toBeFalse();
});

test('owners can change roles without a password, except to owner', function () {
    membersPageAs($this->owner, $this->ws)->call('changeRole', teamRow($this->member, $this->ws)->id, 'admin')->assertHasNoErrors();

    expect(teamRow($this->member, $this->ws)->role)->toBe(WorkspaceRole::Admin);
});

test('promoting to owner opens a password confirmation and a wrong password changes nothing', function () {
    $row = teamRow($this->member, $this->ws);

    $page = membersPageAs($this->owner, $this->ws)
        ->call('changeRole', $row->id, 'owner')
        ->assertSet('promotingId', $row->id);

    // Nothing has changed yet.
    expect(teamRow($this->member, $this->ws)->role)->toBe(WorkspaceRole::Member);

    $page->set('password', 'wrong-password')->call('confirmPromotion')->assertHasErrors('password');
    expect(teamRow($this->member, $this->ws)->role)->toBe(WorkspaceRole::Member);

    $page->set('password', 'password')->call('confirmPromotion')->assertHasNoErrors();
    expect(teamRow($this->member, $this->ws)->role)->toBe(WorkspaceRole::Owner);
});

test('the promotion target cannot be swapped from the browser', function () {
    membersPageAs($this->owner, $this->ws)
        ->call('changeRole', teamRow($this->member, $this->ws)->id, 'owner')
        ->set('promotingId', teamRow($this->admin, $this->ws)->id);
})->throws(CannotUpdateLockedPropertyException::class);

test('removal unassigns the member\'s open leads in this workspace only', function () {
    $open = app(WorkspaceContext::class)->runAs($this->ws, fn () => Lead::factory()->create(['assigned_to' => $this->member->id]));
    $won = app(WorkspaceContext::class)->runAs($this->ws, fn () => Lead::factory()->status(LeadStatus::Won)->create(['assigned_to' => $this->member->id]));

    membersPageAs($this->owner, $this->ws)->call('confirmRemove', teamRow($this->member, $this->ws)->id)->call('remove');

    app(WorkspaceContext::class)->set($this->ws);
    expect(Lead::find($open->id)->assigned_to)->toBeNull()
        ->and(Lead::find($won->id)->assigned_to)->toBe($this->member->id);
});

test('membership ids from another workspace are not found', function () {
    $other = Workspace::factory()->create();
    $stranger = teamMember($other, WorkspaceRole::Member);
    $foreignId = teamRow($stranger, $other)->id;

    membersPageAs($this->owner, $this->ws)->call('changeRole', $foreignId, 'admin')->assertNotFound();
    membersPageAs($this->owner, $this->ws)->call('confirmRemove', $foreignId)->assertNotFound();

    expect(teamRow($stranger, $other)->role)->toBe(WorkspaceRole::Member);
});

test('an invalid role value is rejected', function () {
    membersPageAs($this->owner, $this->ws)->call('changeRole', teamRow($this->member, $this->ws)->id, 'superadmin')->assertStatus(422);
});

test('the last owner cannot leave and gets a clear message', function () {
    membersPageAs($this->owner, $this->ws)->call('leave')->assertNoRedirect();

    expect(teamRow($this->owner, $this->ws)->role)->toBe(WorkspaceRole::Owner);
});

test('a member can leave and is redirected', function () {
    membersPageAs($this->member, $this->ws)->call('leave')->assertRedirect(route('dashboard'));

    expect(WorkspaceMembership::where('user_id', $this->member->id)->where('workspace_id', $this->ws->id)->exists())->toBeFalse();

    // With no workspace left, the next request goes to onboarding.
    $this->actingAs($this->member->fresh())->get(route('dashboard'))->assertRedirect(route('onboarding.workspace'));
});

test('an owner with a co-owner can leave', function () {
    $coOwner = teamMember($this->ws, WorkspaceRole::Owner);

    membersPageAs($this->owner, $this->ws)->call('leave')->assertRedirect(route('dashboard'));

    expect(teamRow($coOwner, $this->ws)->role)->toBe(WorkspaceRole::Owner);
});

test('a removed member loses access on their next request', function () {
    membersPageAs($this->owner, $this->ws)->call('confirmRemove', teamRow($this->member, $this->ws)->id)->call('remove');

    $this->actingAs($this->member->fresh())->get(route('workspace.members'))->assertRedirect(route('onboarding.workspace'));
});
