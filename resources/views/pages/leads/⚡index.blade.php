<?php

use App\Enums\LeadSource;
use App\Enums\LeadStatus;
use App\Models\Lead;
use Flux\Flux;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use App\Livewire\WorkspaceComponent;
use Livewire\WithPagination;

new #[Title('Leads')] class extends WorkspaceComponent {
    use WithPagination;

    #[Url(except: '')]
    public string $search = '';

    #[Url(except: '')]
    public string $status = '';

    #[Url(except: '')]
    public string $source = '';

    public ?int $deletingId = null;

    public function mount(): void
    {
        Gate::authorize('viewAny', Lead::class);
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['search', 'status', 'source'], true)) {
            $this->resetPage();
        }
    }

    public function clearFilters(): void
    {
        $this->reset('search', 'status', 'source');
        $this->resetPage();
    }

    /**
     * @return LengthAwarePaginator<int, Lead>
     */
    #[Computed]
    public function leads(): LengthAwarePaginator
    {
        // Ignore filter values that aren't valid options (they come from the URL).
        $status = LeadStatus::tryFrom($this->status);
        $source = LeadSource::tryFrom($this->source);
        $search = trim($this->search);

        return Lead::query()
            ->with('assignee')
            ->when($search !== '', function (Builder $q) use ($search) {
                $q->where(function (Builder $q) use ($search) {
                    foreach (['name', 'company', 'email', 'phone'] as $column) {
                        $q->orWhere($column, 'like', '%'.addcslashes($search, '%_\\').'%');
                    }
                });
            })
            ->when($status, fn (Builder $q) => $q->where('status', $status))
            ->when($source, fn (Builder $q) => $q->where('source', $source))
            ->latest('id')
            ->paginate(15);
    }

    public function confirmDelete(int $leadId): void
    {
        $lead = Lead::query()->findOrFail($leadId);
        Gate::authorize('delete', $lead);

        $this->deletingId = $lead->id;
        Flux::modal('delete-lead')->show();
    }

    public function delete(): void
    {
        $lead = Lead::query()->findOrFail($this->deletingId);
        Gate::authorize('delete', $lead);

        $lead->delete();
        $this->deletingId = null;
        Flux::modal('delete-lead')->close();
        Flux::toast(variant: 'success', text: __('Lead deleted.'));
    }
}; ?>

