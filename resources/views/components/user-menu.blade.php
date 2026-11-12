{{-- Account menu shared by the desktop sidebar and the mobile header. --}}
<flux:menu>
    <div class="flex items-center gap-2 px-1 py-1.5 text-start text-sm">
        <flux:avatar
            :name="auth()->user()->name"
            :initials="auth()->user()->initials()"
        />
        <div class="grid flex-1 text-start text-sm leading-tight">
            <flux:heading class="truncate">{{ auth()->user()->name }}</flux:heading>
            <flux:text class="truncate">{{ auth()->user()->email }}</flux:text>
        </div>
    </div>

    <flux:menu.separator />

    <flux:menu.item :href="route('profile.edit')" icon="settings" wire:navigate>
        {{ __('Settings') }}
    </flux:menu.item>

    <form method="POST" action="{{ route('logout') }}" class="w-full">
        @csrf
        <flux:menu.item
            as="button"
            type="submit"
            icon="log-out"
            class="w-full cursor-pointer"
            data-test="logout-button"
        >
            {{ __('Log out') }}
        </flux:menu.item>
    </form>
</flux:menu>
