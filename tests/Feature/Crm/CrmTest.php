<?php

use App\Enums\ActivityType;
use App\Enums\LeadStatus;
use App\Enums\TaskPriority;
use App\Models\Lead;
use App\Models\Task;
use App\Models\User;
use App\Support\WorkspaceContext;
use Livewire\Livewire;

beforeEach(function () {
    $this->user = User::factory()->withWorkspace()->create();
    app(WorkspaceContext::class)->set($this->user->currentWorkspace);
    $this->actingAs($this->user);
});

test('all CRM pages render for a workspace member', function (string $route) {
    $this->get(route($route))->assertOk();
})->with(['dashboard', 'leads.index', 'leads.create', 'pipeline', 'tasks.index', 'workspace.settings']);

test('a lead can be created, and creation is logged', function () {
    Livewire::test('pages::leads.form')
        ->set('name', 'Maria Garcia')
        ->set('company', 'Garcia Roofing')
        ->set('email', 'maria@example.com')
        ->set('source', 'referral')
        ->set('estimated_value', '4500')
        ->call('save')
        ->assertHasNoErrors();

    $lead = Lead::query()->where('name', 'Maria Garcia')->firstOrFail();

    expect($lead->workspace_id)->toBe($this->user->current_workspace_id)
        ->and($lead->created_by)->toBe($this->user->id)
        ->and($lead->status)->toBe(LeadStatus::New)
        ->and($lead->estimated_value)->toBe('4500.00')
        ->and($lead->activities()->first()?->type)->toBe(ActivityType::Created);

    $this->get(route('leads.show', $lead))->assertOk()->assertSee('Maria Garcia')->assertSee('Lead created');
});

test('lead validation rejects bad input', function () {
    Livewire::test('pages::leads.form')
        ->set('name', '')
        ->set('email', 'not-an-email')
        ->set('source', 'carrier-pigeon')
        ->set('estimated_value', '-5')
        ->call('save')
        ->assertHasErrors(['name', 'email', 'source', 'estimated_value']);
});

test('a lead can be edited and the change is logged', function () {
    $lead = Lead::factory()->create(['company' => 'Old Co']);

    Livewire::test('pages::leads.form', ['lead' => $lead])
        ->assertSet('company', 'Old Co')
        ->set('company', 'New Co')
        ->call('save')
        ->assertHasNoErrors()
        ->assertRedirect(route('leads.show', $lead));

    expect($lead->fresh()->company)->toBe('New Co')
        ->and($lead->activities()->where('type', 'updated')->first()?->description)->toBe('Updated company');
});

test('changing the stage on the lead page records a stage change', function () {
    $lead = Lead::factory()->create();

    Livewire::test('pages::leads.show', ['lead' => $lead])->call('changeStage', 'qualified');

    $activity = $lead->activities()->where('type', 'stage_changed')->first();

    expect($lead->fresh()->status)->toBe(LeadStatus::Qualified)
        ->and($activity?->description)->toBe('Stage changed from New to Qualified')
        ->and($activity?->properties)->toBe(['from' => 'new', 'to' => 'qualified']);
});

test('an invalid stage is rejected', function () {
    $lead = Lead::factory()->create();

    Livewire::test('pages::pipeline')->call('move', $lead->id, 'bogus')->assertHasErrors('status');
    expect($lead->fresh()->status)->toBe(LeadStatus::New);
});

test('the pipeline board moves leads between stages', function () {
    $lead = Lead::factory()->create();

    Livewire::test('pages::pipeline')->call('move', $lead->id, 'won')->assertHasNoErrors();

    expect($lead->fresh()->status)->toBe(LeadStatus::Won);
});

test('leads can be searched and filtered', function () {
    Lead::factory()->create(['name' => 'Searchable Person', 'source' => 'website']);
    Lead::factory()->status(LeadStatus::Won)->create(['name' => 'Won Deal', 'source' => 'referral']);

    Livewire::test('pages::leads.index')
        ->set('search', 'Searchable')->assertSee('Searchable Person')->assertDontSee('Won Deal')
        ->set('search', '')->set('status', 'won')->assertSee('Won Deal')->assertDontSee('Searchable Person')
        ->set('status', '')->set('source', 'website')->assertSee('Searchable Person')->assertDontSee('Won Deal');
});

test('a lead can be deleted after confirmation', function () {
    $lead = Lead::factory()->create();

    Livewire::test('pages::leads.index')->call('confirmDelete', $lead->id)->call('delete');

    expect(Lead::query()->find($lead->id))->toBeNull();
});

test('a task can be created for a lead and completed, with activity logged', function () {
    $lead = Lead::factory()->create();

    Livewire::test('pages::tasks.task-form', ['leadId' => $lead->id])
        ->set('title', 'Call Maria')
        ->set('due_date', today()->toDateString())
        ->set('priority', 'high')
        ->call('save')
        ->assertHasNoErrors()
        ->assertDispatched('task-saved');

    $task = Task::query()->where('title', 'Call Maria')->firstOrFail();
    expect($task->lead_id)->toBe($lead->id)->and($task->priority)->toBe(TaskPriority::High);

    Livewire::test('pages::tasks.index')->call('toggle', $task->id);

    expect($task->fresh()->isCompleted())->toBeTrue()
        ->and($lead->activities()->pluck('type')->map->value->all())
        ->toContain('task_created', 'task_completed');
});

test('task validation rejects bad input', function () {
    Livewire::test('pages::tasks.task-form')
        ->set('title', '')
        ->set('due_date', 'not-a-date')
        ->set('priority', 'urgent')
        ->call('save')
        ->assertHasErrors(['title', 'due_date', 'priority']);
});

test('the dashboard counts follow-ups due today and overdue tasks', function () {
    Task::factory()->create(['due_date' => today(), 'title' => 'Today task']);
    Task::factory()->create(['due_date' => today()->subDays(2), 'title' => 'Late task']);
    Task::factory()->create(['due_date' => today()->subDay(), 'completed_at' => now(), 'title' => 'Done task']);

    $component = Livewire::test('pages::dashboard');

    expect($component->get('stats')['due_today'])->toBe(1)
        ->and($component->get('stats')['overdue'])->toBe(1);
});

test('notes can be added to a lead', function () {
    $lead = Lead::factory()->create();

    Livewire::test('pages::leads.show', ['lead' => $lead])
        ->set('note', 'Called, interested in a quote.')
        ->call('addNote')
        ->assertHasNoErrors();

    expect($lead->activities()->where('type', 'note')->value('description'))->toBe('Called, interested in a quote.');
});
