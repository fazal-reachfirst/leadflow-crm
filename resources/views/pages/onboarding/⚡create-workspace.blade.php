<?php

use App\Actions\Workspaces\CreateWorkspace;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Validate;
use Livewire\Component;

new #[Layout('layouts::auth')] #[Title('Create your workspace')] class extends Component {
    #[Validate('required|string|max:120')]
    public string $name = '';

    public function mount(): void
    {
        // A user with a valid membership doesn't need another workspace (plan §4.4).
        if (Auth::user()->workspaces()->exists()) {
            $this->redirectRoute('dashboard', navigate: true);

            return;
        }

        $this->name = CreateWorkspace::defaultNameFor(Auth::user());
    }

    public function create(CreateWorkspace $createWorkspace): void
    {
        $this->validate();

        if (Auth::user()->workspaces()->exists()) {
            $this->redirectRoute('dashboard', navigate: true);

            return;
        }

        $createWorkspace->handle(Auth::user(), trim($this->name));

        $this->redirectRoute('dashboard', navigate: true);
    }
}; ?>

<div class="flex flex-col gap-6">
    <x-auth-header
        :title="__('Create your workspace')"
        :description="__('A workspace holds your leads, pipeline and follow-ups. You can rename it later.')"
    />

    <form wire:submit="create" class="flex flex-col gap-6">
        <flux:input
            wire:model="name"
            :label="__('Business or workspace name')"
            :placeholder="__('Acme Digital')"
            required
            autofocus
            maxlength="120"
        />

        <flux:button type="submit" variant="primary" class="w-full" data-test="create-workspace-button">
            {{ __('Create workspace') }}
        </flux:button>
    </form>
</div>
