{{--
    Workspace switcher (milestone-3-plan §6). Lists every live membership with
    the user's role; current first. Switching only ever happens through the
    policy-checked POST /workspaces/{workspace}/switch, which then redirects to
    the dashboard. On pages without a workspace context (user settings) the
    current workspace is resolved exactly like the `workspace` middleware does.
--}}
@php
    $user = auth()->user();
    $context = app(\App\Support\WorkspaceContext::class);
    $current = $context->has() ? $context->current() : $user->resolveWorkspace();
    $all = $user->workspaces()->orderBy('name')->get();
    $others = $current ? $all->reject(fn ($w) => $w->id === $current->id) : $all;
    $currentRole = $current ? $all->firstWhere('id', $current->id)?->membership?->role : null;
@endphp

@if ($current)
    <flux:dropdown position="bottom" align="start" {{ $attributes->class('px-1') }}>
        <button type="button" class="flex w-full items-center gap-2 rounded-lg px-2 py-2 text-start hover:bg-white/10" data-test="workspace-menu">
            <span class="flex size-7 shrink-0 items-center justify-center rounded-md bg-white/10 text-xs font-semibold text-white">
                {{ Str::upper(Str::substr($current->name, 0, 1)) }}
            </span>
            <span class="min-w-0 flex-1">
                <span class="block text-[11px] uppercase tracking-wide text-white/50">{{ __('Workspace') }}</span>
                <span class="block truncate text-sm font-medium text-white">{{ $current->name }}</span>
            </span>
            <flux:icon.chevrons-up-down variant="micro" class="text-white/50" />
        </button>

        <flux:menu class="min-w-64">
            <flux:menu.heading>{{ __('Your workspaces') }}</flux:menu.heading>

            <div class="flex items-center gap-2 px-2 py-1.5 text-sm" data-test="workspace-current">
                <flux:icon.check variant="micro" class="text-brand-blue" />
                <span class="min-w-0 flex-1 truncate font-medium">{{ $current->name }}</span>
                @if ($currentRole)
                    <flux:badge size="sm" color="zinc">{{ $currentRole->label() }}</flux:badge>
                @endif
            </div>

            @foreach ($others as $other)
                <form method="POST" action="{{ route('workspaces.switch', $other) }}" data-test="switch-to-{{ $other->id }}">
                    @csrf
                    <button type="submit" class="flex w-full items-center gap-2 rounded-md px-2 py-1.5 text-start text-sm hover:bg-zinc-800/5 dark:hover:bg-white/10">
                        <span class="size-4"></span>
                        <span class="min-w-0 flex-1 truncate">{{ $other->name }}</span>
                        <flux:badge size="sm" color="zinc">{{ $other->membership->role->label() }}</flux:badge>
                    </button>
                </form>
            @endforeach

            <flux:menu.separator />
            <flux:menu.item :href="route('workspace.settings')" icon="cog-6-tooth" wire:navigate>{{ __('Workspace settings') }}</flux:menu.item>
            <flux:menu.item :href="route('workspace.members')" icon="user-group" wire:navigate>{{ __('Team') }}</flux:menu.item>
        </flux:menu>
    </flux:dropdown>
@endif
