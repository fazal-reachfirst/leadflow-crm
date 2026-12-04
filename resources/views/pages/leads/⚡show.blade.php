<?php

use App\Enums\ActivityType;
use App\Enums\LeadStatus;
use App\Models\Lead;
use App\Models\Task;
use Flux\Flux;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use App\Livewire\WorkspaceComponent;

new class extends WorkspaceComponent {
    #[Locked]
    public int $leadId;

    public string $note = '';

    public function mount(Lead $lead): void
    {
        Gate::authorize('view', $lead);

        $this->leadId = $lead->id;
    }

    /**
     * Re-loaded through WorkspaceScope and re-authorized on every request.
     */
    #[Computed]
    public function lead(): Lead
    {
        $lead = Lead::query()->with('assignee')->findOrFail($this->leadId);
        Gate::authorize('view', $lead);

        return $lead;
    }

    /**
     * @return \Illuminate\Support\Collection<int, Task>
     */
    #[Computed]
    public function tasks()
    {
        return $this->lead->tasks()->with('assignee')
            ->orderByRaw('completed_at is not null')
            ->orderBy('due_date')
            ->get();
    }

    /**
     * @return \Illuminate\Support\Collection<int, \App\Models\Activity>
     */
    #[Computed]
    public function activities()
    {
        return $this->lead->activities()->with('user')->latest('id')->get();
    }

    public function changeStage(string $status): void
    {
        Gate::authorize('update', $this->lead);

        $validated = validator(['status' => $status], ['status' => ['required', Rule::enum(LeadStatus::class)]])->validate();

        $this->lead->update(['status' => $validated['status']]);
        unset($this->lead, $this->activities);

        Flux::toast(variant: 'success', text: __('Moved to :stage.', ['stage' => $this->lead->status->label()]));
    }

    public function addNote(): void
    {
        Gate::authorize('update', $this->lead);

        $this->validate(['note' => ['required', 'string', 'max:2000']]);

        $this->lead->recordActivity(ActivityType::Note, trim($this->note));
        $this->reset('note');
        unset($this->activities);
    }

    public function toggleTask(int $taskId): void
    {
        $task = $this->lead->tasks()->findOrFail($taskId);
        Gate::authorize('update', $task);

        $task->isCompleted() ? $task->reopen() : $task->complete();
        unset($this->tasks, $this->activities);
    }

    public function delete(): void
    {
        Gate::authorize('delete', $this->lead);

        $this->lead->delete();

        Flux::toast(variant: 'success', text: __('Lead deleted.'));
        $this->redirectRoute('leads.index', navigate: true);
    }

    #[On('task-saved')]
    public function refreshTasks(): void
    {
        unset($this->tasks, $this->activities);
    }

    public function render()
    {
        return $this->view()->title($this->lead->name);
    }
}; ?>

@php($lead = $this->lead)

