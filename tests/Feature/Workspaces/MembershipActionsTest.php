<?php

use App\Actions\Users\DeleteUserAccount;
use App\Actions\Workspaces\ChangeMemberRole;
use App\Actions\Workspaces\LeaveWorkspace;
use App\Actions\Workspaces\RemoveMember;
use App\Actions\Workspaces\TransferOwnership;
use App\Enums\LeadStatus;
use App\Enums\WorkspaceRole;
use App\Exceptions\LastOwnerException;
use App\Exceptions\OwnershipTransferRequired;
use App\Models\Activity;
use App\Models\Lead;
use App\Models\Task;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMembership;
use App\Support\WorkspaceContext;
use App\Support\WorkspaceOwnership;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/*
| Helpers
*/

/**
 * Route the `audit` log channel to a fresh temp file and return its path.
 */
function captureAudit(): string
{
    $path = tempnam(sys_get_temp_dir(), 'audit');
    config(['logging.channels.audit' => ['driver' => 'single', 'path' => $path, 'level' => 'info']]);
    app('log')->forgetChannel('audit');

    return $path;
}

/**
 * @return list<array<string, mixed>>
 */
function auditEntries(string $path): array
{
    $entries = [];
    foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        // Each line ends with the event context JSON, then Laravel Context JSON; take the first.
        if (preg_match('/\{[^{}]*\}/', $line, $m)) {
            $entries[] = json_decode($m[0], true);
        }
    }

    return $entries;
}

/**
 * A member of $workspace with the given role.
 */
function memberOf(Workspace $workspace, WorkspaceRole $role, array $attributes = []): User
{
    return User::factory()->withWorkspace($role, $workspace)->create($attributes);
}

function membershipOf(User $user, Workspace $workspace): WorkspaceMembership
{
    return WorkspaceMembership::query()->where('user_id', $user->id)->where('workspace_id', $workspace->id)->firstOrFail();
}

function roleOf(User $user, Workspace $workspace): ?WorkspaceRole
{
    return WorkspaceMembership::query()->where('user_id', $user->id)->where('workspace_id', $workspace->id)->first()?->role;
}

beforeEach(function () {
    $this->ws = Workspace::factory()->create();
    $this->owner = memberOf($this->ws, WorkspaceRole::Owner);
});

/*
| ChangeMemberRole — the role matrix (§3)
*/

test('role changes follow the approved matrix', function (WorkspaceRole $actorRole, WorkspaceRole $targetRole, WorkspaceRole $newRole, bool $allowed) {
    $actor = $actorRole === WorkspaceRole::Owner ? $this->owner : memberOf($this->ws, $actorRole);
    $target = memberOf($this->ws, $targetRole);

    // The policy (UI feedback) must agree with the action (locked re-check).
    expect(Gate::forUser($actor)->allows('changeRole', [$this->ws, membershipOf($target, $this->ws), $newRole]))->toBe($allowed);

    $attempt = fn () => app(ChangeMemberRole::class)->handle($actor, membershipOf($target, $this->ws), $newRole, 'password');

    if ($allowed) {
        $attempt();
        expect(roleOf($target, $this->ws))->toBe($newRole);
    } else {
        expect($attempt)->toThrow(AuthorizationException::class);
        expect(roleOf($target, $this->ws))->toBe($targetRole);
    }

    // The policy agrees with the action.
})->with([
    'owner promotes member to admin' => [WorkspaceRole::Owner, WorkspaceRole::Member, WorkspaceRole::Admin, true],
    'owner promotes member to owner' => [WorkspaceRole::Owner, WorkspaceRole::Member, WorkspaceRole::Owner, true],
    'owner demotes admin to member' => [WorkspaceRole::Owner, WorkspaceRole::Admin, WorkspaceRole::Member, true],
    'owner demotes co-owner' => [WorkspaceRole::Owner, WorkspaceRole::Owner, WorkspaceRole::Admin, true],
    'admin cannot promote member to admin' => [WorkspaceRole::Admin, WorkspaceRole::Member, WorkspaceRole::Admin, false],
    'admin cannot promote member to owner' => [WorkspaceRole::Admin, WorkspaceRole::Member, WorkspaceRole::Owner, false],
    'admin cannot change an admin' => [WorkspaceRole::Admin, WorkspaceRole::Admin, WorkspaceRole::Member, false],
    'admin cannot change an owner' => [WorkspaceRole::Admin, WorkspaceRole::Owner, WorkspaceRole::Admin, false],
    'member cannot change anyone' => [WorkspaceRole::Member, WorkspaceRole::Member, WorkspaceRole::Admin, false],
]);

