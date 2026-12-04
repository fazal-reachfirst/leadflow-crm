<?php

use App\Actions\Users\DeleteUserAccount;
use App\Enums\WorkspaceRole;
use App\Exceptions\OwnershipTransferRequired;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMembership;
use App\Notifications\OwnershipTransferredNotification;
use App\Support\WorkspaceContext;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

function transferAudit(): string
{
    $path = tempnam(sys_get_temp_dir(), 'audit');
    config(['logging.channels.audit' => ['driver' => 'single', 'path' => $path, 'level' => 'info']]);
    app('log')->forgetChannel('audit');

    return $path;
}

/**
 * @return list<array<string, mixed>>
 */
function transferAuditEntries(string $path): array
{
    $out = [];
    foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        if (preg_match('/\{[^{}]*\}/', $line, $m)) {
            $out[] = json_decode($m[0], true);
        }
    }

    return $out;
}

function roleIn(User $user, Workspace $workspace): ?WorkspaceRole
{
    return WorkspaceMembership::query()->where('user_id', $user->id)->where('workspace_id', $workspace->id)->first()?->role;
}

function rowIn(User $user, Workspace $workspace): WorkspaceMembership
{
    return WorkspaceMembership::query()->where('user_id', $user->id)->where('workspace_id', $workspace->id)->firstOrFail();
}

beforeEach(function () {
    Notification::fake();

    $this->ws = Workspace::factory()->create(['name' => 'Acme', 'slug' => 'acme']);
    $this->owner = User::factory()->withWorkspace(WorkspaceRole::Owner, $this->ws)->create(['email' => 'owner@example.com']);
    $this->member = User::factory()->withWorkspace(WorkspaceRole::Member, $this->ws)->create(['email' => 'member@example.com']);
    $this->admin = User::factory()->withWorkspace(WorkspaceRole::Admin, $this->ws)->create(['email' => 'admin@example.com']);
});

function teamPage(User $user, Workspace $workspace)
{
    app(WorkspaceContext::class)->set($workspace);

    return Livewire::actingAs($user)->test('pages::workspace.members');
}

/*
| UI
*/

test('only owners see the transfer option', function () {
    teamPage($this->owner, $this->ws)->assertSeeHtml('data-test="open-transfer"');
    teamPage($this->admin, $this->ws)->assertDontSeeHtml('data-test="open-transfer"');
    teamPage($this->member, $this->ws)->assertDontSeeHtml('data-test="open-transfer"');

    teamPage($this->admin, $this->ws)->call('openTransfer')->assertForbidden();
    teamPage($this->member, $this->ws)->call('transfer')->assertForbidden();
});

test('an owner transfers ownership from the team page and becomes admin', function () {
    teamPage($this->owner, $this->ws)
        ->call('openTransfer')
        ->set('transferTo', (string) rowIn($this->member, $this->ws)->id)
        ->set('transferPassword', 'password')
        ->call('transfer')
        ->assertHasNoErrors();

    expect(roleIn($this->member, $this->ws))->toBe(WorkspaceRole::Owner)
        ->and(roleIn($this->owner, $this->ws))->toBe(WorkspaceRole::Admin);
});

test('"keep me as an Owner" keeps the previous owner', function () {
    teamPage($this->owner, $this->ws)
        ->set('transferTo', (string) rowIn($this->admin, $this->ws)->id)
        ->set('stayOwner', true)
        ->set('transferPassword', 'password')
        ->call('transfer')
        ->assertHasNoErrors();

    expect(roleIn($this->admin, $this->ws))->toBe(WorkspaceRole::Owner)
        ->and(roleIn($this->owner, $this->ws))->toBe(WorkspaceRole::Owner);
});

test('a wrong or missing password writes nothing', function (string $password) {
    teamPage($this->owner, $this->ws)
        ->set('transferTo', (string) rowIn($this->member, $this->ws)->id)
        ->set('transferPassword', $password)
        ->call('transfer')
        ->assertHasErrors('transferPassword');

    expect(roleIn($this->member, $this->ws))->toBe(WorkspaceRole::Member)
        ->and(roleIn($this->owner, $this->ws))->toBe(WorkspaceRole::Owner);
    Notification::assertNothingSent();
})->with(['wrong' => ['nope'], 'empty' => ['']]);

test('a recipient must be chosen', function () {
    teamPage($this->owner, $this->ws)->set('transferPassword', 'password')->call('transfer')->assertHasErrors('transferTo');
});

test('a member of another workspace cannot be chosen', function () {
    $other = Workspace::factory()->create();
    $stranger = User::factory()->withWorkspace(WorkspaceRole::Member, $other)->create();

    teamPage($this->owner, $this->ws)
        ->set('transferTo', (string) rowIn($stranger, $other)->id)
        ->set('transferPassword', 'password')
        ->call('transfer')
        ->assertNotFound();

    expect(roleIn($stranger, $other))->toBe(WorkspaceRole::Member)
        ->and(roleIn($this->owner, $this->ws))->toBe(WorkspaceRole::Owner);
});

test('both parties are emailed after a transfer', function () {
    teamPage($this->owner, $this->ws)
        ->set('transferTo', (string) rowIn($this->member, $this->ws)->id)
        ->set('transferPassword', 'password')
        ->call('transfer');

    Notification::assertSentTo($this->member, OwnershipTransferredNotification::class, fn ($n) => $n->isNewOwner && $n->workspaceName === 'Acme');
    Notification::assertSentTo($this->owner, OwnershipTransferredNotification::class, fn ($n) => ! $n->isNewOwner);
});

