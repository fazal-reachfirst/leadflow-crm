<?php

use App\Enums\WorkspaceRole;
use App\Models\Activity;
use App\Models\Lead;
use App\Models\Task;
use App\Models\User;
use App\Support\WorkspaceContext;
use Database\Seeders\DemoSeeder;
use Livewire\Livewire;

test('owners can load sample data into an empty workspace, once', function () {
    $user = User::factory()->withWorkspace()->create();
    $ctx = app(WorkspaceContext::class);
    $ctx->set($user->currentWorkspace);

    Livewire::actingAs($user)->test('pages::dashboard')->call('loadSampleData')->assertHasNoErrors();
    Livewire::actingAs($user)->test('pages::dashboard')->call('loadSampleData');

    expect(Lead::query()->count())->toBe(12)
        ->and(Task::query()->count())->toBe(9)
        ->and(Task::query()->whereNotNull('completed_at')->count())->toBe(1)
        ->and(Activity::query()->where('type', 'stage_changed')->exists())->toBeTrue()
        ->and(Lead::query()->distinct()->count('status'))->toBeGreaterThanOrEqual(6)
        ->and(Lead::query()->distinct()->count('source'))->toBeGreaterThanOrEqual(5);

    // The dashboard now shows populated stats.
    $stats = Livewire::actingAs($user)->test('pages::dashboard')->get('stats');
    expect($stats['total'])->toBe(12)->and($stats['overdue'])->toBe(2)->and($stats['due_today'])->toBe(2);
});

test('non-owners cannot load sample data', function () {
    $user = User::factory()->withWorkspace(WorkspaceRole::Member)->create();
    app(WorkspaceContext::class)->set($user->currentWorkspace);

    Livewire::actingAs($user)->test('pages::dashboard')->call('loadSampleData')->assertForbidden();
    expect(Lead::query()->count())->toBe(0);
});

test('the demo seeder is idempotent and stays inside one workspace', function () {
    $other = User::factory()->withWorkspace()->create();

    $this->seed(DemoSeeder::class);
    $this->seed(DemoSeeder::class);

    $demo = User::where('email', 'demo@leadflow.test')->firstOrFail();
    $ctx = app(WorkspaceContext::class);

    expect(User::where('email', 'demo@leadflow.test')->count())->toBe(1)
        ->and($demo->workspaces()->count())->toBe(1)
        ->and($ctx->runAs($demo->currentWorkspace, fn () => Lead::query()->count()))->toBe(12)
        ->and($ctx->runAs($other->currentWorkspace, fn () => Lead::query()->count()))->toBe(0);
});
