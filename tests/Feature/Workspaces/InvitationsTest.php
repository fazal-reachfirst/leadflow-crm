<?php

use App\Actions\Invitations\InviteMember;
use App\Actions\Invitations\ResendInvitation;
use App\Actions\Invitations\RevokeInvitation;
use App\Enums\InvitationStatus;
use App\Enums\WorkspaceRole;
use App\Exceptions\MissingWorkspaceContext;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceInvitation;
use App\Models\WorkspaceMembership;
use App\Notifications\WorkspaceInvitationNotification;
use App\Support\WorkspaceContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

function inviteAs(User $user, Workspace $ws, string $email, WorkspaceRole $role = WorkspaceRole::Member)
{
    return app(InviteMember::class)->handle($user, $ws, $email, $role);
}

/**
 * All invitations in a workspace, read inside its context (tenant-scoped).
 */
function invitationsIn(Workspace $ws)
{
    return app(WorkspaceContext::class)->runAs($ws, fn () => WorkspaceInvitation::query()->orderBy('id')->get());
}

function invitePage(User $user, Workspace $ws)
{
    app(WorkspaceContext::class)->set($ws);

    return Livewire::actingAs($user)->test('pages::workspace.members');
}

beforeEach(function () {
    Notification::fake();

    $this->ws = Workspace::factory()->create(['name' => 'Acme']);
    $this->owner = User::factory()->withWorkspace(WorkspaceRole::Owner, $this->ws)->create(['name' => 'Olivia']);
    $this->admin = User::factory()->withWorkspace(WorkspaceRole::Admin, $this->ws)->create();
    $this->member = User::factory()->withWorkspace(WorkspaceRole::Member, $this->ws)->create();
});

/*
| Authorization (§3)
*/

test('invitation roles follow the matrix', function (string $who, WorkspaceRole $role, bool $allowed) {
    $attempt = fn () => inviteAs($this->{$who}, $this->ws, 'new@example.com', $role);

    if ($allowed) {
        expect($attempt()->invitation->role)->toBe($role);
    } else {
        expect($attempt)->toThrow(AuthorizationException::class);
        expect(invitationsIn($this->ws))->toHaveCount(0);
    }
})->with([
    'owner invites admin' => ['owner', WorkspaceRole::Admin, true],
    'owner invites member' => ['owner', WorkspaceRole::Member, true],
    'owner cannot invite owner' => ['owner', WorkspaceRole::Owner, false],
    'admin invites member' => ['admin', WorkspaceRole::Member, true],
    'admin cannot invite admin' => ['admin', WorkspaceRole::Admin, false],
    'admin cannot invite owner' => ['admin', WorkspaceRole::Owner, false],
    'member cannot invite' => ['member', WorkspaceRole::Member, false],
]);

test('a non-member cannot invite into a workspace', function () {
    $outsider = User::factory()->withWorkspace()->create();

    inviteAs($outsider, $this->ws, 'x@example.com');
})->throws(AuthorizationException::class);

/*
| Creating
*/

test('an invitation stores only a token hash, normalises the email and is emailed', function () {
    $sent = inviteAs($this->owner, $this->ws, '  New.Person@Example.COM ');
    $inv = invitationsIn($this->ws)->first();

    expect($inv->email)->toBe('new.person@example.com')
        ->and($inv->pending_email)->toBe('new.person@example.com')
        ->and($inv->token_hash)->toBe(hash('sha256', $sent->plainToken))
        ->and($inv->status())->toBe(InvitationStatus::Pending)
        ->and($inv->invited_by)->toBe($this->owner->id)
        ->and($inv->expires_at->between(now()->addDays(7)->subMinute(), now()->addDays(7)->addMinute()))->toBeTrue()
        ->and($sent->url())->toEndWith('/invitations/'.$sent->plainToken);

    // The plain token is nowhere in the database.
    $dump = json_encode(DB::table('workspace_invitations')->get());
    expect($dump)->not->toContain($sent->plainToken)
        ->and(strlen($sent->plainToken))->toBe(48)
        ->and($inv->toArray())->not->toHaveKey('token_hash');

    Notification::assertSentTo(
        new AnonymousNotifiable,
        WorkspaceInvitationNotification::class,
        fn ($n, $channels, $notifiable) => $notifiable->routes['mail'] === 'new.person@example.com'
            && $n->url === $sent->url()
            && $n->workspaceName === 'Acme'
            && $n->inviterName === 'Olivia'
            && $n->role === WorkspaceRole::Member,
    );
});