<div>
    <flux:breadcrumbs class="mb-4">
        <flux:breadcrumbs.item :href="route('leads.index')" wire:navigate>{{ __('Leads') }}</flux:breadcrumbs.item>
        <flux:breadcrumbs.item>{{ $lead->name }}</flux:breadcrumbs.item>
    </flux:breadcrumbs>

    <x-page-header :title="$lead->name" :description="collect([$lead->company, $lead->service])->filter()->join(' · ')">
        <x-slot:actions>
            <flux:button :href="route('leads.edit', $lead)" icon="pencil-square" wire:navigate>{{ __('Edit') }}</flux:button>
            <flux:modal.trigger name="delete-lead">
                <flux:button variant="ghost" icon="trash" :aria-label="__('Delete lead')" />
            </flux:modal.trigger>
        </x-slot:actions>
    </x-page-header>

    {{-- Stage bar --}}
    <x-card class="mb-6 !p-3">
        <div class="flex gap-1 overflow-x-auto">
            @foreach (\App\Enums\LeadStatus::cases() as $stage)
                <button type="button"
                        wire:click="changeStage('{{ $stage->value }}')"
                        data-test="stage-{{ $stage->value }}"
                        @class([
                            'shrink-0 rounded-lg px-3 py-2 text-sm font-medium transition',
                            'bg-brand-blue text-white' => $lead->status === $stage && $stage !== \App\Enums\LeadStatus::Lost,
                            'bg-slate-500 text-white' => $lead->status === $stage && $stage === \App\Enums\LeadStatus::Lost,
                            'text-slate-600 hover:bg-slate-100 dark:text-slate-300 dark:hover:bg-slate-800' => $lead->status !== $stage,
                        ])>
                    {{ $stage->label() }}
                </button>
            @endforeach
        </div>
    </x-card>

    <div class="grid gap-6 lg:grid-cols-3">
        <div class="space-y-6 lg:col-span-1">
            <x-card>
                <flux:heading class="mb-4">{{ __('Details') }}</flux:heading>
                <dl class="space-y-3 text-sm">
                    @foreach ([
                        __('Stage') => null,
                        __('Email') => $lead->email,
                        __('Phone') => $lead->phone,
                        __('Source') => $lead->source->label(),
                        __('Estimated value') => $lead->estimated_value !== null ? number_format((float) $lead->estimated_value, 2) : null,
                        __('Assigned to') => $lead->assignee?->name,
                        __('Added') => $lead->created_at?->format('M j, Y'),
                    ] as $label => $value)
                        <div class="flex justify-between gap-4">
                            <dt class="text-slate-500">{{ $label }}</dt>
                            <dd class="truncate text-right font-medium text-slate-900 dark:text-white">
                                @if ($label === __('Stage'))
                                    <flux:badge size="sm" :color="$lead->status->color()">{{ $lead->status->label() }}</flux:badge>
                                @elseif ($label === __('Email') && $value)
                                    <a href="mailto:{{ $value }}" class="hover:text-brand-blue">{{ $value }}</a>
                                @elseif ($label === __('Phone') && $value)
                                    <a href="tel:{{ $value }}" class="hover:text-brand-blue">{{ $value }}</a>
                                @else
                                    {{ $value ?? '—' }}
                                @endif
                            </dd>
                        </div>
                    @endforeach
                </dl>

                @if ($lead->notes)
                    <flux:separator variant="subtle" class="my-4" />
                    <flux:text class="whitespace-pre-line text-sm">{{ $lead->notes }}</flux:text>
                @endif
            </x-card>

            <x-card>
                <div class="mb-4 flex items-center justify-between">
                    <flux:heading>{{ __('Tasks') }}</flux:heading>
                    <flux:modal.trigger name="add-task">
                        <flux:button size="sm" icon="plus" data-test="add-task-button">{{ __('Add task') }}</flux:button>
                    </flux:modal.trigger>
                </div>

                @forelse ($this->tasks as $task)
                    <div wire:key="task-{{ $task->id }}" class="flex items-start gap-3 border-t border-slate-100 py-3 first:border-t-0 first:pt-0 dark:border-slate-800">
                        <flux:checkbox :checked="$task->isCompleted()" wire:click="toggleTask({{ $task->id }})" :aria-label="__('Toggle complete')" />
                        <div class="min-w-0 flex-1">
                            <div @class(['text-sm font-medium', 'text-slate-400 line-through' => $task->isCompleted(), 'text-slate-900 dark:text-white' => ! $task->isCompleted()])>{{ $task->title }}</div>
                            <div class="mt-0.5 flex flex-wrap items-center gap-2 text-xs text-slate-500">
                                <span @class(['font-medium text-red-600' => $task->isOverdue()])>{{ $task->due_date->format('M j') }}</span>
                                <flux:badge size="sm" :color="$task->priority->color()">{{ $task->priority->label() }}</flux:badge>
                            </div>
                        </div>
                    </div>
                @empty
                    <flux:text class="text-sm">{{ __('No tasks yet. Schedule a follow-up so this lead isn’t forgotten.') }}</flux:text>
                @endforelse
            </x-card>
        </div>

        {{-- Activity --}}
        <x-card class="lg:col-span-2">
            <flux:heading class="mb-4">{{ __('Activity') }}</flux:heading>

            <form wire:submit="addNote" class="mb-6 flex flex-col gap-2 sm:flex-row sm:items-start">
                <div class="flex-1">
                    <flux:textarea wire:model="note" rows="2" :placeholder="__('Log a call, email, meeting or note…')" maxlength="2000" />
                </div>
                <flux:button type="submit" variant="primary">{{ __('Add note') }}</flux:button>
            </form>

            <ol class="relative space-y-5 border-s border-slate-200 ps-6 dark:border-slate-800">
                @foreach ($this->activities as $activity)
                    <li wire:key="activity-{{ $activity->id }}" class="relative">
                        <span class="absolute -start-[2.15rem] flex size-7 items-center justify-center rounded-full bg-white ring-1 ring-slate-200 dark:bg-slate-900 dark:ring-slate-700">
                            <flux:icon :name="$activity->type->icon()" variant="micro" class="text-slate-500" />
                        </span>
                        <div @class(['text-sm', 'rounded-lg bg-slate-50 p-3 whitespace-pre-line dark:bg-slate-800/50' => $activity->type === \App\Enums\ActivityType::Note])>{{ $activity->description }}</div>
                        <div class="mt-1 text-xs text-slate-500">
                            {{ $activity->user?->name ?? __('System') }} · <time datetime="{{ $activity->created_at?->toIso8601String() }}">{{ $activity->created_at?->diffForHumans() }}</time>
                        </div>
                    </li>
                @endforeach
            </ol>
        </x-card>
    </div>

    <flux:modal name="add-task" class="w-full max-w-lg">
        <livewire:pages::tasks.task-form :lead-id="$lead->id" :key="'task-form-'.$lead->id" />
    </flux:modal>

    <flux:modal name="delete-lead" class="max-w-md">
        <div class="space-y-6">
            <div>
                <flux:heading size="lg">{{ __('Delete this lead?') }}</flux:heading>
                <flux:text class="mt-2">{{ __('The lead, its tasks and its activity history will be permanently deleted.') }}</flux:text>
            </div>
            <div class="flex justify-end gap-2">
                <flux:modal.close><flux:button variant="ghost">{{ __('Cancel') }}</flux:button></flux:modal.close>
                <flux:button variant="danger" wire:click="delete">{{ __('Delete lead') }}</flux:button>
            </div>
        </div>
    </flux:modal>
</div>
