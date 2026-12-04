<?php

use App\Actions\Workspaces\ChangeMemberRole;
use App\Actions\Workspaces\LeaveWorkspace;
use App\Actions\Workspaces\RemoveMember;
use App\Actions\Invitations\InviteMember;
use App\Actions\Invitations\ResendInvitation;
use App\Actions\Invitations\RevokeInvitation;
use App\Actions\Invitations\SentInvitation;
use App\Actions\Workspaces\TransferOwnership;
use App\Models\WorkspaceInvitation;
use Illuminate\Validation\ValidationException;
use App\Enums\WorkspaceRole;
use App\Exceptions\LastOwnerException;
use App\Models\WorkspaceMembership;
use App\Support\WorkspaceContext;
use Flux\Flux;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use App\Livewire\WorkspaceComponent;

/*
| Team members (milestone-3-plan §3, Step 2). Every member can view the list;
| role changes and removals follow the approved matrix. Each action is
| authorised here (policy) AND re-checked on locked rows inside the action.
*/
new #[Title('Team')] class extends WorkspaceComponent {
    #[Locked]
    public ?int $promotingId = null;

    #[Locked]
    public ?int $removingId = null;

    public string $password = '';

    /** Transfer form (Step 3). The chosen id is re-resolved inside this workspace. */
    public string $transferTo = '';

    public bool $stayOwner = false;

    public string $transferPassword = '';

    /** Invite form (Step 4). */
    public string $inviteEmail = '';

    public string $inviteRole = 'member';

    /**
     * The link for the invitation just created/resent. Deliberately NOT a public
     * property: the token must never travel in a Livewire snapshot (§4.2). It
     * exists only while rendering this one response.
     */
    protected ?string $justSentLink = null;

    protected bool $justSentEmailFailed = false;

    public function justSentLink(): ?string
    {
        return $this->justSentLink;
    }

    public function justSentEmailFailed(): bool
    {
        return $this->justSentEmailFailed;
    }

    public function mount(WorkspaceContext $context): void
    {
        Gate::authorize('viewMembers', $context->current());
    }

    /**
     * Only name, email, role and joined date are exposed (§3.1). Selecting
     * exactly these columns means nothing else from the user account is loaded.
     *
     * @return Collection<int, WorkspaceMembership>
     */
    #[Computed]
    public function members(): Collection
    {
        return WorkspaceMembership::query()
            ->join('users', 'users.id', '=', 'workspace_user.user_id')
            ->where('workspace_user.workspace_id', app(WorkspaceContext::class)->id())
            ->orderByRaw("case workspace_user.role when 'owner' then 0 when 'admin' then 1 else 2 end")
            ->orderBy('users.name')
            ->get([
                'workspace_user.id',
                'workspace_user.workspace_id',
                'workspace_user.user_id',
                'workspace_user.role',
                'workspace_user.joined_at',
                'users.name as member_name',
                'users.email as member_email',
            ]);
    }

    /**
     * The roles the current user may give this member (empty = no controls).
     *
     * @return list<WorkspaceRole>
     */
    public function assignableRoles(WorkspaceMembership $member): array
    {
        $workspace = app(WorkspaceContext::class)->current();

        return array_values(array_filter(
            WorkspaceRole::cases(),
            fn (WorkspaceRole $role) => $role !== $member->role
                && Gate::allows('changeRole', [$workspace, $member, $role]),
        ));
    }

    public function canRemove(WorkspaceMembership $member): bool
    {
        return Gate::allows('removeMember', [app(WorkspaceContext::class)->current(), $member]);
    }

    /**
     * Membership ids from the browser are only ever resolved inside the
     * current workspace, so another workspace's id is a 404.
     */
    private function findMember(int $membershipId): WorkspaceMembership
    {
        return WorkspaceMembership::query()
            ->where('workspace_id', app(WorkspaceContext::class)->id())
            ->findOrFail($membershipId);
    }

    public function changeRole(int $membershipId, string $role, ChangeMemberRole $changeMemberRole): void
    {
        $member = $this->findMember($membershipId);
        $newRole = WorkspaceRole::tryFrom($role) ?? abort(422);
        Gate::authorize('changeRole', [app(WorkspaceContext::class)->current(), $member, $newRole]);

        // Granting Owner always needs the password (§3.2): ask first.
        if ($newRole === WorkspaceRole::Owner) {
            $this->promotingId = $member->id;
            $this->reset('password');
            $this->resetErrorBag();
            Flux::modal('confirm-promotion')->show();

            return;
        }

        $this->runGuarded(fn () => $changeMemberRole->handle(Auth::user(), $member, $newRole), __('Role updated.'));
    }

    public function confirmPromotion(ChangeMemberRole $changeMemberRole): void
    {
        $member = $this->findMember((int) $this->promotingId);
        Gate::authorize('changeRole', [app(WorkspaceContext::class)->current(), $member, WorkspaceRole::Owner]);

        $this->validate(['password' => ['required', 'string']]);

        // A wrong password throws a ValidationException on `password`, shown in the modal.
        $changeMemberRole->handle(Auth::user(), $member, WorkspaceRole::Owner, $this->password);

        $this->reset('password', 'promotingId');
        Flux::modal('confirm-promotion')->close();
        unset($this->members);
        Flux::toast(variant: 'success', text: __('Promoted to Owner.'));
    }

    public function confirmRemove(int $membershipId): void
    {
        $member = $this->findMember($membershipId);
        Gate::authorize('removeMember', [app(WorkspaceContext::class)->current(), $member]);

        $this->removingId = $member->id;
        Flux::modal('confirm-removal')->show();
    }

    public function remove(RemoveMember $removeMember): void
    {
        $member = $this->findMember((int) $this->removingId);
        Gate::authorize('removeMember', [app(WorkspaceContext::class)->current(), $member]);

        $this->runGuarded(fn () => $removeMember->handle(Auth::user(), $member), __('Member removed.'));

        $this->removingId = null;
        Flux::modal('confirm-removal')->close();
    }

    public function leave(WorkspaceContext $context, LeaveWorkspace $leaveWorkspace): void
    {
        $workspace = $context->current();
        Gate::authorize('leave', $workspace);

        try {
            $leaveWorkspace->handle(Auth::user(), $workspace);
        } catch (LastOwnerException) {
            Flux::modal('confirm-leave')->close();
            Flux::toast(variant: 'danger', text: __('You are the last Owner. Make another member an Owner or transfer ownership before leaving.'));

            return;
        }

        // The workspace middleware picks another membership, or onboarding.
        $this->redirectRoute('dashboard', navigate: false);
    }

    /**
     * Roles the current user may invite (empty = cannot invite).
     *
     * @return list<WorkspaceRole>
     */
    #[Computed]
    public function invitableRoles(): array
    {
        $workspace = app(WorkspaceContext::class)->current();

        return array_values(array_filter(
            [WorkspaceRole::Admin, WorkspaceRole::Member],
            fn (WorkspaceRole $role) => Gate::allows('invite', [$workspace, $role]),
        ));
    }

    /**
     * Open invitations (pending or expired), scoped to this workspace.
     *
     * @return Collection<int, WorkspaceInvitation>
     */
    #[Computed]
    public function invitations(): Collection
    {
        if (! Gate::allows('viewInvitations', app(WorkspaceContext::class)->current())) {
            return collect();
        }

        return WorkspaceInvitation::query()->open()->with('inviter:id,name')->latest('id')->get();
    }

    public function canManageInvitation(WorkspaceInvitation $invitation): bool
    {
        return Gate::allows('manageInvitation', [app(WorkspaceContext::class)->current(), $invitation]);
    }

    public function openInvite(): void
    {
        Gate::authorize('viewInvitations', app(WorkspaceContext::class)->current());

        $this->reset('inviteEmail');
        $this->inviteRole = WorkspaceRole::Member->value;
        $this->resetErrorBag();
        Flux::modal('invite-member')->show();
    }

    public function invite(WorkspaceContext $context, InviteMember $inviteMember): void
    {
        $workspace = $context->current();
        $role = WorkspaceRole::tryFrom($this->inviteRole);

        if ($role === null || $role === WorkspaceRole::Owner) {
            throw ValidationException::withMessages(['inviteRole' => __('Choose Admin or Member.')]);
        }

        Gate::authorize('invite', [$workspace, $role]);

        try {
            $sent = $inviteMember->handle(Auth::user(), $workspace, $this->inviteEmail, $role);
        } catch (ValidationException $e) {
            throw ValidationException::withMessages(['inviteEmail' => $e->errors()['email'] ?? array_merge(...array_values($e->errors()))]);
        }

        $this->reset('inviteEmail');
        Flux::modal('invite-member')->close();
        $this->showSent($sent, __('Invitation sent.'));
    }

    public function resend(int $invitationId, WorkspaceContext $context, ResendInvitation $resendInvitation): void
    {
        $workspace = $context->current();
        $invitation = WorkspaceInvitation::query()->findOrFail($invitationId);
        Gate::authorize('manageInvitation', [$workspace, $invitation]);

        try {
            $sent = $resendInvitation->handle(Auth::user(), $workspace, $invitation->id);
        } catch (ValidationException $e) {
            Flux::toast(variant: 'warning', text: collect($e->errors())->flatten()->first());

            return;
        }

        $this->showSent($sent, __('Invitation resent. The previous link no longer works.'));
    }

    public function revoke(int $invitationId, WorkspaceContext $context, RevokeInvitation $revokeInvitation): void
    {
        $workspace = $context->current();
        $invitation = WorkspaceInvitation::query()->findOrFail($invitationId);
        Gate::authorize('manageInvitation', [$workspace, $invitation]);

        try {
            $revokeInvitation->handle(Auth::user(), $workspace, $invitation->id);
        } catch (ValidationException $e) {
            Flux::toast(variant: 'warning', text: collect($e->errors())->flatten()->first());

            return;
        }

        unset($this->invitations);
        Flux::toast(variant: 'success', text: __('Invitation revoked.'));
    }

    private function showSent(SentInvitation $sent, string $message): void
    {
        $this->justSentLink = $sent->url();
        $this->justSentEmailFailed = ! $sent->emailSent;
        unset($this->invitations);

        $sent->emailSent
            ? Flux::toast(variant: 'success', text: $message)
            : Flux::toast(variant: 'warning', text: __('Invitation created, but the email could not be sent. Copy the link below or use Resend.'));
    }

    #[Computed]
    public function canTransfer(): bool
    {
        return Gate::allows('transferOwnership', app(WorkspaceContext::class)->current());
    }

    public function openTransfer(): void
    {
        Gate::authorize('transferOwnership', app(WorkspaceContext::class)->current());

        $this->reset('transferTo', 'stayOwner', 'transferPassword');
        $this->resetErrorBag();
        Flux::modal('transfer-ownership')->show();
    }

    public function transfer(WorkspaceContext $context, TransferOwnership $transferOwnership): void
    {
        $workspace = $context->current();
        Gate::authorize('transferOwnership', $workspace);

        $this->validate([
            'transferTo' => ['required', 'integer'],
            'transferPassword' => ['required', 'string'],
        ], attributes: ['transferTo' => __('new Owner'), 'transferPassword' => __('password')]);

        $recipient = $this->findMember((int) $this->transferTo);

        try {
            // Password is checked first (§3.2); a wrong one throws on `password`.
            $transferOwnership->handle(Auth::user(), $workspace, $recipient, $this->transferPassword, $this->stayOwner);
        } catch (ValidationException $e) {
            throw ValidationException::withMessages(['transferPassword' => $e->errors()['password'] ?? [__('The password is incorrect.')]]);
        }

        $this->reset('transferTo', 'stayOwner', 'transferPassword');
        Flux::modal('transfer-ownership')->close();
        unset($this->members, $this->canTransfer);
        Flux::toast(variant: 'success', text: __('Ownership transferred.'));
    }

    private function runGuarded(Closure $action, string $success): void
    {
        try {
            $action();
        } catch (LastOwnerException) {
            Flux::toast(variant: 'danger', text: __('A workspace must always keep at least one Owner.'));

            return;
        }

        unset($this->members);
        Flux::toast(variant: 'success', text: $success);
    }
}; ?>

