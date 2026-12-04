{{--
    Invitation landing page (milestone-3-plan §4.4). The token is a bearer
    credential: this page loads no third-party assets and is served with
    Referrer-Policy: no-referrer.
--}}
<x-layouts::auth :title="__('Invitation')">
    @if (in_array($state, ['invalid', 'expired', 'revoked', 'accepted'], true))
        <x-auth-header
            :title="match ($state) {
                'expired' => __('This invitation has expired'),
                'revoked' => __('This invitation was cancelled'),
                'accepted' => __('This invitation has already been used'),
                default => __('This invitation link isn’t valid'),
            }"
            :description="match ($state) {
                'expired' => __('Ask the person who invited you to send a new one.'),
                'revoked' => __('Ask the workspace Owner or an Admin if you still need access.'),
                'accepted' => __('If that was you, just log in to see the workspace.'),
                default => __('It may have been mistyped, replaced by a newer invitation, or expired.'),
            }"
        />
        <flux:button :href="auth()->check() ? route('dashboard') : route('login')" variant="primary" class="w-full">
            {{ auth()->check() ? __('Go to dashboard') : __('Log in') }}
        </flux:button>
    @else
        <x-auth-header
            :title="__('Join :workspace', ['workspace' => $workspaceName])"
            :description="__(':inviter invited you as :role. This invitation expires on :date.', [
                'inviter' => $inviterName ?? __('A team member'),
                'role' => $role === \App\Enums\WorkspaceRole::Admin ? __('an Admin') : __('a Member'),
                'date' => $expiresAt?->format('M j, Y'),
            ])"
        />

        @switch($state)
            @case('ready')
                <form method="POST" action="{{ route('invitations.accept', $token) }}">
                    @csrf
                    <flux:button type="submit" variant="primary" class="w-full" data-test="accept-invitation">
                        {{ __('Accept invitation') }}
                    </flux:button>
                </form>
                @break

            @case('login')
                <flux:text class="text-center">{{ __('Log in with :email to accept.', ['email' => $maskedEmail]) }}</flux:text>
                <flux:button :href="route('login')" variant="primary" class="w-full" data-test="login-to-accept">{{ __('Log in to accept') }}</flux:button>
                @break

            @case('register')
                <flux:text class="text-center">{{ __('Create your account with :email to join.', ['email' => $maskedEmail]) }}</flux:text>
                <flux:button :href="route('register', ['invitation' => $token])" variant="primary" class="w-full" data-test="register-to-accept">{{ __('Create account') }}</flux:button>
                <flux:text class="text-center text-sm">
                    {{ __('Already have an account?') }} <flux:link :href="route('login')">{{ __('Log in') }}</flux:link>
                </flux:text>
                @break

            @case('mismatch')
                <flux:callout variant="warning" icon="exclamation-triangle" :heading="__('This invitation was sent to :email.', ['email' => $maskedEmail])">
                    <flux:callout.text>{{ __('Log out, then log in with that account to accept it.') }}</flux:callout.text>
                </flux:callout>
                <form method="POST" action="{{ route('logout') }}">
                    @csrf
                    <flux:button type="submit" class="w-full">{{ __('Log out') }}</flux:button>
                </form>
                @break

            @case('unverified')
                <flux:callout variant="warning" icon="envelope" :heading="__('Verify your email address first')">
                    <flux:callout.text>{{ __('Check your inbox for the verification link, then come back to this page.') }}</flux:callout.text>
                </flux:callout>
                <flux:button :href="route('verification.notice')" class="w-full">{{ __('Verification options') }}</flux:button>
                @break
        @endswitch
    @endif
</x-layouts::auth>