test('a failing email does not undo the transfer', function () {
    Notification::swap(new class
    {
        public function __call($method, $args)
        {
            throw new RuntimeException('SMTP down');
        }
    });

    // Prove $user->notify() really goes through the failing dispatcher.
    expect(fn () => $this->member->notify(new OwnershipTransferredNotification('X', true)))->toThrow(RuntimeException::class, 'SMTP down');

    teamPage($this->owner, $this->ws)
        ->set('transferTo', (string) rowIn($this->member, $this->ws)->id)
        ->set('transferPassword', 'password')
        ->call('transfer')
        ->assertHasNoErrors();

    expect(roleIn($this->member, $this->ws))->toBe(WorkspaceRole::Owner);
});

test('after transferring, the former last owner can delete their account', function () {
    expect(fn () => app(DeleteUserAccount::class)->handle($this->owner))->toThrow(OwnershipTransferRequired::class);

    teamPage($this->owner, $this->ws)
        ->set('transferTo', (string) rowIn($this->member, $this->ws)->id)
        ->set('transferPassword', 'password')
        ->call('transfer');

    app(DeleteUserAccount::class)->handle($this->owner->fresh());

    expect($this->owner->fresh())->toBeNull()
        ->and(roleIn($this->member, $this->ws))->toBe(WorkspaceRole::Owner);
});

test('the delete-account message now points to the transfer screen', function () {
    Livewire::actingAs($this->owner)->test('pages::settings.delete-user-modal')
        ->set('password', 'password')
        ->call('deleteUser')
        ->assertHasErrors('ownership')
        ->assertSee('Transfer ownership')
        ->assertDontSee('contact support');
});

/*
| Support command
*/

test('the command transfers ownership, demotes the current owner and audits it', function () {
    $log = transferAudit();

    $this->artisan('workspace:transfer-ownership', [
        'workspace' => 'acme',
        'email' => 'member@example.com',
        '--demote-current' => 'owner@example.com',
        '--operator' => 'support@leadflow.test',
        '--ticket' => 'T-123',
        '--force' => true,
    ])->assertSuccessful();

    expect(roleIn($this->member, $this->ws))->toBe(WorkspaceRole::Owner)
        ->and(roleIn($this->owner, $this->ws))->toBe(WorkspaceRole::Admin);

    $entry = transferAuditEntries($log)[0];
    expect($entry)->toMatchArray([
        'event' => 'workspace.ownership_transferred',
        'workspace_id' => $this->ws->id,
        'previous_owner_id' => $this->owner->id,
        'new_owner_id' => $this->member->id,
        'actor_id' => null,
        'operator' => 'support@leadflow.test',
        'ticket' => 'T-123',
        'via' => 'console',
    ])->and($entry)->toHaveKeys(['occurred_at', 'request_id']);

    Notification::assertSentTo([$this->member, $this->owner], OwnershipTransferredNotification::class);
});

test('the command requires --operator and --ticket', function (array $options) {
    $this->artisan('workspace:transfer-ownership', ['workspace' => 'acme', 'email' => 'member@example.com', '--force' => true, ...$options])
        ->assertFailed();

    expect(roleIn($this->member, $this->ws))->toBe(WorkspaceRole::Member);
})->with([
    'neither' => [[]],
    'no ticket' => [['--operator' => 'support@leadflow.test']],
    'no operator' => [['--ticket' => 'T-1']],
]);

test('the command refuses a recipient who is not a member', function () {
    $outsider = User::factory()->withWorkspace()->create(['email' => 'outsider@example.com']);

    $this->artisan('workspace:transfer-ownership', [
        'workspace' => 'acme', 'email' => 'outsider@example.com',
        '--operator' => 'support@leadflow.test', '--ticket' => 'T-2', '--force' => true,
    ])->expectsOutputToContain('must already be a member')->assertFailed();

    expect(WorkspaceMembership::where('user_id', $outsider->id)->where('workspace_id', $this->ws->id)->exists())->toBeFalse();
});

test('the command refuses to demote someone who is not an owner', function () {
    $this->artisan('workspace:transfer-ownership', [
        'workspace' => 'acme', 'email' => 'member@example.com', '--demote-current' => 'admin@example.com',
        '--operator' => 'support@leadflow.test', '--ticket' => 'T-3', '--force' => true,
    ])->assertFailed();

    expect(roleIn($this->member, $this->ws))->toBe(WorkspaceRole::Member)
        ->and(roleIn($this->admin, $this->ws))->toBe(WorkspaceRole::Admin);
});

test('the command refuses a soft-deleted workspace and an unknown slug', function () {
    $this->ws->delete();

    $this->artisan('workspace:transfer-ownership', [
        'workspace' => 'acme', 'email' => 'member@example.com',
        '--operator' => 'support@leadflow.test', '--ticket' => 'T-4', '--force' => true,
    ])->assertFailed();

    $this->artisan('workspace:transfer-ownership', [
        'workspace' => 'nope', 'email' => 'member@example.com',
        '--operator' => 'support@leadflow.test', '--ticket' => 'T-4', '--force' => true,
    ])->assertFailed();
});

test('the command asks for confirmation and changes nothing when declined', function () {
    $this->artisan('workspace:transfer-ownership', [
        'workspace' => 'acme', 'email' => 'member@example.com',
        '--operator' => 'support@leadflow.test', '--ticket' => 'T-5',
    ])->expectsConfirmation('Transfer ownership?', 'no')->assertFailed();

    expect(roleIn($this->member, $this->ws))->toBe(WorkspaceRole::Member);
});