test('nobody can change their own role through ChangeMemberRole', function () {
    app(ChangeMemberRole::class)->handle($this->owner, membershipOf($this->owner, $this->ws), WorkspaceRole::Admin);
})->throws(AuthorizationException::class);

test('promoting to owner requires the actor\'s correct password', function (?string $password) {
    $member = memberOf($this->ws, WorkspaceRole::Member);

    expect(fn () => app(ChangeMemberRole::class)->handle($this->owner, membershipOf($member, $this->ws), WorkspaceRole::Owner, $password))
        ->toThrow(ValidationException::class);

    expect(roleOf($member, $this->ws))->toBe(WorkspaceRole::Member);
})->with(['wrong' => ['not-the-password'], 'missing' => [null], 'empty' => ['']]);

test('non-owner role changes do not need a password', function () {
    $member = memberOf($this->ws, WorkspaceRole::Member);

    app(ChangeMemberRole::class)->handle($this->owner, membershipOf($member, $this->ws), WorkspaceRole::Admin);

    expect(roleOf($member, $this->ws))->toBe(WorkspaceRole::Admin);
});

test('demoting a co-owner always leaves the acting owner, and the last owner cannot demote themselves', function () {
    $coOwner = memberOf($this->ws, WorkspaceRole::Owner);

    app(ChangeMemberRole::class)->handle($coOwner, membershipOf($this->owner, $this->ws), WorkspaceRole::Admin);

    expect(roleOf($this->owner, $this->ws))->toBe(WorkspaceRole::Admin)
        ->and(roleOf($coOwner, $this->ws))->toBe(WorkspaceRole::Owner);

    // $coOwner is now the only Owner. Self-demotion is not possible here (use transfer).
    expect(fn () => app(ChangeMemberRole::class)->handle($coOwner, membershipOf($coOwner, $this->ws), WorkspaceRole::Admin))
        ->toThrow(AuthorizationException::class);
    expect(roleOf($coOwner, $this->ws))->toBe(WorkspaceRole::Owner);
});

test('demoting an owner that would leave zero owners throws LastOwnerException', function () {
    // Simulate the invariant check directly on locked rows: one Owner, demoted.
    expect(fn () => DB::transaction(function () {
        ['workspaces' => $w, 'memberships' => $m] = app(WorkspaceOwnership::class)->lock([$this->ws->id]);
        app(WorkspaceOwnership::class)->assertOwnerRemains($w->get($this->ws->id), $m->get($this->ws->id), fn () => WorkspaceRole::Admin);
    }))->toThrow(LastOwnerException::class);
});

test('a membership id from another workspace cannot be changed', function () {
    $other = Workspace::factory()->create();
    $stranger = memberOf($other, WorkspaceRole::Member);

    app(ChangeMemberRole::class)->handle($this->owner, membershipOf($stranger, $other), WorkspaceRole::Admin);
})->throws(AuthorizationException::class);

/*
| RemoveMember
*/

