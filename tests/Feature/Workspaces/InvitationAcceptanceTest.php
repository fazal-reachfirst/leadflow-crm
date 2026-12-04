<?php

use App\Actions\Invitations\AcceptInvitation;
use App\Actions\Invitations\InviteMember;
use App\Actions\Invitations\ResendInvitation;
use App\Actions\Invitations\RevokeInvitation;
use App\Enums\InvitationStatus;
use App\Enums\WorkspaceRole;
use App\Exceptions\InvalidInvitation;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceInvitation;
use App\Models\WorkspaceMembership;
use App\Support\WorkspaceContext;
use Illuminate\Auth\Events\Registered;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;

/**
 * Invite $email to $this->ws as $role and return the plain token.
 */
function inviteToken(string $email, WorkspaceRole $role = WorkspaceRole::Member): string
{
    return app(InviteMember::class)->handle(test()->owner, test()->ws, $email, $role)->plainToken;
}

function roleAt(User $user, Workspace $ws): ?WorkspaceRole
{
    return WorkspaceMembership::query()->where('user_id', $user->id)->where('workspace_id', $ws->id)->first()?->role;
}

function invitationStatus(Workspace $ws): InvitationStatus
{
    return app(WorkspaceContext::class)->runAs($ws, fn () => WorkspaceInvitation::query()->latest('id')->first()->status());
}

function registerWith(array $overrides = []): TestResponse
{
    return test()->post(route('register.store'), [
        'name' => 'Nina New',
        'email' => 'nina@example.com',
        'password' => 'password',
        'password_confirmation' => 'password',
        ...$overrides,
    ]);
}

beforeEach(function () {
    Notification::fake();

    $this->ws = Workspace::factory()->create(['name' => 'Acme']);
    $this->owner = User::factory()->withWorkspace(WorkspaceRole::Owner, $this->ws)->create(['name' => 'Olivia']);
});

/*
| Landing page
*/

test('the landing page shows the right state', function () {
    $token = inviteToken('existing@example.com', WorkspaceRole::Admin);
    $existing = User::factory()->withWorkspace()->create(['email' => 'existing@example.com']);
    $newcomer = inviteToken('brand-new@example.com');

    // Guest, account exists → log in. Guest, no account → create account.
    $this->get(route('invitations.show', $token))->assertOk()
        ->assertSee('Join Acme')->assertSee('Olivia')->assertSee('an Admin')
        ->assertSee('e***@example.com')->assertDontSee('existing@example.com')
        ->assertSee('data-test="login-to-accept"', false)
        ->assertHeader('Referrer-Policy', 'no-referrer');

    $this->get(route('invitations.show', $newcomer))->assertOk()->assertSee('data-test="register-to-accept"', false);

    // Signed in as the invited person → accept button.
    $this->actingAs($existing)->get(route('invitations.show', $token))->assertSee('data-test="accept-invitation"', false);
});

test('unknown and malformed tokens get one generic message', function (string $token) {
    $this->get(route('invitations.show', $token))->assertOk()->assertSee('isn’t valid');
})->with(['random' => [str_repeat('a', 48)], 'short' => ['abc'], 'symbols' => ['%27%22<script>']]);

test('expired, revoked and accepted invitations explain themselves', function () {
    $expired = inviteToken('e@example.com');
    $this->travel(8)->days();
    $this->get(route('invitations.show', $expired))->assertSee('has expired');
    $this->travelBack();

    $revoked = app(InviteMember::class)->handle($this->owner, $this->ws, 'r@example.com', WorkspaceRole::Member);
    app(RevokeInvitation::class)->handle($this->owner, $this->ws, $revoked->invitation->id);
    $this->get(route('invitations.show', $revoked->plainToken))->assertSee('was cancelled');

    $used = inviteToken('u@example.com');
    $user = User::factory()->withWorkspace()->create(['email' => 'u@example.com']);
    app(AcceptInvitation::class)->handle($user, $used);
    $this->get(route('invitations.show', $used))->assertSee('already been used');
});

test('the landing page for a deleted workspace is treated as invalid', function () {
    $token = inviteToken('x@example.com');
    $this->ws->delete();

    $this->get(route('invitations.show', $token))->assertSee('isn’t valid');
});

/*
| Existing users
*/

test('an existing user accepts, joins with the invited role and switches to the workspace', function () {
    $token = inviteToken('existing@example.com', WorkspaceRole::Admin);
    $user = User::factory()->withWorkspace()->create(['email' => 'Existing@Example.com']);

    $this->actingAs($user)->post(route('invitations.accept', $token))->assertRedirect(route('dashboard'));

    expect(roleAt($user, $this->ws))->toBe(WorkspaceRole::Admin)
        ->and($user->fresh()->current_workspace_id)->toBe($this->ws->id)
        ->and(invitationStatus($this->ws))->toBe(InvitationStatus::Accepted);

    // And they can now see the workspace.
    $this->actingAs($user->fresh())->get(route('dashboard'))->assertOk()->assertSee('Acme');
});

