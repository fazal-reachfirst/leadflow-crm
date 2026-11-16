<?php

use App\Models\Task;
use App\Models\User;
use App\Support\WorkspaceContext;
use Carbon\CarbonImmutable;
use Livewire\Livewire;

afterEach(fn () => CarbonImmutable::setTestNow());

test('"today" and "overdue" follow the workspace timezone, not UTC', function () {
    // 21:00 UTC on Nov 16 is already 02:00 on Nov 17 in Karachi (UTC+5).
    CarbonImmutable::setTestNow('2026-11-16 21:00:00');

    $user = User::factory()->withWorkspace()->create();
    $user->currentWorkspace->update(['timezone' => 'Asia/Karachi']);
    app(WorkspaceContext::class)->set($user->currentWorkspace->fresh());

    $nov16 = Task::factory()->create(['due_date' => '2026-11-16', 'title' => 'Yesterday locally']);
    $nov17 = Task::factory()->create(['due_date' => '2026-11-17', 'title' => 'Today locally']);

    expect(Task::localToday()->toDateString())->toBe('2026-11-17')
        ->and($nov16->isOverdue())->toBeTrue()
        ->and($nov17->isDueToday())->toBeTrue()
        ->and(Task::query()->overdue()->pluck('title')->all())->toBe(['Yesterday locally'])
        ->and(Task::query()->dueToday()->pluck('title')->all())->toBe(['Today locally']);

    $stats = Livewire::actingAs($user)->test('pages::dashboard')->get('stats');
    expect($stats['due_today'])->toBe(1)->and($stats['overdue'])->toBe(1);

    Livewire::actingAs($user)->test('pages::tasks.task-form')->assertSet('due_date', '2026-11-18');
});

test('a UTC workspace still uses UTC dates', function () {
    CarbonImmutable::setTestNow('2026-11-16 21:00:00');

    $user = User::factory()->withWorkspace()->create();
    app(WorkspaceContext::class)->set($user->currentWorkspace);

    expect(Task::localToday()->toDateString())->toBe('2026-11-16');
});

test('registration stores the browser timezone on the new workspace', function () {
    $this->post(route('register.store'), [
        'name' => 'Ali Khan',
        'email' => 'ali@example.com',
        'password' => 'password',
        'password_confirmation' => 'password',
        'timezone' => 'Asia/Karachi',
    ]);

    expect(User::where('email', 'ali@example.com')->first()->currentWorkspace->timezone)->toBe('Asia/Karachi');
});

test('an invalid registration timezone falls back to UTC', function () {
    $this->post(route('register.store'), [
        'name' => 'Ali Khan',
        'email' => 'ali@example.com',
        'password' => 'password',
        'password_confirmation' => 'password',
        'timezone' => 'Mars/Olympus_Mons',
    ]);

    expect(User::where('email', 'ali@example.com')->first()->currentWorkspace->timezone)->toBe('UTC');
});
