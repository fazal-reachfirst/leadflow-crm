<?php

use App\Models\Task;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use App\Livewire\WorkspaceComponent;

new #[Title('Tasks')] class extends WorkspaceComponent {
    #[Url(except: 'open')]
    public string $view = 'open';

    public function mount(): void
    {
        Gate::authorize('viewAny', Task::class);
    }

    /**
     * @return array<string, Collection<int, Task>>
     */
    #[Computed]
    public function groups(): array
    {
        if ($this->view === 'completed') {
            return [
                __('Completed') => Task::query()->whereNotNull('completed_at')->with(['lead', 'assignee'])->latest('completed_at')->limit(50)->get(),
            ];
        }

        $open = Task::query()->open()->with(['lead', 'assignee'])
            ->orderBy('due_date')
            ->orderByRaw("case priority when 'high' then 0 when 'medium' then 1 else 2 end")
            ->get();

        return [
            __('Overdue') => $open->filter->isOverdue()->values(),
            __('Due today') => $open->filter(fn (Task $t) => $t->isDueToday())->values(),
            __('Upcoming') => $open->filter(fn (Task $t) => $t->isUpcoming())->values(),
        ];
    }

    public function toggle(int $taskId): void
    {
        $task = Task::query()->findOrFail($taskId);
        Gate::authorize('update', $task);

        $task->isCompleted() ? $task->reopen() : $task->complete();
        unset($this->groups);
    }

    public function delete(int $taskId): void
    {
        $task = Task::query()->findOrFail($taskId);
        Gate::authorize('delete', $task);

        $task->delete();
        unset($this->groups);
    }

    #[On('task-saved')]
    public function refresh(): void
    {
        unset($this->groups);
    }
}; ?>

<div>
    <x-page-header :title="__('Tasks & follow-ups')" :description="__('Never miss a follow-up.')">
        <x-slot:actions>
            <flux:modal.trigger name="add-task">
                <flux:button variant="primary" icon="plus" data-test="add-task-button">{{ __('Add task') }}</flux:button>
            </flux:modal.trigger>
        </x-slot:actions>
    </x-page-header>

    <div class="mb-4 inline-flex rounded-lg bg-slate-200/70 p-1 text-sm dark:bg-slate-800">
        @foreach (['open' => __('Open'), 'completed' => __('Completed')] as $key => $label)
            <button type="button" wire:click="$set('view', '{{ $key }}')"
                    @class(['rounded-md px-3 py-1.5 font-medium transition', 'bg-white text-slate-900 shadow-xs dark:bg-slate-700 dark:text-white' => $view === $key, 'text-slate-600 dark:text-slate-400' => $view !== $key])>
                {{ $label }}
            </button>
        @endforeach
    </div>

    @php($total = collect($this->groups)->sum(fn ($g) => $g->count()))

    @if ($total === 0)
        <x-card class="flex flex-col items-center gap-3 py-16 text-center">
            <span class="flex size-12 items-center justify-center rounded-full bg-brand-success/10 text-brand-success">
                <flux:icon.check-circle />
            </span>
            <flux:heading>{{ $view === 'completed' ? __('No completed tasks yet') : __('You’re all caught up') }}</flux:heading>
            <flux:text class="max-w-sm">{{ __('Schedule calls, emails and meetings so every lead gets a timely follow-up.') }}</flux:text>
        </x-card>
    @else
        <div class="space-y-6">
            @foreach ($this->groups as $heading => $tasks)
                @continue($tasks->isEmpty())
                <x-card class="!p-0">
                    <div class="flex items-center gap-2 border-b border-slate-200 px-4 py-3 dark:border-slate-800">
                        <flux:heading @class(['text-red-600' => $heading === __('Overdue')])>{{ $heading }}</flux:heading>
                        <flux:badge size="sm">{{ $tasks->count() }}</flux:badge>
                    </div>
                    <ul class="divide-y divide-slate-100 dark:divide-slate-800">
                        @foreach ($tasks as $task)
                            <li wire:key="task-{{ $task->id }}" class="flex items-start gap-3 px-4 py-3">
                                <flux:checkbox :checked="$task->isCompleted()" wire:click="toggle({{ $task->id }})" :aria-label="__('Toggle complete')" />
                                <div class="min-w-0 flex-1">
                                    <div @class(['text-sm font-medium', 'text-slate-400 line-through' => $task->isCompleted(), 'text-slate-900 dark:text-white' => ! $task->isCompleted()])>{{ $task->title }}</div>
                                    <div class="mt-1 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-slate-500">
                                        <span @class(['font-medium text-red-600' => $task->isOverdue()])>
                                            <flux:icon.calendar variant="micro" class="inline" /> {{ $task->due_date->format('D, M j') }}
                                        </span>
                                        <flux:badge size="sm" :color="$task->priority->color()">{{ $task->priority->label() }}</flux:badge>
                                        @if ($task->lead)
                                            <a href="{{ route('leads.show', $task->lead) }}" wire:navigate class="hover:text-brand-blue">{{ $task->lead->name }}</a>
                                        @endif
                                        @if ($task->assignee)
                                            <span>{{ $task->assignee->name }}</span>
                                        @endif
                                    </div>
                                </div>
                                <flux:button size="xs" variant="ghost" icon="trash" wire:click="delete({{ $task->id }})" wire:confirm="{{ __('Delete this task?') }}" :aria-label="__('Delete task')" />
                            </li>
                        @endforeach
                    </ul>
                </x-card>
            @endforeach
        </div>
    @endif

    <flux:modal name="add-task" class="w-full max-w-lg">
        <livewire:pages::tasks.task-form />
    </flux:modal>
</div>
