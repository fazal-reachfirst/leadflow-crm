<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        @include('partials.head', ['title' => __('Welcome')])
    </head>
    <body class="flex min-h-screen flex-col bg-surface font-sans text-slate-900 antialiased dark:text-slate-100">
        <header class="mx-auto flex w-full max-w-6xl items-center justify-between px-4 py-5 sm:px-6">
            <div class="flex items-center gap-2.5">
                <span class="flex size-9 items-center justify-center rounded-lg bg-brand-blue text-white">
                    <x-app-logo-icon class="size-5" />
                </span>
                <span class="font-semibold text-brand-navy dark:text-white">{{ config('app.name') }}</span>
            </div>

            @if (Route::has('login'))
                <nav class="flex items-center gap-2">
                    @auth
                        <flux:button :href="route('dashboard')" variant="primary" size="sm">{{ __('Dashboard') }}</flux:button>
                    @else
                        <flux:button :href="route('login')" variant="ghost" size="sm">{{ __('Log in') }}</flux:button>
                        @if (Route::has('register'))
                            <flux:button :href="route('register')" variant="primary" size="sm">{{ __('Get started') }}</flux:button>
                        @endif
                    @endauth
                </nav>
            @endif
        </header>

        <main class="mx-auto flex w-full max-w-3xl flex-1 flex-col items-center justify-center px-4 py-16 text-center sm:px-6">
            <h1 class="text-4xl font-bold tracking-tight text-brand-navy sm:text-5xl dark:text-white">
                {{ __('Never lose a lead.') }}
                <span class="block text-brand-blue dark:text-brand-sky">{{ __('Never miss a follow-up.') }}</span>
            </h1>
            <p class="mt-5 max-w-xl text-base text-slate-600 sm:text-lg dark:text-slate-400">
                {{ __('A lightweight CRM for service businesses to capture enquiries, manage leads and track every deal to close.') }}
            </p>
        </main>

        <footer class="py-6 text-center text-sm text-slate-500">
            &copy; {{ now()->year }} {{ config('app.name') }}
        </footer>

        @fluxScripts
    </body>
</html>
