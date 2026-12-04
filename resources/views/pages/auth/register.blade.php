@php
    $pendingInvitation = request()->filled('invitation')
        ? app(\App\Actions\Invitations\FindInvitationByToken::class)->find((string) request('invitation'))
        : null;
    if ($pendingInvitation && ($pendingInvitation->status() !== \App\Enums\InvitationStatus::Pending || ! $pendingInvitation->workspace)) {
        $pendingInvitation = null;
    }
@endphp
<x-layouts::auth :title="__('Register')">
    <div class="flex flex-col gap-6">
        <x-auth-header :title="__('Create an account')" :description="__('Enter your details below to create your account')" />

        <!-- Session Status -->
        <x-auth-session-status class="text-center" :status="session('status')" />

        <form method="POST" action="{{ route('register.store') }}" class="flex flex-col gap-6">
            @csrf
            {{-- The browser's timezone becomes the new workspace's timezone (validated server-side). --}}
            <input type="hidden" name="timezone" id="register-timezone" value="{{ old('timezone') }}">
            <script>try { document.getElementById('register-timezone').value = Intl.DateTimeFormat().resolvedOptions().timeZone || ''; } catch (e) {}</script>
            {{--
                Registering through an invitation (§4.5). The hidden token and the
                read-only email are conveniences only; the server re-validates both.
            --}}
            @if ($pendingInvitation)
                <input type="hidden" name="invitation" value="{{ request('invitation') }}">
                <flux:callout icon="user-plus" variant="secondary" :heading="__('You’re joining :workspace', ['workspace' => $pendingInvitation->workspace->name])" />
            @endif
            <!-- Name -->
            <flux:input
                name="name"
                :label="__('Name')"
                :value="old('name')"
                type="text"
                required
                autofocus
                autocomplete="name"
                :placeholder="__('Full name')"
            />

            <!-- Email Address -->
            <flux:input
                name="email"
                :label="__('Email address')"
                :value="$pendingInvitation?->email ?? old('email')"
                type="email"
                required
                :readonly="(bool) $pendingInvitation"
                autocomplete="email"
                placeholder="email@example.com"
            />

            <!-- Password -->
            <flux:input
                name="password"
                :label="__('Password')"
                type="password"
                required
                autocomplete="new-password"
                :placeholder="__('Password')"
                passwordrules="{{ \Illuminate\Validation\Rules\Password::defaults()->toPasswordRulesString() }}"
                viewable
            />

            <!-- Confirm Password -->
            <flux:input
                name="password_confirmation"
                :label="__('Confirm password')"
                type="password"
                required
                autocomplete="new-password"
                :placeholder="__('Confirm password')"
                passwordrules="{{ \Illuminate\Validation\Rules\Password::defaults()->toPasswordRulesString() }}"
                viewable
            />

            <div class="flex items-center justify-end">
                <flux:button type="submit" variant="primary" class="w-full" data-test="register-user-button">
                    {{ __('Create account') }}
                </flux:button>
            </div>
        </form>

        <div class="space-x-1 rtl:space-x-reverse text-center text-sm text-zinc-600 dark:text-zinc-400">
            <span>{{ __('Already have an account?') }}</span>
            <flux:link :href="route('login')" wire:navigate>{{ __('Log in') }}</flux:link>
        </div>
    </div>
</x-layouts::auth>
