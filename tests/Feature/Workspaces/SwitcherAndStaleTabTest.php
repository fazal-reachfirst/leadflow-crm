<?php

use App\Enums\LeadStatus;
use App\Enums\WorkspaceRole;
use App\Exceptions\StaleWorkspace;
use App\Models\Lead;
use App\Models\Task;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMembership;
use App\Support\WorkspaceContext;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Notification;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

beforeEach(function () {
    Notification::fake();

    $this->a = Workspace::factory()->create(['name' => 'Alpha Agency']);
    $this->b = Workspace::factory()->create(['name' => 'Bravo Builders']);
    $this->user = User::factory()->withWorkspace(WorkspaceRole::Owner, $this->a)->create();
    WorkspaceMembership::factory()->for($this->user)->for($this->b)->admin()->create();
    $this->user->forceFill(['current_workspace_id' => $this->a->id])->save();
});

/*
| Switcher (§6.2, §6.3)
*/

test('the switcher lists every live membership with roles, current first', function () {
    $gone = Workspace::factory()->create(['name' => 'Deleted Co']);
    WorkspaceMembership::factory()->for($this->user)->for($gone)->create();
    $gone->delete();
    Workspace::factory()->create(['name' => 'Stranger Ltd']);

    $html = $this->actingAs($this->user)->get(route('dashboard'))->assertOk()->getContent();

    expect($html)->toContain('data-test="workspace-current"')
        ->toContain('data-test="switch-to-'.$this->b->id.'"')
        ->toContain('Bravo Builders')
        ->not->toContain('Deleted Co')
        ->not->toContain('Stranger Ltd')
        ->not->toContain('data-test="switch-to-'.$this->a->id.'"');

    // Current workspace (Owner) is listed first, then Bravo with its Admin role.
    expect(strpos($html, 'data-test="workspace-current"'))->toBeLessThan(strpos($html, 'data-test="switch-to-'.$this->b->id.'"'));
    expect($html)->toMatch('/switch-to-'.$this->b->id.'".*?Admin/s');
});

test('the switcher and workspace name also appear on user settings pages', function () {
    $this->actingAs($this->user)->get(route('profile.edit'))->assertOk()
        ->assertSee('data-test="workspace-menu"', false)
        ->assertSee('data-test="switch-to-'.$this->b->id.'"', false)
        ->assertSee('data-test="mobile-workspace-name"', false)
        ->assertSee('Alpha Agency');
});

test('on settings pages the "current" workspace is membership-checked, not trusted blindly', function () {
    $foreign = Workspace::factory()->create(['name' => 'Not Yours Inc']);
    $this->user->forceFill(['current_workspace_id' => $foreign->id])->save();

    $this->actingAs($this->user)->get(route('profile.edit'))->assertOk()->assertDontSee('Not Yours Inc');
});

test('switching goes to the dashboard of the new workspace; foreign and deleted are refused', function () {
    $this->actingAs($this->user)->post(route('workspaces.switch', $this->b))->assertRedirect(route('dashboard'));
    $this->actingAs($this->user->fresh())->get(route('dashboard'))->assertSee('Bravo Builders');

    $foreign = Workspace::factory()->create();
    $this->actingAs($this->user)->post(route('workspaces.switch', $foreign))->assertForbidden();

    // A deleted workspace is already hidden by route model binding (soft deletes), so it 404s.
    $this->b->delete();
    $this->actingAs($this->user)->post(route('workspaces.switch', $this->b))->assertNotFound();
});

/*
| Stale-tab protection (§6.4)
*/

/**
 * Mount $component while the user works in A, then simulate switching to B in
 * another tab (the persistent middleware would now resolve B).
 */
function staleComponent(string $component, array $params = [])
{
    $ctx = app(WorkspaceContext::class);
    $ctx->set(test()->a);
    $testable = Livewire::actingAs(test()->user)->test($component, $params);

    $ctx->set(test()->b);

    return $testable;
}

