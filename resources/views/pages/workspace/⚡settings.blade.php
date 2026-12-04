<?php

use App\Support\WorkspaceContext;
use Flux\Flux;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use App\Livewire\WorkspaceComponent;

new #[Title('Workspace settings')] class extends WorkspaceComponent {
    public string $name = '';
    public string $timezone = 'UTC';
    public string $country = '';
    public string $industry = '';
    public string $website = '';

    public function mount(WorkspaceContext $context): void
    {
        $workspace = $context->current();
        Gate::authorize('view', $workspace);

        $this->name = $workspace->name;
        $this->timezone = $workspace->timezone;
        $this->country = (string) $workspace->country;
        $this->industry = (string) $workspace->industry;
        $this->website = (string) $workspace->website;
    }

    #[Computed]
    public function canEdit(): bool
    {
        return Gate::allows('update', app(WorkspaceContext::class)->current());
    }

    /**
     * @return list<string>
     */
    #[Computed]
    public function timezones(): array
    {
        return DateTimeZone::listIdentifiers();
    }

    public function save(WorkspaceContext $context): void
    {
        $workspace = $context->current();
        Gate::authorize('update', $workspace);

        $validated = $this->validate([
            'name' => ['required', 'string', 'max:120'],
            'timezone' => ['required', 'timezone:all'],
            'country' => ['nullable', 'string', 'size:2', 'alpha'],
            'industry' => ['nullable', 'string', 'max:50'],
            'website' => ['nullable', 'url', 'max:255'],
        ]);

        $workspace->fill([
            'name' => $validated['name'],
            'timezone' => $validated['timezone'],
            'country' => $validated['country'] ? strtoupper($validated['country']) : null,
            'industry' => $validated['industry'] ?: null,
            'website' => $validated['website'] ?: null,
        ]);
        $workspace->onboarded_at ??= now();
        $workspace->save();

        Flux::toast(variant: 'success', text: __('Workspace settings saved.'));
    }
}; ?>

<div class="mx-auto max-w-2xl">
    <x-page-header :title="__('Workspace settings')" :description="__('Details about your business.')" />

    <x-card>
        @unless ($this->canEdit)
            <flux:callout icon="lock-closed" class="mb-6" :heading="__('Only workspace Owners can change these details.')" />
        @endunless

        <form wire:submit="save" class="space-y-6">
            <fieldset @disabled(! $this->canEdit) class="space-y-6">
                <flux:input wire:model="name" :label="__('Workspace name')" required maxlength="120" />

                <flux:select wire:model="timezone" :label="__('Timezone')">
                    @foreach ($this->timezones as $tz)
                        <flux:select.option :value="$tz">{{ $tz }}</flux:select.option>
                    @endforeach
                </flux:select>

                <div class="grid gap-6 sm:grid-cols-2">
                    <flux:input wire:model="country" :label="__('Country code')" :placeholder="__('e.g. GB')" maxlength="2" />
                    <flux:input wire:model="industry" :label="__('Industry')" :placeholder="__('e.g. Digital marketing')" maxlength="50" />
                </div>

                <flux:input wire:model="website" type="url" :label="__('Website')" placeholder="https://example.com" />
            </fieldset>

            @if ($this->canEdit)
                <div class="flex justify-end">
                    <flux:button type="submit" variant="primary">{{ __('Save changes') }}</flux:button>
                </div>
            @endif
        </form>
    </x-card>
</div>