@php
    $workspace = app(\App\Support\WorkspaceContext::class)->current();
    $promoting = $promotingId ? $this->members->firstWhere('id', $promotingId) : null;
    $removing = $removingId ? $this->members->firstWhere('id', $removingId) : null;
@endphp

<div class="mx-auto max-w-4xl">
    <x-page-header :title="__('Team')" :description="__('People who can access :workspace.', ['workspace' => $workspace->name])">
        @if ($this->invitableRoles !== [])
            <x-slot:actions>
                <flux:button variant="primary" icon="user-plus" wire:click="openInvite" data-test="open-invite">{{ __('Invite') }}</flux:button>
            </x-slot:actions>
        @endif
    </x-page-header>

    {{-- One-time link for the invitation just created/resent (this response only). --}}
    @if ($this->justSentLink())
        <flux:callout :variant="$this->justSentEmailFailed() ? 'warning' : 'secondary'" icon="link" class="mb-6" data-test="invite-link">
            <flux:callout.heading>
                {{ $this->justSentEmailFailed() ? __('The email could not be sent — share this link instead') : __('Invitation link') }}
            </flux:callout.heading>
            <flux:callout.text>
                {{ __('Anyone with this link can accept the invitation until it expires. It is shown only once.') }}
            </flux:callout.text>
            <div class="mt-2">
                <flux:input readonly :value="$this->justSentLink()" copyable />
            </div>
        </flux:callout>
    @endif

    <x-card class="!p-0">
        <div class="flex items-center justify-between border-b border-slate-200 px-4 py-3 dark:border-slate-800">
            <flux:heading>{{ __('Members') }}</flux:heading>
            <flux:badge size="sm">{{ $this->members->count() }}</flux:badge>
        </div>

        <ul class="divide-y divide-slate-100 dark:divide-slate-800">
            @foreach ($this->members as $member)
                @php
                    $isMe = $member->user_id === auth()->id();
                    $roles = $this->assignableRoles($member);
                    $canRemove = $this->canRemove($member);
                @endphp
                <li wire:key="member-{{ $member->id }}" class="flex items-center gap-3 px-4 py-3">
                    <flux:avatar size="sm" :name="$member->member_name" :initials="Str::initials($member->member_name)" />

                    <div class="min-w-0 flex-1">
                        <div class="truncate text-sm font-medium text-slate-900 dark:text-white">
                            {{ $member->member_name }}
                            @if ($isMe)
                                <span class="text-xs font-normal text-slate-500">({{ __('you') }})</span>
                            @endif
                        </div>
                        <div class="truncate text-xs text-slate-500">{{ $member->member_email }}</div>
                    </div>

                    <div class="hidden text-xs text-slate-500 sm:block">
                        {{ __('Joined :date', ['date' => $member->joined_at->format('M j, Y')]) }}
                    </div>

                    <flux:badge size="sm" :color="match ($member->role) { \App\Enums\WorkspaceRole::Owner => 'blue', \App\Enums\WorkspaceRole::Admin => 'violet', default => 'zinc' }">
                        {{ $member->role->label() }}
                    </flux:badge>

                    @if ($roles !== [] || $canRemove)
                        <flux:dropdown position="bottom" align="end">
                            <flux:button size="sm" variant="ghost" icon="ellipsis-horizontal" :aria-label="__('Manage :name', ['name' => $member->member_name])" data-test="member-menu-{{ $member->id }}" />
                            <flux:menu>
                                @foreach ($roles as $role)
                                    <flux:menu.item wire:click="changeRole({{ $member->id }}, '{{ $role->value }}')" icon="arrows-up-down">
                                        {{ __('Make :role', ['role' => $role->label()]) }}
                                    </flux:menu.item>
                                @endforeach
                                @if ($canRemove)
                                    @if ($roles !== [])
                                        <flux:menu.separator />
                                    @endif
                                    <flux:menu.item variant="danger" icon="user-minus" wire:click="confirmRemove({{ $member->id }})">{{ __('Remove from workspace') }}</flux:menu.item>
                                @endif
                            </flux:menu>
                        </flux:dropdown>
                    @else
                        <span class="w-8"></span>
                    @endif
                </li>
            @endforeach
        </ul>
    </x-card>

    <flux:text class="mt-3 text-xs">
        {{ __('Owners manage everyone and can invite Admins or Members. Admins can invite and remove Members.') }}
    </flux:text>

    {{-- Pending invitations (Owners and Admins) --}}
    @if ($this->invitations->isNotEmpty())
        <x-card class="mt-8 !p-0">
            <div class="flex items-center justify-between border-b border-slate-200 px-4 py-3 dark:border-slate-800">
                <flux:heading>{{ __('Pending invitations') }}</flux:heading>
                <flux:badge size="sm">{{ $this->invitations->count() }}</flux:badge>
            </div>
            <ul class="divide-y divide-slate-100 dark:divide-slate-800">
                @foreach ($this->invitations as $invitation)
                    @php($status = $invitation->status())
                    <li wire:key="invitation-{{ $invitation->id }}" class="flex flex-wrap items-center gap-3 px-4 py-3">
                        <div class="min-w-0 flex-1">
                            <div class="truncate text-sm font-medium text-slate-900 dark:text-white">{{ $invitation->email }}</div>
                            <div class="text-xs text-slate-500">
                                {{ __('Invited by :name', ['name' => $invitation->inviter?->name ?? __('a former member')]) }}
                                · {{ __('sent :ago', ['ago' => $invitation->last_sent_at?->diffForHumans()]) }}
                                · {{ $status === \App\Enums\InvitationStatus::Expired ? __('expired') : __('expires :date', ['date' => $invitation->expires_at->format('M j')]) }}
                            </div>
                        </div>
                        <flux:badge size="sm" color="zinc">{{ $invitation->role->label() }}</flux:badge>
                        <flux:badge size="sm" :color="$status->color()">{{ $status->label() }}</flux:badge>
                        @if ($this->canManageInvitation($invitation))
                            <div class="flex gap-1">
                                <flux:button size="xs" variant="ghost" icon="arrow-path" wire:click="resend({{ $invitation->id }})" data-test="resend-{{ $invitation->id }}">{{ __('Resend') }}</flux:button>
                                <flux:button size="xs" variant="ghost" icon="x-mark" wire:click="revoke({{ $invitation->id }})" wire:confirm="{{ __('Revoke this invitation? The link will stop working.') }}" data-test="revoke-{{ $invitation->id }}">{{ __('Revoke') }}</flux:button>
                            </div>
                        @endif
                    </li>
                @endforeach
            </ul>
        </x-card>
    @endif

    {{-- Transfer ownership (Owners only, needs another member) --}}
    @if ($this->canTransfer && $this->members->count() > 1)
        <x-card class="mt-8 flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <flux:heading>{{ __('Transfer ownership') }}</flux:heading>
                <flux:text class="text-sm">{{ __('Make another member an Owner. By default you become an Admin.') }}</flux:text>
            </div>
            <flux:button size="sm" wire:click="openTransfer" data-test="open-transfer">{{ __('Transfer ownership') }}</flux:button>
        </x-card>
    @endif

    {{-- Leave --}}
    <x-card class="mt-8 flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
        <div>
            <flux:heading>{{ __('Leave workspace') }}</flux:heading>
            <flux:text class="text-sm">{{ __('You will lose access to this workspace’s leads and tasks. Your open assignments here will be unassigned.') }}</flux:text>
        </div>
        <flux:modal.trigger name="confirm-leave">
            <flux:button variant="danger" size="sm" data-test="leave-workspace">{{ __('Leave') }}</flux:button>
        </flux:modal.trigger>
    </x-card>

    {{-- Promote to Owner: password required (§3.2) --}}
    <flux:modal name="confirm-promotion" class="max-w-md">
        <form wire:submit="confirmPromotion" class="space-y-5">
            <div>
                <flux:heading size="lg">{{ __('Make :name an Owner?', ['name' => $promoting?->member_name ?? __('this member')]) }}</flux:heading>
                <flux:text class="mt-2">{{ __('Owners can manage everyone, edit workspace settings and transfer ownership. Enter your password to confirm.') }}</flux:text>
            </div>
            <flux:input wire:model="password" type="password" :label="__('Your password')" autocomplete="current-password" required viewable />
            <div class="flex justify-end gap-2">
                <flux:modal.close><flux:button variant="ghost">{{ __('Cancel') }}</flux:button></flux:modal.close>
                <flux:button type="submit" variant="primary" data-test="confirm-promotion">{{ __('Make Owner') }}</flux:button>
            </div>
        </form>
    </flux:modal>

    <flux:modal name="invite-member" class="max-w-md">
        <form wire:submit="invite" class="space-y-5">
            <div>
                <flux:heading size="lg">{{ __('Invite someone to :workspace', ['workspace' => $workspace->name]) }}</flux:heading>
                <flux:text class="mt-2">{{ __('They’ll get an email with a link that expires in 7 days.') }}</flux:text>
            </div>
            <flux:input wire:model="inviteEmail" type="email" :label="__('Email address')" placeholder="name@company.com" required maxlength="255" data-test="invite-email" />
            <flux:select wire:model="inviteRole" :label="__('Role')">
                @foreach ($this->invitableRoles as $role)
                    <flux:select.option :value="$role->value">{{ $role->label() }}</flux:select.option>
                @endforeach
            </flux:select>
            <div class="flex justify-end gap-2">
                <flux:modal.close><flux:button variant="ghost">{{ __('Cancel') }}</flux:button></flux:modal.close>
                <flux:button type="submit" variant="primary" data-test="send-invite">{{ __('Send invitation') }}</flux:button>
            </div>
        </form>
    </flux:modal>

    <flux:modal name="transfer-ownership" class="max-w-md">
        <form wire:submit="transfer" class="space-y-5">
            <div>
                <flux:heading size="lg">{{ __('Transfer ownership of :workspace', ['workspace' => $workspace->name]) }}</flux:heading>
                <flux:text class="mt-2">{{ __('The new Owner can manage everyone, edit workspace settings and transfer ownership again.') }}</flux:text>
            </div>

            <flux:select wire:model="transferTo" :label="__('New Owner')" data-test="transfer-to">
                <flux:select.option value="">{{ __('Choose a member…') }}</flux:select.option>
                @foreach ($this->members as $candidate)
                    @continue($candidate->user_id === auth()->id())
                    <flux:select.option :value="$candidate->id">{{ $candidate->member_name }} ({{ $candidate->role->label() }})</flux:select.option>
                @endforeach
            </flux:select>

            <flux:checkbox wire:model="stayOwner" :label="__('Keep me as an Owner too')" :description="__('Otherwise you become an Admin.')" />

            <flux:input wire:model="transferPassword" type="password" :label="__('Your password')" autocomplete="current-password" required viewable />

            <div class="flex justify-end gap-2">
                <flux:modal.close><flux:button variant="ghost">{{ __('Cancel') }}</flux:button></flux:modal.close>
                <flux:button type="submit" variant="primary" data-test="confirm-transfer">{{ __('Transfer ownership') }}</flux:button>
            </div>
        </form>
    </flux:modal>

    <flux:modal name="confirm-removal" class="max-w-md">
        <div class="space-y-5">
            <div>
                <flux:heading size="lg">{{ __('Remove :name?', ['name' => $removing?->member_name ?? __('this member')]) }}</flux:heading>
                <flux:text class="mt-2">{{ __('They will lose access to this workspace. Their open leads and tasks here will be unassigned; history is kept.') }}</flux:text>
            </div>
            <div class="flex justify-end gap-2">
                <flux:modal.close><flux:button variant="ghost">{{ __('Cancel') }}</flux:button></flux:modal.close>
                <flux:button variant="danger" wire:click="remove" data-test="confirm-removal">{{ __('Remove') }}</flux:button>
            </div>
        </div>
    </flux:modal>

    <flux:modal name="confirm-leave" class="max-w-md">
        <div class="space-y-5">
            <div>
                <flux:heading size="lg">{{ __('Leave :workspace?', ['workspace' => $workspace->name]) }}</flux:heading>
                <flux:text class="mt-2">{{ __('You will need a new invitation to come back.') }}</flux:text>
            </div>
            <div class="flex justify-end gap-2">
                <flux:modal.close><flux:button variant="ghost">{{ __('Cancel') }}</flux:button></flux:modal.close>
                <flux:button variant="danger" wire:click="leave" data-test="confirm-leave">{{ __('Leave workspace') }}</flux:button>
            </div>
        </div>
    </flux:modal>
</div>