test('member removal follows the matrix', function (WorkspaceRole $actorRole, WorkspaceRole $targetRole, bool $allowed) {
    $actor = $actorRole === WorkspaceRole::Owner ? $this->owner : memberOf($this->ws, $actorRole);
    $target = memberOf($this->ws, $targetRole);

    $attempt = fn () => app(RemoveMember::class)->handle($actor, membershipOf($target, $this->ws));

    if ($allowed) {
        $attempt();
        expect(roleOf($target, $this->ws))->toBeNull();
    } else {
        expect($attempt)->toThrow(AuthorizationException::class);
        expect(roleOf($target, $this->ws))->toBe($targetRole);
    }
})->with([
    'owner removes member' => [WorkspaceRole::Owner, WorkspaceRole::Member, true],
    'owner removes admin' => [WorkspaceRole::Owner, WorkspaceRole::Admin, true],
    'owner removes co-owner' => [WorkspaceRole::Owner, WorkspaceRole::Owner, true],
    'admin removes member' => [WorkspaceRole::Admin, WorkspaceRole::Member, true],
    'admin cannot remove admin' => [WorkspaceRole::Admin, WorkspaceRole::Admin, false],
    'admin cannot remove owner' => [WorkspaceRole::Admin, WorkspaceRole::Owner, false],
    'member cannot remove member' => [WorkspaceRole::Member, WorkspaceRole::Member, false],
]);

test('nobody removes themselves through RemoveMember', function () {
    app(RemoveMember::class)->handle($this->owner, membershipOf($this->owner, $this->ws));
})->throws(AuthorizationException::class);

test('removal unassigns only open work in that workspace and keeps history', function () {
    $member = memberOf($this->ws, WorkspaceRole::Member);
    $member->forceFill(['current_workspace_id' => $this->ws->id])->save();

    // The same user also belongs to another workspace with their own assignments.
    $other = Workspace::factory()->create();
    WorkspaceMembership::factory()->for($member)->for($other)->member()->create();

    $ctx = app(WorkspaceContext::class);
    [$openLead, $wonLead, $openTask, $doneTask] = $ctx->runAs($this->ws, fn () => [
        Lead::factory()->create(['assigned_to' => $member->id, 'status' => LeadStatus::Qualified]),
        Lead::factory()->create(['assigned_to' => $member->id, 'status' => LeadStatus::Won]),
        Task::factory()->create(['assigned_to' => $member->id]),
        Task::factory()->create(['assigned_to' => $member->id, 'completed_at' => now()]),
    ]);
    [$otherLead, $otherTask] = $ctx->runAs($other, fn () => [
        Lead::factory()->create(['assigned_to' => $member->id]),
        Task::factory()->create(['assigned_to' => $member->id]),
    ]);
    $historyBefore = DB::table('activities')->count();

    app(RemoveMember::class)->handle($this->owner, membershipOf($member, $this->ws));

    $ctx->runAs($this->ws, function () use ($openLead, $wonLead, $openTask, $doneTask, $member) {
        expect(Lead::find($openLead->id)->assigned_to)->toBeNull()
            ->and(Lead::find($wonLead->id)->assigned_to)->toBe($member->id)
            ->and(Task::find($openTask->id)->assigned_to)->toBeNull()
            ->and(Task::find($doneTask->id)->assigned_to)->toBe($member->id)
            ->and(Activity::query()->where('lead_id', $openLead->id)->latest('id')->value('description'))
            ->toContain('is no longer a member');
    });
    $ctx->runAs($other, function () use ($otherLead, $otherTask, $member) {
        expect(Lead::find($otherLead->id)->assigned_to)->toBe($member->id)
            ->and(Task::find($otherTask->id)->assigned_to)->toBe($member->id);
    });

    // History is only added to (one unassignment note), never removed.
    expect(DB::table('activities')->count())->toBe($historyBefore + 1)
        ->and($member->fresh()->current_workspace_id)->toBeNull()
        ->and(roleOf($member, $other))->toBe(WorkspaceRole::Member);
});

test('a failed removal rolls back everything', function () {
    $member = memberOf($this->ws, WorkspaceRole::Member);
    $lead = app(WorkspaceContext::class)->runAs($this->ws, fn () => Lead::factory()->create(['assigned_to' => $member->id]));

    // Force a failure after clean-up but before commit.
    WorkspaceMembership::deleting(function () {
        throw new RuntimeException('boom');
    });

    expect(fn () => app(RemoveMember::class)->handle($this->owner, membershipOf($member, $this->ws)))->toThrow(RuntimeException::class);

    WorkspaceMembership::flushEventListeners();
    expect(roleOf($member, $this->ws))->toBe(WorkspaceRole::Member)
        ->and(app(WorkspaceContext::class)->runAs($this->ws, fn () => Lead::find($lead->id)->assigned_to))->toBe($member->id);
});

