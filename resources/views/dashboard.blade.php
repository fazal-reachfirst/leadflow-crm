<x-layouts::app :title="__('Dashboard')">
    <x-page-header
        :title="__('Welcome, :name', ['name' => auth()->user()->name])"
        :description="__('Never lose a lead. Never miss a follow-up.')"
    />

    {{-- Placeholder until the CRM dashboard is built in a later milestone. --}}
    <x-card class="flex flex-col items-center gap-3 py-12 text-center">
        <div class="flex size-12 items-center justify-center rounded-full bg-brand-sky/15 text-brand-blue">
            <x-app-logo-icon class="size-6" />
        </div>
        <flux:heading size="lg">{{ __('Your workspace is ready') }}</flux:heading>
        <flux:text class="max-w-md">
            {{ __('Leads, pipelines, follow-ups and quotations will appear here as they are added.') }}
        </flux:text>
    </x-card>
</x-layouts::app>
