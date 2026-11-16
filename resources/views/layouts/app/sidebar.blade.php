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

            @php
                $workspaceContext = app(\App\Support\WorkspaceContext::class);
                $currentWorkspace = $workspaceContext->has() ? $workspaceContext->current() : null;
                $otherWorkspaces = $currentWorkspace
                    ? auth()->user()->workspaces()->whereKeyNot($currentWorkspace->id)->orderBy('name')->get()
                    : collect();
            @endphp

            @if ($currentWorkspace)
                <flux:dropdown position="bottom" align="start" class="px-1">
                    <button type="button" class="flex w-full items-center gap-2 rounded-lg px-2 py-2 text-start hover:bg-white/10" data-test="workspace-menu">
                        <span class="flex size-7 shrink-0 items-center justify-center rounded-md bg-white/10 text-xs font-semibold text-white">
                            {{ Str::upper(Str::substr($currentWorkspace->name, 0, 1)) }}
                        </span>
                        <span class="min-w-0 flex-1">
                            <span class="block text-[11px] uppercase tracking-wide text-white/50">{{ __('Workspace') }}</span>
                            <span class="block truncate text-sm font-medium text-white">{{ $currentWorkspace->name }}</span>
                        </span>
                        <flux:icon.chevrons-up-down variant="micro" class="text-white/50" />
                    </button>

                    <flux:menu class="min-w-56">
                        <flux:menu.heading>{{ $currentWorkspace->name }}</flux:menu.heading>
                        <flux:menu.item :href="route('workspace.settings')" icon="cog-6-tooth" wire:navigate>{{ __('Workspace settings') }}</flux:menu.item>

                        @if ($otherWorkspaces->isNotEmpty())
                            <flux:menu.separator />
                            <flux:menu.heading>{{ __('Switch workspace') }}</flux:menu.heading>
                            @foreach ($otherWorkspaces as $other)
                                <form method="POST" action="{{ route('workspaces.switch', $other) }}">
                                    @csrf
                                    <flux:menu.item as="button" type="submit" icon="arrows-right-left" class="w-full">{{ $other->name }}</flux:menu.item>
                                </form>
                            @endforeach
                        @endif
                    </flux:menu>
                </flux:dropdown>
            @endif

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
