<?php

use App\Enums\TaskPriority;
use App\Models\Lead;
use App\Models\Task;
use App\Models\User;
use App\Support\WorkspaceContext;
use App\Support\WorkspaceRules;
use Flux\Flux;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use App\Livewire\WorkspaceComponent;

/*
| Create-task form, used in a modal on the lead page (fixed lead) and on the
| tasks page (lead chosen from a list).
*/
new class extends WorkspaceComponent {
    #[Locked]
    public ?int $leadId = null;

    public string $title = '';
    public string $due_date = '';
    public string $priority = 'medium';
    public string $lead_id = '';
    public string $assigned_to = '';
    public string $description = '';

    public function mount(?int $leadId = null): void
    {
        Gate::authorize('create', Task::class);

        $this->leadId = $leadId;
        $this->resetForm();
    }

    private function resetForm(): void
    {
        $this->reset('title', 'description');
        $this->due_date = Task::localToday()->addDay()->toDateString();
        $this->priority = TaskPriority::Medium->value;
        $this->lead_id = (string) $this->leadId;
        $this->assigned_to = (string) auth()->id();
    }

    /**
     * @return Collection<int, Lead>
     */
    #[Computed]
    public function leads(): Collection
    {
        return Lead::query()->orderBy('name')->get(['id', 'name', 'company']);
    }

    /**
     * @return Collection<int, User>
     */
    #[Computed]
    public function members(): Collection
    {
        return app(WorkspaceContext::class)->current()->members()->orderBy('name')->get();
    }

    public function save(): void
    {
        Gate::authorize('create', Task::class);

        if ($this->leadId !== null) {
            $this->lead_id = (string) $this->leadId;
        }

        $validated = $this->validate([
            'title' => ['required', 'string', 'max:160'],
            'due_date' => ['required', 'date'],
            'priority' => ['required', Rule::enum(TaskPriority::class)],
            // Scoped exists rules: the lead and assignee must be in this workspace.
            'lead_id' => ['nullable', 'integer', WorkspaceRules::exists('leads')],
            'assigned_to' => ['nullable', 'integer', WorkspaceRules::member()],
            'description' => ['nullable', 'string', 'max:2000'],
        ]);

        Task::create(array_map(fn ($v) => $v === '' ? null : $v, $validated));

        $this->resetForm();
        $this->resetValidation();
        $this->dispatch('task-saved');
        Flux::modals()->close();
        Flux::toast(variant: 'success', text: __('Task added.'));
    }
}; ?>

<form wire:submit="save" class="space-y-5">
    <flux:heading size="lg">{{ __('Add task') }}</flux:heading>

    <flux:input wire:model="title" :label="__('Task')" :placeholder="__('e.g. Call to discuss the proposal')" required maxlength="160" />

    <div class="grid gap-5 sm:grid-cols-2">
        <flux:input wire:model="due_date" type="date" :label="__('Due date')" required />
        <flux:select wire:model="priority" :label="__('Priority')">
            @foreach (\App\Enums\TaskPriority::options() as $value => $label)
                <flux:select.option :value="$value">{{ $label }}</flux:select.option>
            @endforeach
        </flux:select>
    </div>

    @if ($leadId === null)
        <flux:select wire:model="lead_id" :label="__('Lead')">
            <flux:select.option value="">{{ __('No lead') }}</flux:select.option>
            @foreach ($this->leads as $lead)
                <flux:select.option :value="$lead->id">{{ $lead->name }}{{ $lead->company ? ' — '.$lead->company : '' }}</flux:select.option>
            @endforeach
        </flux:select>
    @endif

    <flux:select wire:model="assigned_to" :label="__('Assigned to')">
        <flux:select.option value="">{{ __('Unassigned') }}</flux:select.option>
        @foreach ($this->members as $member)
            <flux:select.option :value="$member->id">{{ $member->name }}</flux:select.option>
        @endforeach
    </flux:select>

    <flux:textarea wire:model="description" :label="__('Details')" rows="2" maxlength="2000" />

    <div class="flex justify-end gap-2">
        <flux:modal.close><flux:button variant="ghost">{{ __('Cancel') }}</flux:button></flux:modal.close>
        <flux:button type="submit" variant="primary" data-test="save-task-button">{{ __('Add task') }}</flux:button>
    </div>
</form>
