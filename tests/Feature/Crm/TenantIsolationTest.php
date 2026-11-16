<?php

use App\Exceptions\CrossWorkspaceWriteException;
use App\Exceptions\MissingWorkspaceContext;
use App\Models\Activity;
use App\Models\Lead;
use App\Models\Task;
use App\Models\User;
use App\Support\WorkspaceContext;
use Livewire\Livewire;

/**
 * Two workspaces, A and B, each with an owner and one lead + task.
 *
 * @return array{userA: User, userB: User, leadA: Lead, leadB: Lead, taskB: Task}
 */
function twoWorkspaces(): array
{
    $userA = User::factory()->withWorkspace()->create();
    $userB = User::factory()->withWorkspace()->create();
    $ctx = app(WorkspaceContext::class);

    $leadA = $ctx->runAs($userA->currentWorkspace, fn () => Lead::factory()->create(['name' => 'Alpha Lead']));
    [$leadB, $taskB] = $ctx->runAs($userB->currentWorkspace, function () {
        $lead = Lead::factory()->create(['name' => 'Bravo Lead']);

        return [$lead, Task::factory()->create(['lead_id' => $lead->id, 'title' => 'Bravo task'])];
    });

    return compact('userA', 'userB', 'leadA', 'leadB', 'taskB');
}

test('tenant queries fail closed without a workspace context', function () {
    Lead::query()->count();
})->throws(MissingWorkspaceContext::class);

test('creating a tenant record without a context throws', function () {
    Lead::factory()->create();
})->throws(MissingWorkspaceContext::class);

test('queries only return the active workspace\'s records', function () {
    ['userA' => $a, 'leadA' => $leadA] = twoWorkspaces();

    $ids = app(WorkspaceContext::class)->runAs($a->currentWorkspace, fn () => Lead::query()->pluck('id')->all());

    expect($ids)->toBe([$leadA->id]);
});

test('a forged workspace_id on create throws', function () {
    ['userA' => $a, 'userB' => $b] = twoWorkspaces();

    app(WorkspaceContext::class)->runAs($a->currentWorkspace, function () use ($b) {
        $lead = new Lead(['name' => 'X', 'source' => 'website']);
        $lead->workspace_id = $b->current_workspace_id;
        $lead->save();
    });
})->throws(CrossWorkspaceWriteException::class);

test('workspace_id cannot be mass-assigned and is immutable', function () {
    ['userA' => $a, 'userB' => $b, 'leadA' => $leadA] = twoWorkspaces();

    app(WorkspaceContext::class)->runAs($a->currentWorkspace, function () use ($b, $a) {
        $lead = Lead::create(['name' => 'Y', 'source' => 'website', 'workspace_id' => $b->current_workspace_id]);
        expect($lead->workspace_id)->toBe($a->current_workspace_id);
    });

    expect(fn () => app(WorkspaceContext::class)->runAs($a->currentWorkspace, function () use ($leadA, $b) {
        $leadA->workspace_id = $b->current_workspace_id;
        $leadA->save();
    }))->toThrow(CrossWorkspaceWriteException::class);
});

test('another workspace\'s lead URLs return 404', function (string $route) {
    ['userA' => $a, 'leadB' => $leadB] = twoWorkspaces();

    $this->actingAs($a)->get(route($route, $leadB))->assertNotFound();
})->with(['leads.show', 'leads.edit']);

test('another workspace\'s data never appears in lists, pipeline, tasks or dashboard', function () {
    ['userA' => $a] = twoWorkspaces();

    foreach (['leads.index', 'pipeline', 'tasks.index', 'dashboard'] as $route) {
        $this->actingAs($a)->get(route($route))
            ->assertOk()
            ->assertSee('Alpha Lead')
            ->assertDontSee('Bravo Lead')
            ->assertDontSee('Bravo task');
    }
});

test('livewire actions cannot touch another workspace\'s records', function () {
    ['userA' => $a, 'leadB' => $leadB, 'taskB' => $taskB] = twoWorkspaces();
    app(WorkspaceContext::class)->set($a->currentWorkspace);

    Livewire::actingAs($a)->test('pages::pipeline')->call('move', $leadB->id, 'won')->assertNotFound();
    Livewire::actingAs($a)->test('pages::leads.index')->call('confirmDelete', $leadB->id)->assertNotFound();
    Livewire::actingAs($a)->test('pages::tasks.index')->call('toggle', $taskB->id)->assertNotFound();

    app(WorkspaceContext::class)->set($leadB->workspace);
    expect(Lead::find($leadB->id)->status->value)->toBe('new')
        ->and(Task::find($taskB->id)->completed_at)->toBeNull();
});

test('a task cannot be attached to another workspace\'s lead', function () {
    ['userA' => $a, 'leadB' => $leadB] = twoWorkspaces();
    app(WorkspaceContext::class)->set($a->currentWorkspace);

    Livewire::actingAs($a)->test('pages::tasks.task-form')
        ->set('title', 'Sneaky')
        ->set('lead_id', (string) $leadB->id)
        ->call('save')
        ->assertHasErrors('lead_id');

    expect(Task::query()->where('title', 'Sneaky')->exists())->toBeFalse();
});

test('a lead cannot be assigned to a user outside the workspace', function () {
    ['userA' => $a, 'userB' => $b] = twoWorkspaces();
    app(WorkspaceContext::class)->set($a->currentWorkspace);

    Livewire::actingAs($a)->test('pages::leads.form')
        ->set('name', 'Assigned wrong')
        ->set('assigned_to', (string) $b->id)
        ->call('save')
        ->assertHasErrors('assigned_to');
});

test('activities are scoped too', function () {
    ['userA' => $a] = twoWorkspaces();

    $descriptions = app(WorkspaceContext::class)->runAs($a->currentWorkspace, fn () => Activity::query()->with('lead')->get()->pluck('lead.name')->unique()->all());

    expect($descriptions)->toBe(['Alpha Lead']);
});
