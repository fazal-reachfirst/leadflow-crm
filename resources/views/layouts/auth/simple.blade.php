<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        @include('partials.head')
    </head>
    <body class="min-h-screen bg-surface font-sans text-slate-900 antialiased dark:text-slate-100">
        <div class="flex min-h-svh flex-col items-center justify-center gap-6 px-4 py-10">
            <a href="{{ route('home') }}" class="flex items-center gap-2.5" wire:navigate>
                <span class="flex size-10 items-center justify-center rounded-lg bg-brand-blue text-white">
                    <x-app-logo-icon class="size-5" />
                </span>
                <span class="text-lg font-semibold text-brand-navy dark:text-white">{{ config('app.name') }}</span>
            </a>

            <x-card class="w-full max-w-sm">
                <div class="flex flex-col gap-6">
                    {{ $slot }}
                </div>
            </x-card>
        </div>

        @persist('toast')
            <flux:toast.group>
                <flux:toast />
            </flux:toast.group>
        @endpersist

        @fluxScripts
    </body>
</html>
