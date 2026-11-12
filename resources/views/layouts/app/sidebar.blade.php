<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        @include('partials.head')
    </head>
    <body class="min-h-screen bg-surface font-sans text-slate-900 antialiased dark:text-slate-100">
        {{-- The `dark` class scopes Flux's light-on-dark styles to the navy sidebar only. --}}
        <flux:sidebar sticky collapsible="mobile" class="dark border-e border-white/10 bg-brand-navy">
            <flux:sidebar.header>
                <x-app-logo :sidebar="true" href="{{ route('dashboard') }}" wire:navigate />
                <flux:sidebar.collapse class="lg:hidden" />
            </flux:sidebar.header>

            <flux:sidebar.nav>
                <flux:sidebar.item icon="layout-dashboard" :href="route('dashboard')" :current="request()->routeIs('dashboard')" wire:navigate>
                    {{ __('Dashboard') }}
                </flux:sidebar.item>
            </flux:sidebar.nav>

            <flux:spacer />

            <x-desktop-user-menu class="hidden lg:block" />
        </flux:sidebar>

        {{-- Mobile top bar --}}
        <flux:header class="border-b border-slate-200 bg-white lg:hidden dark:border-slate-800 dark:bg-slate-900">
            <flux:sidebar.toggle class="lg:hidden" icon="menu" inset="left" />

            <x-app-logo href="{{ route('dashboard') }}" class="ms-2" wire:navigate />

            <flux:spacer />

            <flux:dropdown position="top" align="end">
                <flux:profile
                    :initials="auth()->user()->initials()"
                    icon-trailing="chevron-down"
                />

                <x-user-menu />
            </flux:dropdown>
        </flux:header>

        {{ $slot }}

        @persist('toast')
            <flux:toast.group>
                <flux:toast />
            </flux:toast.group>
        @endpersist

        @fluxScripts
    </body>
</html>
