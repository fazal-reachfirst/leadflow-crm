<?php

use App\Enums\WorkspaceRole;
use App\Exceptions\InvalidInvitation;
use App\Exceptions\LastOwnerException;
use App\Exceptions\OwnershipTransferRequired;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceInvitation;
use App\Models\WorkspaceMembership;
use App\Support\WorkspaceContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;

/*
| Owner invariant under real concurrent transactions (milestone-3-plan Step 8,
| M2 §9.9). Each job runs in its own process and MySQL connection; race()
| releases them together while all are blocked on the workspace row lock.
| Every test asserts the workspace keeps at least one Owner.
*/

function memberIn(Workspace $ws, WorkspaceRole $role): User
{
    return User::factory()->withWorkspace($role, $ws)->create();
}

function membershipOf(User $user, Workspace $ws): WorkspaceMembership
{
    return WorkspaceMembership::query()->where('user_id', $user->id)->where('workspace_id', $ws->id)->firstOrFail();
}

function roleOf(User $user, Workspace $ws): ?WorkspaceRole
{
    return WorkspaceMembership::query()->where('user_id', $user->id)->where('workspace_id', $ws->id)->first()?->role;
}

test('two Owners leaving at the same time: exactly one leaves', function () {
    $ws = Workspace::factory()->create();
    $a = memberIn($ws, WorkspaceRole::Owner);
    $b = memberIn($ws, WorkspaceRole::Owner);
    memberIn($ws, WorkspaceRole::Admin);

    $results = $this->race($ws, [
        ['leave', ['user' => $a->id, 'workspace' => $ws->id]],
        ['leave', ['user' => $b->id, 'workspace' => $ws->id]],
    ]);

    $this->assertExactlyOneWins($results, LastOwnerException::class);
    expect($this->ownerCount($ws))->toBe(1);
});

test('two Owners removing each other: exactly one removal happens', function () {
    $ws = Workspace::factory()->create();
    $a = memberIn($ws, WorkspaceRole::Owner);
    $b = memberIn($ws, WorkspaceRole::Owner);
    memberIn($ws, WorkspaceRole::Member);

    $results = $this->race($ws, [
        ['remove', ['actor' => $a->id, 'target' => membershipOf($b, $ws)->id]],
        ['remove', ['actor' => $b->id, 'target' => membershipOf($a, $ws)->id]],
    ]);

    // The loser's own membership is gone by the time it gets the lock.
    $winner = $this->assertExactlyOneWins($results, [AuthorizationException::class, ModelNotFoundException::class, LastOwnerException::class]);

    expect($this->ownerCount($ws))->toBe(1)
        ->and(roleOf($winner === 0 ? $a : $b, $ws))->toBe(WorkspaceRole::Owner)
        ->and(roleOf($winner === 0 ? $b : $a, $ws))->toBeNull();
});

test('two Owners demoting each other: exactly one demotion happens', function () {
    $ws = Workspace::factory()->create();
    $a = memberIn($ws, WorkspaceRole::Owner);
    $b = memberIn($ws, WorkspaceRole::Owner);

    $results = $this->race($ws, [
        ['change-role', ['actor' => $a->id, 'target' => membershipOf($b, $ws)->id, 'role' => WorkspaceRole::Admin->value]],
        ['change-role', ['actor' => $b->id, 'target' => membershipOf($a, $ws)->id, 'role' => WorkspaceRole::Admin->value]],
    ]);

    // The loser is an Admin by then and may not manage an Owner.
    $winner = $this->assertExactlyOneWins($results, [AuthorizationException::class, LastOwnerException::class]);

    expect($this->ownerCount($ws))->toBe(1)
        ->and(roleOf($winner === 0 ? $a : $b, $ws))->toBe(WorkspaceRole::Owner)
        ->and(roleOf($winner === 0 ? $b : $a, $ws))->toBe(WorkspaceRole::Admin);
});

test('two transfers from the same Owner (two tabs): exactly one succeeds', function () {
    $ws = Workspace::factory()->create();
    $owner = memberIn($ws, WorkspaceRole::Owner);
    $m1 = memberIn($ws, WorkspaceRole::Member);
    $m2 = memberIn($ws, WorkspaceRole::Member);

    $results = $this->race($ws, [
        ['transfer', ['actor' => $owner->id, 'workspace' => $ws->id, 'recipient' => membershipOf($m1, $ws)->id, 'password' => 'password']],
        ['transfer', ['actor' => $owner->id, 'workspace' => $ws->id, 'recipient' => membershipOf($m2, $ws)->id, 'password' => 'password']],
    ]);

    // After the first transfer the actor is an Admin and can no longer transfer.
    $winner = $this->assertExactlyOneWins($results, AuthorizationException::class);

    expect($this->ownerCount($ws))->toBe(1)
        ->and(roleOf($owner, $ws))->toBe(WorkspaceRole::Admin)
        ->and(roleOf($winner === 0 ? $m1 : $m2, $ws))->toBe(WorkspaceRole::Owner)
        ->and(roleOf($winner === 0 ? $m2 : $m1, $ws))->toBe(WorkspaceRole::Member);
});