/*
| LeaveWorkspace
*/

test('members and admins can leave', function (WorkspaceRole $role) {
    $user = memberOf($this->ws, $role);

    app(LeaveWorkspace::class)->handle($user, $this->ws);

    expect(roleOf($user, $this->ws))->toBeNull();
})->with([WorkspaceRole::Member, WorkspaceRole::Admin]);

test('the last owner cannot leave; an owner with a co-owner can', function () {
    expect(fn () => app(LeaveWorkspace::class)->handle($this->owner, $this->ws))->toThrow(LastOwnerException::class);
    expect(roleOf($this->owner, $this->ws))->toBe(WorkspaceRole::Owner);

    memberOf($this->ws, WorkspaceRole::Owner);
    app(LeaveWorkspace::class)->handle($this->owner, $this->ws);

    expect(roleOf($this->owner, $this->ws))->toBeNull();
});

test('a non-member cannot "leave" a workspace', function () {
    $stranger = User::factory()->withWorkspace()->create();

    app(LeaveWorkspace::class)->handle($stranger, $this->ws);
})->throws(AuthorizationException::class);

/*
| TransferOwnership
*/

test('an owner transfers ownership and becomes admin by default', function () {
    $recipient = memberOf($this->ws, WorkspaceRole::Member);

    app(TransferOwnership::class)->handle($this->owner, $this->ws, membershipOf($recipient, $this->ws), 'password');

    expect(roleOf($recipient, $this->ws))->toBe(WorkspaceRole::Owner)
        ->and(roleOf($this->owner, $this->ws))->toBe(WorkspaceRole::Admin);
});

test('an owner can transfer and stay owner', function () {
    $recipient = memberOf($this->ws, WorkspaceRole::Admin);

    app(TransferOwnership::class)->handle($this->owner, $this->ws, membershipOf($recipient, $this->ws), 'password', stayOwner: true);

    expect(roleOf($recipient, $this->ws))->toBe(WorkspaceRole::Owner)
        ->and(roleOf($this->owner, $this->ws))->toBe(WorkspaceRole::Owner);
});

test('transfer requires the correct password and writes nothing otherwise', function () {
    $recipient = memberOf($this->ws, WorkspaceRole::Member);

    expect(fn () => app(TransferOwnership::class)->handle($this->owner, $this->ws, membershipOf($recipient, $this->ws), 'wrong'))
        ->toThrow(ValidationException::class);

    expect(roleOf($recipient, $this->ws))->toBe(WorkspaceRole::Member)
        ->and(roleOf($this->owner, $this->ws))->toBe(WorkspaceRole::Owner);
});

test('only owners can transfer ownership', function (WorkspaceRole $role) {
    $actor = memberOf($this->ws, $role);
    $recipient = memberOf($this->ws, WorkspaceRole::Member);

    app(TransferOwnership::class)->handle($actor, $this->ws, membershipOf($recipient, $this->ws), 'password');
})->with([WorkspaceRole::Admin, WorkspaceRole::Member])->throws(AuthorizationException::class);

test('the recipient must be a member of the same workspace', function () {
    $other = Workspace::factory()->create();
    $stranger = memberOf($other, WorkspaceRole::Member);

    expect(fn () => app(TransferOwnership::class)->handle($this->owner, $this->ws, membershipOf($stranger, $other), 'password'))
        ->toThrow(ModelNotFoundException::class);

    expect(roleOf($stranger, $other))->toBe(WorkspaceRole::Member)
        ->and(roleOf($this->owner, $this->ws))->toBe(WorkspaceRole::Owner);
});

test('an owner cannot transfer to themselves', function () {
    app(TransferOwnership::class)->handle($this->owner, $this->ws, membershipOf($this->owner, $this->ws), 'password');
})->throws(AuthorizationException::class);

