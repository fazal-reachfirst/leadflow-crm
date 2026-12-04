<?php

use App\Actions\Workspaces\LoadSampleData;
use App\Enums\LeadStatus;
use Flux\Flux;
use App\Models\Activity;
use App\Models\Lead;
use App\Models\Task;
use App\Support\WorkspaceContext;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use App\Livewire\WorkspaceComponent;

new #[Title('Dashboard')] class extends WorkspaceComponent {
    public function mount(): void
    {
        Gate::authorize('viewAny', Lead::class);
    }

    /**
     * @return array{total: int, new: int, open_value: float, due_today: int, overdue: int}
     */
    #[Computed]
    public function stats(): array
    {
        $open = array_map(fn (LeadStatus $s) => $s->value, array_filter(LeadStatus::cases(), fn (LeadStatus $s) => $s->isOpen()));

        return [
            'total' => Lead::query()->count(),
            'new' => Lead::query()->where('status', LeadStatus::New)->count(),
            'open_value' => (float) Lead::query()->whereIn('status', $open)->sum('estimated_value'),
            'due_today' => Task::query()->dueToday()->count(),
            'overdue' => Task::query()->overdue()->count(),
        ];
    }

    /**
     * @return Collection<int, array{status: LeadStatus, count: int}>
     */
    #[Computed]
    public function byStage(): Collection
    {
        $counts = Lead::query()
            ->selectRaw('status, count(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status');

        return collect(LeadStatus::cases())->map(fn (LeadStatus $s) => [
            'status' => $s,
            'count' => (int) ($counts[$s->value] ?? 0),
        ]);
    }

    /**
     * @return Collection<int, Task>
     */
    #[Computed]
    public function followUps(): Collection
    {
        return Task::query()
            ->open()
            ->whereDate('due_date', '<=', Task::localToday()->addDays(7)->toDateString())
            ->with('lead')
            ->orderBy('due_date')
            ->orderByRaw("case priority when 'high' then 0 when 'medium' then 1 else 2 end")
            ->limit(8)
            ->get();
    }

    /**
     * @return Collection<int, Activity>
     */
    #[Computed]
    public function recentActivity(): Collection
    {
        return Activity::query()->with(['lead', 'user'])->latest('id')->limit(8)->get();
    }

    /**
     * Owners can fill an empty workspace with sample data to explore the app.
     */
    public function loadSampleData(WorkspaceContext $context, LoadSampleData $loadSampleData): void
    {
        $workspace = $context->current();
        Gate::authorize('update', $workspace);

        $added = $loadSampleData->handle($workspace, auth()->user());

        unset($this->stats, $this->byStage, $this->followUps, $this->recentActivity);
        Flux::toast(
            variant: $added ? 'success' : 'warning',
            text: $added ? __('Sample data added.') : __('This workspace already has leads.'),
        );
    }

    public function completeTask(int $taskId): void
    {
        $task = Task::query()->findOrFail($taskId);
        Gate::authorize('update', $task);

        $task->complete();
        unset($this->followUps, $this->stats, $this->recentActivity);
    }
}; ?>

@php
    $workspace = app(\App\Support\WorkspaceContext::class)->current();
    $maxStage = max(1, $this->byStage->max('count'));
@endphp