<div>
    <x-page-header :title="__('Leads')" :description="__('Everyone who has enquired about your services.')">
        <x-slot:actions>
            <flux:button :href="route('leads.create')" variant="primary" icon="plus" wire:navigate>{{ __('Add lead') }}</flux:button>
        </x-slot:actions>
    </x-page-header>

    <x-card class="!p-0">
        {{-- Filters --}}
        <div class="flex flex-col gap-3 border-b border-slate-200 p-4 sm:flex-row sm:items-center dark:border-slate-800">
            <div class="flex-1">
                <flux:input wire:model.live.debounce.300ms="search" icon="magnifying-glass" :placeholder="__('Search name, company, email or phone')" clearable />
            </div>
            <div class="grid grid-cols-2 gap-3 sm:flex">
                <flux:select wire:model.live="status" class="sm:w-44">
                    <flux:select.option value="">{{ __('All stages') }}</flux:select.option>
                    @foreach (\App\Enums\LeadStatus::options() as $value => $label)
                        <flux:select.option :value="$value">{{ $label }}</flux:select.option>
                    @endforeach
                </flux:select>
                <flux:select wire:model.live="source" class="sm:w-44">
                    <flux:select.option value="">{{ __('All sources') }}</flux:select.option>
                    @foreach (\App\Enums\LeadSource::options() as $value => $label)
                        <flux:select.option :value="$value">{{ $label }}</flux:select.option>
                    @endforeach
                </flux:select>
            </div>
        </div>

        @if ($this->leads->isEmpty())
            <div class="flex flex-col items-center gap-3 px-6 py-16 text-center">
                <span class="flex size-12 items-center justify-center rounded-full bg-brand-sky/15 text-brand-blue">
                    <flux:icon.users />
                </span>
                @if ($search !== '' || $status !== '' || $source !== '')
                    <flux:heading>{{ __('No leads match your filters') }}</flux:heading>
                    <flux:button size="sm" wire:click="clearFilters">{{ __('Clear filters') }}</flux:button>
                @else
                    <flux:heading>{{ __('No leads yet') }}</flux:heading>
                    <flux:text class="max-w-sm">{{ __('Add your first lead to start tracking enquiries through your pipeline.') }}</flux:text>
                    <flux:button :href="route('leads.create')" variant="primary" size="sm" icon="plus" wire:navigate>{{ __('Add lead') }}</flux:button>
                @endif
            </div>
        @else
            <div class="overflow-x-auto">
                <table class="min-w-full text-sm">
                    <thead class="bg-slate-50 text-left text-xs font-medium uppercase tracking-wide text-slate-500 dark:bg-slate-800/50">
                        <tr>
                            <th class="px-4 py-3">{{ __('Lead') }}</th>
                            <th class="px-4 py-3">{{ __('Stage') }}</th>
                            <th class="hidden px-4 py-3 md:table-cell">{{ __('Source') }}</th>
                            <th class="hidden px-4 py-3 lg:table-cell">{{ __('Assigned to') }}</th>
                            <th class="hidden px-4 py-3 text-right sm:table-cell">{{ __('Value') }}</th>
                            <th class="hidden px-4 py-3 lg:table-cell">{{ __('Added') }}</th>
                            <th class="sticky end-0 bg-slate-50 px-2 py-3 sm:px-4 dark:bg-slate-800"><span class="sr-only">{{ __('Actions') }}</span></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                        @foreach ($this->leads as $lead)
                            <tr wire:key="lead-{{ $lead->id }}" class="hover:bg-slate-50/60 dark:hover:bg-slate-800/40">
                                <td class="px-4 py-3">
                                    <a href="{{ route('leads.show', $lead) }}" wire:navigate class="font-medium text-slate-900 hover:text-brand-blue dark:text-white">{{ $lead->name }}</a>
                                    <div class="text-xs text-slate-500">{{ $lead->company ?? $lead->email }}</div>
                                </td>
                                <td class="px-4 py-3"><flux:badge size="sm" :color="$lead->status->color()">{{ $lead->status->label() }}</flux:badge></td>
                                <td class="hidden px-4 py-3 text-slate-600 md:table-cell dark:text-slate-400">{{ $lead->source->label() }}</td>
                                <td class="hidden px-4 py-3 text-slate-600 lg:table-cell dark:text-slate-400">{{ $lead->assignee?->name ?? '—' }}</td>
                                <td class="hidden px-4 py-3 text-right tabular-nums text-slate-700 sm:table-cell dark:text-slate-300">{{ $lead->estimated_value !== null ? number_format((float) $lead->estimated_value, 2) : '—' }}</td>
                                <td class="hidden px-4 py-3 text-slate-500 lg:table-cell">{{ $lead->created_at?->format('M j, Y') }}</td>
                                {{-- Pinned to the right edge so the actions stay reachable when the table scrolls on phones. --}}
                                <td class="sticky end-0 bg-card px-2 py-3 text-right shadow-[-8px_0_8px_-8px_rgb(0_0_0/0.15)] sm:px-4 sm:shadow-none dark:bg-slate-900">
                                    <flux:dropdown position="bottom" align="end">
                                        <flux:button size="sm" variant="ghost" icon="ellipsis-horizontal" :aria-label="__('Actions')" />
                                        <flux:menu>
                                            <flux:menu.item :href="route('leads.show', $lead)" icon="eye" wire:navigate>{{ __('View') }}</flux:menu.item>
                                            <flux:menu.item :href="route('leads.edit', $lead)" icon="pencil-square" wire:navigate>{{ __('Edit') }}</flux:menu.item>
                                            <flux:menu.separator />
                                            <flux:menu.item variant="danger" icon="trash" wire:click="confirmDelete({{ $lead->id }})">{{ __('Delete') }}</flux:menu.item>
                                        </flux:menu>
                                    </flux:dropdown>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            <div class="border-t border-slate-200 px-4 py-3 dark:border-slate-800">
                <flux:pagination :paginator="$this->leads" />
            </div>
        @endif
    </x-card>

    <flux:modal name="delete-lead" class="max-w-md">
        <div class="space-y-6">
            <div>
                <flux:heading size="lg">{{ __('Delete this lead?') }}</flux:heading>
                <flux:text class="mt-2">{{ __('The lead, its tasks and its activity history will be permanently deleted.') }}</flux:text>
            </div>
            <div class="flex justify-end gap-2">
                <flux:modal.close><flux:button variant="ghost">{{ __('Cancel') }}</flux:button></flux:modal.close>
                <flux:button variant="danger" wire:click="delete" data-test="confirm-delete-lead">{{ __('Delete lead') }}</flux:button>
            </div>
        </div>
    </flux:modal>
</div>