test('transfer is refused for a soft-deleted workspace', function () {
    $recipient = memberOf($this->ws, WorkspaceRole::Member);
    $membership = membershipOf($recipient, $this->ws);
    $this->ws->delete();

    app(TransferOwnership::class)->handle($this->owner, $this->ws, $membership, 'password');
})->throws(AuthorizationException::class);

test('after a transfer the former last owner can delete their account', function () {
    $recipient = memberOf($this->ws, WorkspaceRole::Member);

    expect(fn () => app(DeleteUserAccount::class)->handle($this->owner))->toThrow(OwnershipTransferRequired::class);

    app(TransferOwnership::class)->handle($this->owner, $this->ws, membershipOf($recipient, $this->ws), 'password');
    app(DeleteUserAccount::class)->handle($this->owner);

    expect($this->owner->fresh())->toBeNull()
        ->and(roleOf($recipient, $this->ws))->toBe(WorkspaceRole::Owner);
});

/*
| DeleteUserAccount — unchanged behaviour on the shared lock
*/

test('account deletion stays all-or-nothing across multiple workspaces', function () {
    // Owner of $this->ws (sole member → would be soft-deleted) and last Owner of a
    // second workspace that has another member (→ blocks).
    $second = Workspace::factory()->create(['name' => 'Second']);
    WorkspaceMembership::factory()->for($this->owner)->for($second)->owner()->create();
    memberOf($second, WorkspaceRole::Member);

    expect(fn () => app(DeleteUserAccount::class)->handle($this->owner))->toThrow(OwnershipTransferRequired::class);

    expect($this->owner->fresh())->not->toBeNull()
        ->and($this->ws->fresh()->trashed())->toBeFalse()
        ->and(roleOf($this->owner, $this->ws))->toBe(WorkspaceRole::Owner)
        ->and(roleOf($this->owner, $second))->toBe(WorkspaceRole::Owner);
});

/*
| Audit events (§5.4)
*/

test('ownership changes write structured audit events without secrets', function () {
    $log = captureAudit();
    $recipient = memberOf($this->ws, WorkspaceRole::Member);
    $other = memberOf($this->ws, WorkspaceRole::Member);

    app(TransferOwnership::class)->handle($this->owner, $this->ws, membershipOf($recipient, $this->ws), 'password');
    app(ChangeMemberRole::class)->handle($recipient, membershipOf($other, $this->ws), WorkspaceRole::Owner, 'password');
    app(ChangeMemberRole::class)->handle($recipient, membershipOf($other, $this->ws), WorkspaceRole::Member);

    $entries = auditEntries($log);
    $raw = file_get_contents($log);

    expect($entries)->toHaveCount(3)
        ->and(array_column($entries, 'event'))->toBe([
            'workspace.ownership_transferred',
            'workspace.owner_granted',
            'workspace.owner_revoked',
        ]);

    expect($entries[0])->toMatchArray([
        'workspace_id' => $this->ws->id,
        'previous_owner_id' => $this->owner->id,
        'new_owner_id' => $recipient->id,
        'actor_id' => $this->owner->id,
    ]);

    foreach ($entries as $entry) {
        expect($entry)->toHaveKeys(['event', 'workspace_id', 'previous_owner_id', 'new_owner_id', 'actor_id', 'occurred_at', 'request_id'])
            ->and($entry['request_id'])->toBeString()->not->toBeEmpty();
    }

    // One correlation id per request; never the password.
    expect(array_unique(array_column($entries, 'request_id')))->toHaveCount(1)
        ->and($raw)->not->toContain('password"')
        ->and($raw)->not->toContain('"password');
});

test('non-owner role changes write no ownership audit event', function () {
    $log = captureAudit();
    $member = memberOf($this->ws, WorkspaceRole::Member);

    app(ChangeMemberRole::class)->handle($this->owner, membershipOf($member, $this->ws), WorkspaceRole::Admin);

    expect(auditEntries($log))->toBe([]);
});