test('a stale tab cannot run actions on any workspace page', function (string $component, string $method, array $args) {
    $lead = app(WorkspaceContext::class)->runAs($this->a, fn () => Lead::factory()->create(['name' => 'Alpha Lead']));
    $task = app(WorkspaceContext::class)->runAs($this->a, fn () => Task::factory()->create(['lead_id' => $lead->id]));
    $args = array_map(fn ($a) => match ($a) {
        ':lead' => $lead->id, ':task' => $task->id, default => $a
    }, $args);
    $params = $component === 'pages::leads.show' || $component === 'pages::leads.form' ? ['lead' => $lead] : [];

    $counts = fn () => [
        DB::table('leads')->count(),
        DB::table('tasks')->count(),
        DB::table('activities')->count(),
        DB::table('workspace_invitations')->count(),
        DB::table('workspace_user')->count(),
    ];
    $before = $counts();

    staleComponent($component, $params)->call($method, ...$args)->assertStatus(409);

    expect($counts())->toBe($before);

    app(WorkspaceContext::class)->set($this->a);
    expect(Lead::find($lead->id)->status)->toBe(LeadStatus::New)
        ->and(Task::find($task->id)->completed_at)->toBeNull();
})->with([
    'pipeline move' => ['pages::pipeline', 'move', [':lead', 'won']],
    'lead stage change' => ['pages::leads.show', 'changeStage', ['won']],
    'lead note' => ['pages::leads.show', 'addNote', []],
    'lead delete' => ['pages::leads.show', 'delete', []],
    'lead form save' => ['pages::leads.form', 'save', []],
    'leads index delete' => ['pages::leads.index', 'confirmDelete', [':lead']],
    'tasks toggle' => ['pages::tasks.index', 'toggle', [':task']],
    'task form save' => ['pages::tasks.task-form', 'save', []],
    'dashboard complete task' => ['pages::dashboard', 'completeTask', [':task']],
    'dashboard sample data' => ['pages::dashboard', 'loadSampleData', []],
    'settings save' => ['pages::workspace.settings', 'save', []],
    'team invite' => ['pages::workspace.members', 'invite', []],
    'team leave' => ['pages::workspace.members', 'leave', []],
]);

test('a stale tab cannot even update properties', function () {
    staleComponent('pages::workspace.settings')->set('name', 'Hijacked')->assertStatus(409);

    expect($this->a->fresh()->name)->toBe('Alpha Agency')->and($this->b->fresh()->name)->toBe('Bravo Builders');
});

test('a create form opened in A never creates the record in B', function () {
    staleComponent('pages::leads.form')
        ->set('name', 'Wrong Place')
        ->assertStatus(409);

    expect(DB::table('leads')->where('name', 'Wrong Place')->exists())->toBeFalse();
});

test('reloading pins the current workspace again and works normally', function () {
    app(WorkspaceContext::class)->set($this->b);

    Livewire::actingAs($this->user)->test('pages::leads.form')
        ->assertSet('pinnedWorkspaceId', $this->b->id)
        ->set('name', 'Bravo Lead')->set('source', 'website')
        ->call('save')
        ->assertHasNoErrors();

    expect(app(WorkspaceContext::class)->runAs($this->b, fn () => Lead::where('name', 'Bravo Lead')->exists()))->toBeTrue();
});

test('the pinned workspace cannot be changed from the browser', function () {
    app(WorkspaceContext::class)->set($this->a);

    Livewire::actingAs($this->user)->test('pages::leads.index')->set('pinnedWorkspaceId', $this->b->id);
})->throws(CannotUpdateLockedPropertyException::class);

test('the stale-tab response explains what happened and offers a reload', function () {
    $response = app(ExceptionHandler::class)->render(Request::create('/livewire/update', 'POST'), new StaleWorkspace);

    expect($response->getStatusCode())->toBe(409)
        ->and($response->getContent())->toContain('You switched workspace in another tab')
        ->toContain('nothing was saved')
        ->toContain('Reload this page');
});

test('invitations created in a stale tab are blocked too', function () {
    staleComponent('pages::workspace.members')
        ->set('inviteEmail', 'x@example.com')
        ->assertStatus(409);

    expect(DB::table('workspace_invitations')->count())->toBe(0);
});