test('a token cannot be used twice', function () {
    $token = inviteToken('existing@example.com');
    $user = User::factory()->withWorkspace()->create(['email' => 'existing@example.com']);

    app(AcceptInvitation::class)->handle($user, $token);

    expect(fn () => app(AcceptInvitation::class)->handle($user, $token))
        ->toThrow(fn (InvalidInvitation $e) => expect($e->reason)->toBe(InvalidInvitation::ACCEPTED));
    expect(WorkspaceMembership::where('workspace_id', $this->ws->id)->where('user_id', $user->id)->count())->toBe(1);
});

test('a different signed-in account cannot accept', function () {
    $token = inviteToken('intended@example.com');
    $other = User::factory()->withWorkspace()->create(['email' => 'someone-else@example.com']);

    $this->actingAs($other)->get(route('invitations.show', $token))->assertSee('i***@example.com')->assertSee('Log out');
    $this->actingAs($other)->post(route('invitations.accept', $token))->assertRedirect(route('invitations.show', $token));

    expect(roleAt($other, $this->ws))->toBeNull()
        ->and(invitationStatus($this->ws))->toBe(InvitationStatus::Pending);
});

test('an unverified account must verify first', function () {
    $token = inviteToken('unverified@example.com');
    $user = User::factory()->unverified()->create(['email' => 'unverified@example.com']);

    $this->actingAs($user)->post(route('invitations.accept', $token))->assertRedirect(route('verification.notice'));
    expect(fn () => app(AcceptInvitation::class)->handle($user, $token))->toThrow(InvalidInvitation::class);
    expect(roleAt($user, $this->ws))->toBeNull();
});

test('guests are sent to log in and come back to the invitation', function () {
    $token = inviteToken('existing@example.com');
    $user = User::factory()->withWorkspace()->create(['email' => 'existing@example.com']);

    $this->get(route('invitations.show', $token));
    $this->post(route('invitations.accept', $token))->assertRedirect(route('login'));

    $this->post(route('login.store'), ['email' => 'existing@example.com', 'password' => 'password'])
        ->assertRedirect(route('invitations.show', $token));
});

test('expired, revoked, resent-away and deleted-workspace tokens cannot be accepted', function () {
    $user = User::factory()->withWorkspace()->create(['email' => 'p@example.com']);

    $expired = inviteToken('p@example.com');
    $this->travel(8)->days();
    expect(fn () => app(AcceptInvitation::class)->handle($user, $expired))
        ->toThrow(fn (InvalidInvitation $e) => expect($e->reason)->toBe(InvalidInvitation::EXPIRED));
    $this->travelBack();

    $p2 = User::factory()->withWorkspace()->create(['email' => 'p2@example.com']);
    $first = app(InviteMember::class)->handle($this->owner, $this->ws, 'p2@example.com', WorkspaceRole::Member);
    app(ResendInvitation::class)->handle($this->owner, $this->ws, $first->invitation->id);
    expect(fn () => app(AcceptInvitation::class)->handle($p2, $first->plainToken))
        ->toThrow(fn (InvalidInvitation $e) => expect($e->reason)->toBe(InvalidInvitation::NOT_FOUND));

    $revoked = app(InviteMember::class)->handle($this->owner, $this->ws, 'q@example.com', WorkspaceRole::Member);
    app(RevokeInvitation::class)->handle($this->owner, $this->ws, $revoked->invitation->id);
    $q = User::factory()->withWorkspace()->create(['email' => 'q@example.com']);
    expect(fn () => app(AcceptInvitation::class)->handle($q, $revoked->plainToken))
        ->toThrow(fn (InvalidInvitation $e) => expect($e->reason)->toBe(InvalidInvitation::REVOKED));

    $gone = inviteToken('z@example.com');
    $z = User::factory()->withWorkspace()->create(['email' => 'z@example.com']);
    $this->ws->delete();
    expect(fn () => app(AcceptInvitation::class)->handle($z, $gone))
        ->toThrow(fn (InvalidInvitation $e) => expect($e->reason)->toBe(InvalidInvitation::WORKSPACE_GONE));

    foreach ([$user, $p2, $q, $z] as $u) {
        expect(roleAt($u, $this->ws))->toBeNull();
    }
});

test('accepting never touches another workspace', function () {
    $other = Workspace::factory()->create();
    $otherOwner = User::factory()->withWorkspace(WorkspaceRole::Owner, $other)->create();
    $token = inviteToken('joiner@example.com');
    $joiner = User::factory()->withWorkspace(WorkspaceRole::Member, $other)->create(['email' => 'joiner@example.com']);

    app(AcceptInvitation::class)->handle($joiner, $token);

    expect(roleAt($joiner, $this->ws))->toBe(WorkspaceRole::Member)
        ->and(roleAt($joiner, $other))->toBe(WorkspaceRole::Member)
        ->and(WorkspaceMembership::where('workspace_id', $other->id)->count())->toBe(2)
        ->and(roleAt($otherOwner, $other))->toBe(WorkspaceRole::Owner);
});