test('a transfer racing the recipient deleting their account never leaves the workspace Owner-less', function () {
    $ws = Workspace::factory()->create();
    $owner = memberIn($ws, WorkspaceRole::Owner);
    $recipient = memberIn($ws, WorkspaceRole::Member);

    $results = $this->race($ws, [
        ['transfer', ['actor' => $owner->id, 'workspace' => $ws->id, 'recipient' => membershipOf($recipient, $ws)->id, 'password' => 'password']],
        ['delete-account', ['user' => $recipient->id]],
    ]);

    $winner = $this->assertExactlyOneWins($results, [ModelNotFoundException::class, OwnershipTransferRequired::class]);

    if ($winner === 0) {
        // Transfer first: the recipient is now the last Owner, so deletion is blocked.
        expect($results[1]['exception'])->toBe(OwnershipTransferRequired::class)
            ->and(User::query()->whereKey($recipient->id)->exists())->toBeTrue()
            ->and(roleOf($recipient, $ws))->toBe(WorkspaceRole::Owner)
            ->and(roleOf($owner, $ws))->toBe(WorkspaceRole::Admin);
    } else {
        // Deletion first: the recipient is gone and the transfer finds no one.
        expect($results[0]['exception'])->toBe(ModelNotFoundException::class)
            ->and(User::query()->whereKey($recipient->id)->exists())->toBeFalse()
            ->and(roleOf($owner, $ws))->toBe(WorkspaceRole::Owner);
    }

    expect($this->ownerCount($ws))->toBe(1);
});

test('the same invitation accepted twice at once creates one membership', function () {
    $ws = Workspace::factory()->create();
    memberIn($ws, WorkspaceRole::Owner);
    $invitee = User::factory()->create(['email' => 'nina@example.com']);
    $token = Str::random(48);

    app(WorkspaceContext::class)->runAs($ws, fn () => WorkspaceInvitation::factory()
        ->withToken($token)
        ->create(['email' => 'nina@example.com', 'pending_email' => 'nina@example.com']));

    $results = $this->race($ws, [
        ['accept', ['user' => $invitee->id, 'token' => $token]],
        ['accept', ['user' => $invitee->id, 'token' => $token]],
    ]);

    $this->assertExactlyOneWins($results, InvalidInvitation::class);

    expect(WorkspaceMembership::query()->where('workspace_id', $ws->id)->where('user_id', $invitee->id)->count())->toBe(1)
        ->and(app(WorkspaceContext::class)->runAs($ws, fn () => WorkspaceInvitation::query()->sole()->accepted_at))->not->toBeNull()
        ->and($this->ownerCount($ws))->toBe(1);
});

test('actions spanning several workspaces lock in one order and never deadlock', function () {
    // Two workspaces; X and Y belong to both, joining the higher-id workspace
    // first, so any code that locked in membership order would invert.
    $low = Workspace::factory()->create();
    $high = Workspace::factory()->create();

    $ownerLow = memberIn($low, WorkspaceRole::Owner);
    $ownerHigh = memberIn($high, WorkspaceRole::Owner);
    $z = memberIn($low, WorkspaceRole::Member);

    $x = User::factory()->withWorkspace(WorkspaceRole::Member, $high)->create();
    WorkspaceMembership::factory()->for($x)->for($low)->role(WorkspaceRole::Admin)->create();

    $y = User::factory()->withWorkspace(WorkspaceRole::Admin, $high)->create();
    WorkspaceMembership::factory()->for($y)->for($low)->role(WorkspaceRole::Member)->create();

    // Every job's first lock is the LOW workspace, so all three queue on the
    // gate; once released, the account deletions go on to lock HIGH while the
    // others wait on LOW. Inconsistent ordering anywhere would deadlock here
    // (MySQL error 1213) instead of completing.
    $results = $this->race($low, [
        ['delete-account', ['user' => $x->id]],
        ['delete-account', ['user' => $y->id]],
        ['change-role', ['actor' => $ownerLow->id, 'target' => membershipOf($z, $low)->id, 'role' => WorkspaceRole::Admin->value]],
    ]);

    foreach ($results as $result) {
        expect($result['ok'])->toBeTrue('A job failed: '.json_encode($result));
    }

    expect(User::query()->whereKey([$x->id, $y->id])->exists())->toBeFalse()
        ->and(roleOf($z, $low))->toBe(WorkspaceRole::Admin)
        ->and(roleOf($ownerLow, $low))->toBe(WorkspaceRole::Owner)
        ->and(roleOf($ownerHigh, $high))->toBe(WorkspaceRole::Owner)
        ->and($this->ownerCount($low))->toBe(1)
        ->and($this->ownerCount($high))->toBe(1);
});
