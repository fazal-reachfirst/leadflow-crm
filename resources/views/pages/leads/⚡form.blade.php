<?php

use App\Enums\LeadSource;
use App\Enums\LeadStatus;
use App\Models\Lead;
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

new class extends WorkspaceComponent {
    #[Locked]
    public ?int $leadId = null;

    public string $name = '';
    public string $company = '';
    public string $email = '';
    public string $phone = '';
    public string $source = 'website';
    public string $status = 'new';
    public string $service = '';
    public string $estimated_value = '';
    public string $notes = '';
    public string $assigned_to = '';

    public function mount(?Lead $lead = null): void
    {
        if ($lead === null || ! $lead->exists) {
            Gate::authorize('create', Lead::class);
            $this->assigned_to = (string) auth()->id();

            return;
        }

        Gate::authorize('update', $lead);

        $this->leadId = $lead->id;
        $this->fill([
            'name' => $lead->name,
            'company' => (string) $lead->company,
            'email' => (string) $lead->email,
            'phone' => (string) $lead->phone,
            'source' => $lead->source->value,
            'status' => $lead->status->value,
            'service' => (string) $lead->service,
            'estimated_value' => (string) $lead->estimated_value,
            'notes' => (string) $lead->notes,
            'assigned_to' => (string) $lead->assigned_to,
        ]);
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
        $lead = $this->leadId === null ? null : Lead::query()->findOrFail($this->leadId);
        $lead === null ? Gate::authorize('create', Lead::class) : Gate::authorize('update', $lead);

        $validated = $this->validate([
            'name' => ['required', 'string', 'max:120'],
            'company' => ['nullable', 'string', 'max:120'],
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:40'],
            'source' => ['required', Rule::enum(LeadSource::class)],
            'status' => ['required', Rule::enum(LeadStatus::class)],
            'service' => ['nullable', 'string', 'max:120'],
            'estimated_value' => ['nullable', 'numeric', 'min:0', 'max:9999999999'],
            'notes' => ['nullable', 'string', 'max:5000'],
            // Only members of this workspace can be assigned (scoped exists rule).
            'assigned_to' => ['nullable', 'integer', WorkspaceRules::member()],
        ]);

        $data = array_map(fn ($v) => $v === '' ? null : $v, $validated);

        if ($lead === null) {
            $lead = Lead::create($data);
            Flux::toast(variant: 'success', text: __('Lead created.'));
        } else {
            $lead->update($data);
            Flux::toast(variant: 'success', text: __('Lead updated.'));
        }

        $this->redirectRoute('leads.show', $lead, navigate: true);
    }

    public function render()
    {
        return $this->view()->title($this->leadId ? __('Edit lead') : __('Add lead'));
    }
}; ?>

<div class="mx-auto max-w-3xl">
    <flux:breadcrumbs class="mb-4">
        <flux:breadcrumbs.item :href="route('leads.index')" wire:navigate>{{ __('Leads') }}</flux:breadcrumbs.item>
        <flux:breadcrumbs.item>{{ $leadId ? __('Edit') : __('New lead') }}</flux:breadcrumbs.item>
    </flux:breadcrumbs>

    <x-page-header :title="$leadId ? __('Edit lead') : __('Add lead')" :description="__('Contact details and where this enquiry came from.')" />

    <form wire:submit="save">
        <x-card class="space-y-6">
            <div class="grid gap-6 sm:grid-cols-2">
                <flux:input wire:model="name" :label="__('Contact name')" required maxlength="120" autofocus />
                <flux:input wire:model="company" :label="__('Company')" maxlength="120" />
                <flux:input wire:model="email" type="email" :label="__('Email')" maxlength="255" />
                <flux:input wire:model="phone" type="tel" :label="__('Phone')" maxlength="40" />
            </div>

            <flux:separator variant="subtle" />

            <div class="grid gap-6 sm:grid-cols-2">
                <flux:select wire:model="source" :label="__('Source')">
                    @foreach (\App\Enums\LeadSource::options() as $value => $label)
                        <flux:select.option :value="$value">{{ $label }}</flux:select.option>
                    @endforeach
                </flux:select>

                <flux:select wire:model="status" :label="__('Pipeline stage')">
                    @foreach (\App\Enums\LeadStatus::options() as $value => $label)
                        <flux:select.option :value="$value">{{ $label }}</flux:select.option>
                    @endforeach
                </flux:select>

                <flux:input wire:model="service" :label="__('Service interested in')" :placeholder="__('e.g. Website redesign')" maxlength="120" />
                <flux:input wire:model="estimated_value" type="number" step="0.01" min="0" :label="__('Estimated value')" placeholder="0.00" />

                <flux:select wire:model="assigned_to" :label="__('Assigned to')">
                    <flux:select.option value="">{{ __('Unassigned') }}</flux:select.option>
                    @foreach ($this->members as $member)
                        <flux:select.option :value="$member->id">{{ $member->name }}</flux:select.option>
                    @endforeach
                </flux:select>
            </div>

            <flux:textarea wire:model="notes" :label="__('Notes')" rows="4" maxlength="5000" />

            <div class="flex justify-end gap-2">
                <flux:button :href="$leadId ? route('leads.show', $leadId) : route('leads.index')" variant="ghost" wire:navigate>{{ __('Cancel') }}</flux:button>
                <flux:button type="submit" variant="primary" data-test="save-lead-button">{{ $leadId ? __('Save changes') : __('Create lead') }}</flux:button>
            </div>
        </x-card>
    </form>
</div>