test('invalid emails are rejected', function (string $email) {
    expect(fn () => inviteAs($this->owner, $this->ws, $email))->toThrow(ValidationException::class);
})->with(['empty' => [''], 'not an email' => ['nope'], 'too long' => [str_repeat('a', 250).'@x.com']]);

test('an existing member cannot be invited', function () {
    expect(fn () => inviteAs($this->owner, $this->ws, strtoupper($this->member->email)))->toThrow(ValidationException::class);
    expect(invitationsIn($this->ws))->toHaveCount(0);
});

test('a second pending invitation for the same email is rejected', function () {
    inviteAs($this->owner, $this->ws, 'dup@example.com');

    expect(fn () => inviteAs($this->admin, $this->ws, 'DUP@example.com'))->toThrow(ValidationException::class);
    expect(invitationsIn($this->ws))->toHaveCount(1);
});

test('the unique index backs up the duplicate check', function () {
    app(WorkspaceContext::class)->runAs($this->ws, function () {
        WorkspaceInvitation::factory()->create(['email' => 'race@example.com', 'pending_email' => 'race@example.com']);

        expect(fn () => WorkspaceInvitation::factory()->create(['email' => 'race@example.com', 'pending_email' => 'race@example.com']))
            ->toThrow(UniqueConstraintViolationException::class);
    });
});

test('the same email can be invited to two different workspaces', function () {
    $other = Workspace::factory()->create();
    $otherOwner = User::factory()->withWorkspace(WorkspaceRole::Owner, $other)->create();

    inviteAs($this->owner, $this->ws, 'both@example.com');
    inviteAs($otherOwner, $other, 'both@example.com');

    expect(invitationsIn($this->ws))->toHaveCount(1)->and(invitationsIn($other))->toHaveCount(1);
});

test('an expired invitation is closed and the person can be invited again', function () {
    $old = app(WorkspaceContext::class)->runAs($this->ws, fn () => WorkspaceInvitation::factory()->expired()->create(['email' => 'late@example.com']));

    inviteAs($this->owner, $this->ws, 'late@example.com');

    $all = invitationsIn($this->ws);
    expect($all)->toHaveCount(2)
        ->and($all->firstWhere('id', $old->id)->pending_email)->toBeNull()
        ->and($all->firstWhere('id', $old->id)->status())->toBe(InvitationStatus::Expired)
        ->and($all->last()->status())->toBe(InvitationStatus::Pending);
});

test('invitations are rate limited per inviter', function () {
    foreach (range(1, InviteMember::PER_INVITER_PER_HOUR) as $i) {
        inviteAs($this->owner, $this->ws, "p{$i}@example.com");
    }

    expect(fn () => inviteAs($this->owner, $this->ws, 'one-too-many@example.com'))->toThrow(ValidationException::class);
});

test('a failing email still creates the invitation and reports it', function () {
    Notification::swap(new class
    {
        public function __call($m, $a)
        {
            throw new RuntimeException('SMTP down');
        }
    });

    $sent = inviteAs($this->owner, $this->ws, 'nomail@example.com');

    expect($sent->emailSent)->toBeFalse()
        ->and(invitationsIn($this->ws)->first()->status())->toBe(InvitationStatus::Pending);
});

/*
| Resend / revoke
*/

