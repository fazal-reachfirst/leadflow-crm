<?php

namespace App\Livewire\Concerns;

use App\Exceptions\StaleWorkspace;
use App\Support\WorkspaceContext;
use Livewire\Attributes\Locked;

/**
 * Pins a Livewire component to the workspace it was rendered for
 * (milestone-3-plan §6.4).
 *
 * Livewire 4 handles an update request in this order: snapshot verified →
 * persistent middleware (EnsureWorkspace sets the context) → `hydrate` hooks →
 * property updates → action calls → render. The check runs in the hydrate
 * hook, so when the user has switched workspace in another tab NO property
 * update and NO action runs: the request stops with a 409 and a message,
 * and reloading the page re-mounts it on the current workspace.
 */
trait PinsWorkspace
{
    #[Locked]
    public ?int $pinnedWorkspaceId = null;

    public function mountPinsWorkspace(): void
    {
        $this->pinnedWorkspaceId = app(WorkspaceContext::class)->id();
    }

    public function hydratePinsWorkspace(): void
    {
        $context = app(WorkspaceContext::class);

        if ($this->pinnedWorkspaceId === null || ! $context->has() || $context->id() !== $this->pinnedWorkspaceId) {
            throw new StaleWorkspace;
        }
    }
}
