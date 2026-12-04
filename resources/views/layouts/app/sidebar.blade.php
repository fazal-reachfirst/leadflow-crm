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

            <x-workspace-switcher />

            <flux:sidebar.nav>
                <flux:sidebar.item icon="layout-dashboard" :href="route('dashboard')" :current="request()->routeIs('dashboard')" wire:navigate>
                    {{ __('Dashboard') }}
                </flux:sidebar.item>
                <flux:sidebar.item icon="users" :href="route('leads.index')" :current="request()->routeIs('leads.*')" wire:navigate>
                    {{ __('Leads') }}
                </flux:sidebar.item>
                <flux:sidebar.item icon="view-columns" :href="route('pipeline')" :current="request()->routeIs('pipeline')" wire:navigate>
                    {{ __('Pipeline') }}
                </flux:sidebar.item>
                <flux:sidebar.item icon="clipboard-document-check" :href="route('tasks.index')" :current="request()->routeIs('tasks.*')" wire:navigate>
                    {{ __('Tasks') }}
                </flux:sidebar.item>
                <flux:sidebar.item icon="user-group" :href="route('workspace.members')" :current="request()->routeIs('workspace.members')" wire:navigate>
                    {{ __('Team') }}
                </flux:sidebar.item>
            </flux:sidebar.nav>

            <flux:spacer />

            <x-desktop-user-menu class="hidden lg:block" />
        </flux:sidebar>

        {{-- Mobile top bar (the workspace lookup stays outside Flux components, which Blaze compiles statically) --}}
        @php
            $mobileContext = app(\App\Support\WorkspaceContext::class);
            $mobileWorkspace = $mobileContext->has() ? $mobileContext->current() : auth()->user()->resolveWorkspace();
        @endphp
        <flux:header class="border-b border-slate-200 bg-white lg:hidden dark:border-slate-800 dark:bg-slate-900">
            <flux:sidebar.toggle class="lg:hidden" icon="menu" inset="left" />

            <x-app-logo href="{{ route('dashboard') }}" class="ms-2" wire:navigate />

            @if ($mobileWorkspace)
                <span class="ms-2 min-w-0 max-w-[40vw] truncate text-sm text-slate-500" data-test="mobile-workspace-name">/ {{ $mobileWorkspace->name }}</span>
            @endif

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
