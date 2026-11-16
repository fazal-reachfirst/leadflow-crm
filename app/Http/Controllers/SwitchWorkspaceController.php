<?php

namespace App\Http\Controllers;

use App\Actions\Workspaces\SwitchWorkspace;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class SwitchWorkspaceController extends Controller
{
    public function __invoke(Request $request, Workspace $workspace, SwitchWorkspace $switch): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        $switch->handle($user, $workspace);

        return redirect()->route('dashboard');
    }
}
