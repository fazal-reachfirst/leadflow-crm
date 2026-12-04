<?php

use App\Enums\LeadStatus;
use App\Models\Lead;
use Flux\Flux;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use App\Livewire\WorkspaceComponent;

new #[Title('Pipeline')] class extends WorkspaceComponent {
    public function mount(): void
    {
        Gate::authorize('viewAny', Lead::class);
    }

    /**
     * @return Collection<string, Collection<int, Lead>>
     */
    #[Computed]
    public function columns(): Collection
    {
        $leads = Lead::query()->with('assignee')->latest('updated_at')->get()->groupBy(fn (Lead $l) => $l->status->value);

        return collect(LeadStatus::cases())->mapWithKeys(fn (LeadStatus $s) => [$s->value => $leads->get($s->value, collect())]);
    }

    public function move(int $leadId, string $status): void
    {
        $lead = Lead::query()->findOrFail($leadId);
        Gate::authorize('update', $lead);

        $validated = validator(['status' => $status], ['status' => ['required', Rule::enum(LeadStatus::class)]])->validate();

        $lead->update(['status' => $validated['status']]);
        unset($this->columns);

        Flux::toast(variant: 'success', text: __(':name moved to :stage.', ['name' => $lead->name, 'stage' => $lead->status->label()]));
    }
}; ?>

<div>
    <x-page-header :title="__('Pipeline')" :description="__('Move leads through your sales stages.')">
        <x-slot:actions>
            <flux:button :href="route('leads.create')" variant="primary" icon="plus" wire:navigate>{{ __('Add lead') }}</flux:button>
        </x-slot:actions>
    </x-page-header>

    <div class="-mx-4 overflow-x-auto px-4 pb-4 sm:-mx-6 sm:px-6 lg:-mx-8 lg:px-8">
        <div class="flex gap-4">
            @foreach ($this->columns as $value => $leads)
                @php($stage = \App\Enums\LeadStatus::from($value))
                <section wire:key="col-{{ $value }}" class="flex w-72 shrink-0 flex-col rounded-xl bg-slate-100/80 dark:bg-slate-800/40">
                    <header class="flex items-center justify-between px-3 pt-3 pb-2">
                        <div class="flex items-center gap-2">
                            <flux:badge size="sm" :color="$stage->color()">{{ $stage->label() }}</flux:badge>
                            <span class="text-sm tabular-nums text-slate-500">{{ $leads->count() }}</span>
                        </div>
                        <span class="text-xs tabular-nums text-slate-500">{{ number_format((float) $leads->sum('estimated_value'), 0) }}</span>
                    </header>

                    <div class="flex flex-1 flex-col gap-2 px-2 pb-2">
                        @forelse ($leads as $lead)
                            <article wire:key="card-{{ $lead->id }}" class="rounded-lg border border-slate-200 bg-card p-3 shadow-xs dark:border-slate-700">
                                <div class="flex items-start justify-between gap-2">
                                    <a href="{{ route('leads.show', $lead) }}" wire:navigate class="min-w-0">
                                        <div class="truncate text-sm font-medium text-slate-900 hover:text-brand-blue dark:text-white">{{ $lead->name }}</div>
                                        @if ($lead->company)
                                            <div class="truncate text-xs text-slate-500">{{ $lead->company }}</div>
                                        @endif
                                    </a>

                                    <flux:dropdown position="bottom" align="end">
                                        <flux:button size="xs" variant="ghost" icon="arrows-right-left" :aria-label="__('Move to stage')" />
                                        <flux:menu>
                                            <flux:menu.heading>{{ __('Move to') }}</flux:menu.heading>
                                            @foreach (\App\Enums\LeadStatus::cases() as $target)
                                                @continue($target === $stage)
                                                <flux:menu.item wire:click="move({{ $lead->id }}, '{{ $target->value }}')">{{ $target->label() }}</flux:menu.item>
                                            @endforeach
                                        </flux:menu>
                                    </flux:dropdown>
                                </div>

                                <div class="mt-3 flex items-center justify-between text-xs text-slate-500">
                                    <span>{{ $lead->estimated_value !== null ? number_format((float) $lead->estimated_value, 0) : '—' }}</span>
                                    @if ($lead->assignee)
                                        <flux:avatar size="xs" :name="$lead->assignee->name" :initials="$lead->assignee->initials()" />
                                    @endif
                                </div>
                            </article>
                        @empty
                            <div class="rounded-lg border border-dashed border-slate-300 px-3 py-6 text-center text-xs text-slate-500 dark:border-slate-700">
                                {{ __('No leads') }}
                            </div>
                        @endforelse
                    </div>
                </section>
            @endforeach
        </div>
    </div>
</div>