test('resend rotates the token and renews the expiry', function () {
    $first = inviteAs($this->owner, $this->ws, 'again@example.com');
    $this->travel(2)->days();

    $second = app(ResendInvitation::class)->handle($this->owner, $this->ws, $first->invitation->id);
    $inv = invitationsIn($this->ws)->first();

    expect($second->plainToken)->not->toBe($first->plainToken)
        ->and($inv->token_hash)->toBe(hash('sha256', $second->plainToken))
        ->and($inv->token_hash)->not->toBe(hash('sha256', $first->plainToken))
        ->and($inv->send_count)->toBe(2)
        ->and($inv->expires_at->isAfter(now()->addDays(6)))->toBeTrue();
});

test('resend can renew an expired-but-open invitation', function () {
    $inv = app(WorkspaceContext::class)->runAs($this->ws, fn () => WorkspaceInvitation::factory()->expired()->create());

    app(ResendInvitation::class)->handle($this->owner, $this->ws, $inv->id);

    expect(invitationsIn($this->ws)->first()->status())->toBe(InvitationStatus::Pending);
});

test('resend is limited to once a minute per invitation', function () {
    $sent = inviteAs($this->owner, $this->ws, 'quick@example.com');
    app(ResendInvitation::class)->handle($this->owner, $this->ws, $sent->invitation->id);

    expect(fn () => app(ResendInvitation::class)->handle($this->owner, $this->ws, $sent->invitation->id))->toThrow(ValidationException::class);
});

test('revoke closes the invitation and frees the email', function () {
    $sent = inviteAs($this->owner, $this->ws, 'bye@example.com');

    app(RevokeInvitation::class)->handle($this->owner, $this->ws, $sent->invitation->id);
    $inv = invitationsIn($this->ws)->first();

    expect($inv->status())->toBe(InvitationStatus::Revoked)->and($inv->pending_email)->toBeNull();

    // Revoked invitations can't be resent or revoked again, but the email can be re-invited.
    expect(fn () => app(ResendInvitation::class)->handle($this->owner, $this->ws, $inv->id))->toThrow(ValidationException::class);
    expect(fn () => app(RevokeInvitation::class)->handle($this->owner, $this->ws, $inv->id))->toThrow(ValidationException::class);
    inviteAs($this->owner, $this->ws, 'bye@example.com');
    expect(invitationsIn($this->ws))->toHaveCount(2);
});

test('admins can manage only member invitations', function () {
    $adminInvite = inviteAs($this->owner, $this->ws, 'boss@example.com', WorkspaceRole::Admin)->invitation;
    $memberInvite = inviteAs($this->owner, $this->ws, 'staff@example.com')->invitation;

    expect(fn () => app(RevokeInvitation::class)->handle($this->admin, $this->ws, $adminInvite->id))->toThrow(AuthorizationException::class);
    expect(fn () => app(ResendInvitation::class)->handle($this->admin, $this->ws, $adminInvite->id))->toThrow(AuthorizationException::class);

    app(RevokeInvitation::class)->handle($this->admin, $this->ws, $memberInvite->id);
    expect(invitationsIn($this->ws)->firstWhere('id', $memberInvite->id)->status())->toBe(InvitationStatus::Revoked);
});

test('authorization is re-checked inside the lock: a demoted admin is refused', function () {
    $invite = inviteAs($this->owner, $this->ws, 'staff@example.com')->invitation;

    // Between page load and submit, the admin is demoted to Member.
    WorkspaceMembership::query()->where('user_id', $this->admin->id)->update(['role' => 'member']);

    expect(fn () => app(RevokeInvitation::class)->handle($this->admin, $this->ws, $invite->id))->toThrow(AuthorizationException::class);
    expect(invitationsIn($this->ws)->first()->status())->toBe(InvitationStatus::Pending);
});

test('another workspace\'s invitation id is not found', function () {
    $other = Workspace::factory()->create();
    $foreign = app(WorkspaceContext::class)->runAs($other, fn () => WorkspaceInvitation::factory()->create());

    expect(fn () => app(RevokeInvitation::class)->handle($this->owner, $this->ws, $foreign->id))->toThrow(ModelNotFoundException::class);
    expect(fn () => app(ResendInvitation::class)->handle($this->owner, $this->ws, $foreign->id))->toThrow(ModelNotFoundException::class);
    expect(invitationsIn($other)->first()->status())->toBe(InvitationStatus::Pending);
});