test('an already-member accepting closes the invitation without a duplicate membership', function () {
    $token = inviteToken('late@example.com');
    $user = User::factory()->withWorkspace(WorkspaceRole::Admin, $this->ws)->create(['email' => 'late@example.com']);

    app(AcceptInvitation::class)->handle($user, $token);

    expect(WorkspaceMembership::where('workspace_id', $this->ws->id)->where('user_id', $user->id)->count())->toBe(1)
        ->and(roleAt($user, $this->ws))->toBe(WorkspaceRole::Admin)
        ->and(invitationStatus($this->ws))->toBe(InvitationStatus::Accepted);
});

/*
| New users (registration through the invitation)
*/

test('a new user registers through the invitation: no personal workspace, joined, verified', function () {
    Event::fake([Registered::class]);
    $token = inviteToken('nina@example.com', WorkspaceRole::Admin);

    $this->get(route('register', ['invitation' => $token]))->assertOk()
        ->assertSee('You’re joining Acme')->assertSee('value="nina@example.com"', false);

    registerWith(['invitation' => $token, 'email' => 'NINA@example.com'])->assertSessionHasNoErrors();

    $nina = User::where('email', 'NINA@example.com')->orWhere('email', 'nina@example.com')->firstOrFail();

    expect($nina->hasVerifiedEmail())->toBeTrue()
        ->and($nina->memberships()->count())->toBe(1)
        ->and(roleAt($nina, $this->ws))->toBe(WorkspaceRole::Admin)
        ->and($nina->current_workspace_id)->toBe($this->ws->id)
        ->and(Workspace::count())->toBe(1)
        ->and(invitationStatus($this->ws))->toBe(InvitationStatus::Accepted);

    $this->get(route('dashboard'))->assertOk()->assertSee('Acme');
});

test('a guest who opens the link and then registers lands on the dashboard, not the used invitation', function () {
    $token = inviteToken('nina@example.com');

    $this->get(route('invitations.show', $token))->assertSee('data-test="register-to-accept"', false);
    registerWith(['invitation' => $token])->assertRedirect(route('dashboard', absolute: false));

    // Re-opening the link afterwards also goes straight to the workspace.
    $this->get(route('invitations.show', $token))->assertRedirect(route('dashboard'));
});

test('a mismatched email ignores the token: own workspace, not verified', function () {
    $token = inviteToken('nina@example.com');

    registerWith(['invitation' => $token, 'email' => 'imposter@example.com'])->assertSessionHasNoErrors();

    $user = User::where('email', 'imposter@example.com')->firstOrFail();
    expect($user->hasVerifiedEmail())->toBeFalse()
        ->and(roleAt($user, $this->ws))->toBeNull()
        ->and($user->currentWorkspace?->name)->toBe("Nina's Workspace")
        ->and(invitationStatus($this->ws))->toBe(InvitationStatus::Pending);
});

test('a tampered or invalid token never verifies an email', function (string $token) {
    registerWith(['invitation' => $token])->assertSessionHasNoErrors();

    $user = User::where('email', 'nina@example.com')->firstOrFail();
    expect($user->hasVerifiedEmail())->toBeFalse()
        ->and(roleAt($user, $this->ws))->toBeNull();
})->with(['made up' => [str_repeat('Z', 48)], 'garbage' => ['<x>']]);

test('an expired or revoked token falls back to normal registration', function () {
    $token = inviteToken('nina@example.com');
    $this->travel(8)->days();

    registerWith(['invitation' => $token])->assertSessionHasNoErrors();

    $user = User::where('email', 'nina@example.com')->firstOrFail();
    expect($user->hasVerifiedEmail())->toBeFalse()->and(roleAt($user, $this->ws))->toBeNull();
});

test('a failure while joining rolls back the whole registration', function () {
    $token = inviteToken('nina@example.com');

    // Force membership creation to fail after the user row was written.
    WorkspaceMembership::creating(fn () => throw new RuntimeException('boom'));

    $this->withoutExceptionHandling();
    expect(fn () => registerWith(['invitation' => $token]))->toThrow(RuntimeException::class);
    WorkspaceMembership::flushEventListeners();

    expect(User::where('email', 'nina@example.com')->exists())->toBeFalse()
        ->and(invitationStatus($this->ws))->toBe(InvitationStatus::Pending);
});

test('the registration page ignores a token that is not pending', function () {
    $token = inviteToken('nina@example.com');
    $this->travel(8)->days();

    $this->get(route('register', ['invitation' => $token]))->assertOk()->assertDontSee('You’re joining');
});

/*
| Token hygiene
*/

test('the invitation token is never flashed back into the session', function () {
    $token = inviteToken('nina@example.com');

    // A validation failure flashes old input; the token must not be in it.
    registerWith(['invitation' => $token, 'password_confirmation' => 'mismatch'])->assertSessionHasErrors('password');

    expect(session()->getOldInput('invitation'))->toBeNull()
        ->and(json_encode(session()->all()))->not->toContain($token);
});

test('invitation routes are throttled', function () {
    foreach (range(1, 30) as $i) {
        $this->get(route('invitations.show', str_repeat('a', 48)))->assertOk();
    }

    $this->get(route('invitations.show', str_repeat('a', 48)))->assertStatus(429);
});