<div>
    <x-page-header
        :title="__('Welcome back, :name', ['name' => Str::before(auth()->user()->name, ' ')])"
        :description="__('Here’s what’s happening in :workspace today.', ['workspace' => $workspace->name])"
    >
        <x-slot:actions>
            <flux:button :href="route('leads.create')" variant="primary" icon="plus" wire:navigate data-test="add-lead-button">
                {{ __('Add lead') }}
            </flux:button>
        </x-slot:actions>
    </x-page-header>

    @if ($workspace->onboarded_at === null && Gate::allows('update', $workspace))
        <x-card class="mb-6 flex flex-col gap-4 border-brand-blue/30 bg-brand-sky/5 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <flux:heading>{{ __('Finish setting up your workspace') }}</flux:heading>
                <flux:text class="mt-1">{{ __('Add your timezone, country and website so dates and reports look right.') }}</flux:text>
            </div>
            <flux:button :href="route('workspace.settings')" size="sm" wire:navigate>{{ __('Complete setup') }}</flux:button>
        </x-card>
    @endif

    @if ($this->stats['total'] === 0)
        <x-card class="mb-6 flex flex-col items-center gap-3 py-10 text-center">
            <span class="flex size-12 items-center justify-center rounded-full bg-brand-sky/15 text-brand-blue">
                <x-app-logo-icon class="size-6" />
            </span>
            <flux:heading size="lg">{{ __('Your workspace is ready') }}</flux:heading>
            <flux:text class="max-w-md">{{ __('Add your first lead, or load a set of sample leads, tasks and activity to explore LeadFlow.') }}</flux:text>
            <div class="mt-2 flex flex-wrap justify-center gap-2">
                <flux:button :href="route('leads.create')" variant="primary" icon="plus" wire:navigate>{{ __('Add your first lead') }}</flux:button>
                @can('update', $workspace)
                    <flux:button wire:click="loadSampleData" icon="sparkles" data-test="load-sample-data">{{ __('Load sample data') }}</flux:button>
                @endcan
            </div>
        </x-card>
    @endif

    {{-- Stat cards --}}
    <div class="grid grid-cols-2 gap-4 lg:grid-cols-4">
        @foreach ([
            ['label' => __('Total leads'), 'value' => number_format($this->stats['total']), 'icon' => 'users', 'tone' => 'text-brand-blue bg-brand-blue/10'],
            ['label' => __('New leads'), 'value' => number_format($this->stats['new']), 'icon' => 'sparkles', 'tone' => 'text-sky-600 bg-brand-sky/15'],
            ['label' => __('Follow-ups due today'), 'value' => number_format($this->stats['due_today']), 'icon' => 'calendar-days', 'tone' => 'text-amber-600 bg-amber-500/10'],
            ['label' => __('Overdue tasks'), 'value' => number_format($this->stats['overdue']), 'icon' => 'exclamation-circle', 'tone' => $this->stats['overdue'] > 0 ? 'text-red-600 bg-red-500/10' : 'text-slate-500 bg-slate-500/10'],
        ] as $card)
            <x-card class="!p-4 sm:!p-5">
                <div class="flex items-start justify-between gap-3">
                    <flux:text class="text-sm">{{ $card['label'] }}</flux:text>
                    <span class="flex size-8 shrink-0 items-center justify-center rounded-lg {{ $card['tone'] }}">
                        <flux:icon :name="$card['icon']" variant="mini" />
                    </span>
                </div>
                <div class="mt-2 text-2xl font-semibold text-slate-900 sm:text-3xl dark:text-white">{{ $card['value'] }}</div>
            </x-card>
        @endforeach
    </div>

    <div class="mt-6 grid gap-6 lg:grid-cols-5">
        {{-- Pipeline by stage --}}
        <x-card class="lg:col-span-3">
            <div class="mb-4 flex items-center justify-between">
                <div>
                    <flux:heading>{{ __('Leads by stage') }}</flux:heading>
                    <flux:text class="text-sm">{{ __('Open pipeline value: :value', ['value' => number_format($this->stats['open_value'], 2)]) }}</flux:text>
                </div>
                <flux:button :href="route('pipeline')" size="sm" variant="ghost" icon-trailing="arrow-right" wire:navigate>{{ __('Pipeline') }}</flux:button>
            </div>

            <div class="space-y-3">
                @foreach ($this->byStage as $row)
                    <a href="{{ route('leads.index', ['status' => $row['status']->value]) }}" wire:navigate class="group block">
                        <div class="mb-1 flex items-center justify-between text-sm">
                            <span class="font-medium text-slate-700 group-hover:text-brand-blue dark:text-slate-300">{{ $row['status']->label() }}</span>
                            <span class="tabular-nums text-slate-500">{{ $row['count'] }}</span>
                        </div>
                        <div class="h-2 overflow-hidden rounded-full bg-slate-100 dark:bg-slate-800">
                            <div class="h-full rounded-full {{ $row['status'] === \App\Enums\LeadStatus::Won ? 'bg-brand-success' : ($row['status'] === \App\Enums\LeadStatus::Lost ? 'bg-slate-400' : 'bg-brand-blue') }}"
                                 style="width: {{ round($row['count'] / $maxStage * 100) }}%"></div>
                        </div>
                    </a>
                @endforeach
            </div>
        </x-card>

        {{-- Follow-ups --}}
        <x-card class="lg:col-span-2">
            <div class="mb-4 flex items-center justify-between">
                <flux:heading>{{ __('Upcoming follow-ups') }}</flux:heading>
                <flux:button :href="route('tasks.index')" size="sm" variant="ghost" icon-trailing="arrow-right" wire:navigate>{{ __('All tasks') }}</flux:button>
            </div>

            @forelse ($this->followUps as $task)
                <div wire:key="fu-{{ $task->id }}" class="flex items-start gap-3 border-t border-slate-100 py-3 first:border-t-0 first:pt-0 dark:border-slate-800">
                    <flux:checkbox wire:click="completeTask({{ $task->id }})" :aria-label="__('Mark complete')" />
                    <div class="min-w-0 flex-1">
                        <div class="truncate text-sm font-medium text-slate-900 dark:text-white">{{ $task->title }}</div>
                        @if ($task->lead)
                            <a href="{{ route('leads.show', $task->lead) }}" wire:navigate class="truncate text-xs text-slate-500 hover:text-brand-blue">{{ $task->lead->name }}</a>
                        @endif
                    </div>
                    <span class="shrink-0 text-xs font-medium {{ $task->isOverdue() ? 'text-red-600' : ($task->isDueToday() ? 'text-amber-600' : 'text-slate-500') }}">
                        {{ $task->isOverdue() ? __('Overdue') : ($task->isDueToday() ? __('Today') : $task->due_date->format('M j')) }}
                    </span>
                </div>
            @empty
                <div class="py-8 text-center">
                    <flux:icon.check-circle class="mx-auto size-8 text-brand-success" />
                    <flux:text class="mt-2">{{ __('You’re all caught up.') }}</flux:text>
                </div>
            @endforelse
        </x-card>
    </div>

    {{-- Recent activity --}}
    <x-card class="mt-6">
        <flux:heading class="mb-4">{{ __('Recent activity') }}</flux:heading>

        @forelse ($this->recentActivity as $activity)
            <div wire:key="act-{{ $activity->id }}" class="flex items-start gap-3 border-t border-slate-100 py-3 first:border-t-0 first:pt-0 dark:border-slate-800">
                <span class="mt-0.5 flex size-7 shrink-0 items-center justify-center rounded-full bg-slate-100 text-slate-500 dark:bg-slate-800">
                    <flux:icon :name="$activity->type->icon()" variant="micro" />
                </span>
                <div class="min-w-0 flex-1 text-sm">
                    <a href="{{ route('leads.show', $activity->lead_id) }}" wire:navigate class="font-medium text-slate-900 hover:text-brand-blue dark:text-white">{{ $activity->lead->name }}</a>
                    <span class="text-slate-600 dark:text-slate-400">· {{ $activity->description }}</span>
                    <div class="text-xs text-slate-500">
                        {{ $activity->user?->name ?? __('System') }} · {{ $activity->created_at?->diffForHumans() }}
                    </div>
                </div>
            </div>
        @empty
            <div class="py-8 text-center">
                <flux:text>{{ __('No activity yet. Add your first lead to get started.') }}</flux:text>
                <flux:button :href="route('leads.create')" size="sm" variant="primary" icon="plus" class="mt-3" wire:navigate>{{ __('Add lead') }}</flux:button>
            </div>
        @endforelse
    </x-card>
</div>