/*
| Team page
*/

test('owners and admins see the invite button; members do not', function () {
    invitePage($this->owner, $this->ws)->assertSeeHtml('data-test="open-invite"');
    invitePage($this->admin, $this->ws)->assertSeeHtml('data-test="open-invite"');
    invitePage($this->member, $this->ws)->assertDontSeeHtml('data-test="open-invite"')->call('openInvite')->assertForbidden();
});

test('inviting from the page shows the link once and never puts the token in the snapshot', function () {
    $page = invitePage($this->owner, $this->ws)
        ->set('inviteEmail', 'friend@example.com')
        ->set('inviteRole', 'admin')
        ->call('invite')
        ->assertHasNoErrors()
        ->assertSeeHtml('data-test="invite-link"');

    $inv = invitationsIn($this->ws)->first();
    expect($inv->role)->toBe(WorkspaceRole::Admin);

    // The rendered HTML carries a link whose token hashes to the stored hash...
    preg_match('#/invitations/([A-Za-z0-9]{48})#', $page->html(), $m);
    expect(hash('sha256', $m[1] ?? ''))->toBe($inv->token_hash);

    // ...but the token is never stored in Livewire's snapshot (state sent back on every request).
    expect(json_encode($page->snapshot))->not->toContain($m[1]);

    // On the next request the one-time link is gone.
    $page->call('$refresh')->assertDontSeeHtml('data-test="invite-link"');
});

test('admins cannot invite admins through the page', function () {
    invitePage($this->admin, $this->ws)
        ->set('inviteEmail', 'x@example.com')->set('inviteRole', 'admin')
        ->call('invite')->assertForbidden();

    invitePage($this->admin, $this->ws)
        ->set('inviteEmail', 'x@example.com')->set('inviteRole', 'owner')
        ->call('invite')->assertHasErrors('inviteRole');

    expect(invitationsIn($this->ws))->toHaveCount(0);
});

test('duplicate and member errors are shown on the email field', function () {
    invitePage($this->owner, $this->ws)->set('inviteEmail', $this->member->email)->call('invite')->assertHasErrors('inviteEmail');
});

test('the pending list shows open invitations to owners and admins only', function () {
    inviteAs($this->owner, $this->ws, 'listed@example.com');
    app(WorkspaceContext::class)->runAs($this->ws, fn () => WorkspaceInvitation::factory()->revoked()->create(['email' => 'gone@example.com']));

    invitePage($this->owner, $this->ws)->assertSee('listed@example.com')->assertDontSee('gone@example.com');
    invitePage($this->admin, $this->ws)->assertSee('listed@example.com');
    invitePage($this->member, $this->ws)->assertDontSee('listed@example.com');
});

test('resend and revoke work from the page and respect the matrix', function () {
    $adminInvite = inviteAs($this->owner, $this->ws, 'boss@example.com', WorkspaceRole::Admin)->invitation;

    invitePage($this->admin, $this->ws)
        ->assertDontSeeHtml('data-test="revoke-'.$adminInvite->id.'"')
        ->call('revoke', $adminInvite->id)->assertForbidden();

    invitePage($this->owner, $this->ws)->call('resend', $adminInvite->id)->assertSeeHtml('data-test="invite-link"');
    invitePage($this->owner, $this->ws)->call('revoke', $adminInvite->id);

    expect(invitationsIn($this->ws)->first()->status())->toBe(InvitationStatus::Revoked);
});

test('the page cannot touch another workspace\'s invitation', function () {
    $other = Workspace::factory()->create();
    $foreign = app(WorkspaceContext::class)->runAs($other, fn () => WorkspaceInvitation::factory()->create());

    invitePage($this->owner, $this->ws)->call('revoke', $foreign->id)->assertNotFound();
    invitePage($this->owner, $this->ws)->call('resend', $foreign->id)->assertNotFound();
});

test('invitation queries without a workspace context fail closed', function () {
    WorkspaceInvitation::query()->count();
})->throws(MissingWorkspaceContext::class);
