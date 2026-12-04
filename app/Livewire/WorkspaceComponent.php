<?php

namespace App\Livewire;

use App\Livewire\Concerns\PinsWorkspace;
use Livewire\Component;

/**
 * Base class for Livewire components that work inside a workspace. It pins
 * the component to the workspace it was rendered for, so a tab left open
 * after switching workspace can't write anything (milestone-3-plan §6.4).
 */
abstract class WorkspaceComponent extends Component
{
    use PinsWorkspace;
}
