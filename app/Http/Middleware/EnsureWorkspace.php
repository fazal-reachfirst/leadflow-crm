<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Support\WorkspaceContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Resolves the active workspace from the user's own memberships and sets the
 * WorkspaceContext (plan §4.3). current_workspace_id is a preference, never a
 * grant: membership is re-checked on every request, including Livewire updates.
 */
class EnsureWorkspace
{
    public function __construct(private WorkspaceContext $context) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user instanceof User) {
            abort(401);
        }

        // workspaces() joins workspace_user and excludes soft-deleted workspaces,
        // so this means "member AND workspace exists".
        $workspace = $user->current_workspace_id === null
            ? null
            : $user->workspaces()->whereKey($user->current_workspace_id)->first();

        if ($workspace === null) {
            $workspace = $user->workspaces()
                ->orderBy('workspace_user.joined_at')
                ->orderBy('workspace_user.id')
                ->first();

            if ($workspace !== null || $user->current_workspace_id !== null) {
                $user->forceFill(['current_workspace_id' => $workspace?->id])->save();
            }
        }

        if ($workspace === null) {
            if ($request->expectsJson() || $request->hasHeader('X-Livewire')) {
                abort(403, 'You do not belong to a workspace.');
            }

            return redirect()->route('onboarding.workspace');
        }

        $this->context->set($workspace);

        return $next($request);
    }
}
