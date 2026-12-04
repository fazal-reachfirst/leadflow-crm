<?php

use App\Http\Controllers\InvitationController;
use App\Http\Controllers\SwitchWorkspaceController;
use Illuminate\Support\Facades\Route;

Route::view('/', 'welcome')->name('home');

/*
| Invitations (milestone-3-plan §4.4). Public landing page; accepting needs a
| verified, signed-in account. Throttled; tokens are bearer credentials.
*/
Route::middleware('throttle:invitations')->group(function () {
    Route::get('invitations/{token}', [InvitationController::class, 'show'])->name('invitations.show');
    Route::post('invitations/{token}/accept', [InvitationController::class, 'accept'])
        ->middleware(['auth', 'verified'])
        ->name('invitations.accept');
});

/*
| Onboarding: deliberately NOT behind `workspace`, which redirects here
| (prevents a redirect loop; plan §4.4).
*/
Route::middleware(['auth', 'verified'])->group(function () {
    Route::livewire('onboarding/workspace', 'pages::onboarding.create-workspace')->name('onboarding.workspace');
});

/*
| Workspace app: web → auth → verified → workspace (plan §4.4).
*/
Route::middleware(['auth', 'verified', 'workspace'])->group(function () {
    Route::livewire('dashboard', 'pages::dashboard')->name('dashboard');

    Route::livewire('leads', 'pages::leads.index')->name('leads.index');
    Route::livewire('leads/create', 'pages::leads.form')->name('leads.create');
    Route::livewire('leads/{lead}', 'pages::leads.show')->name('leads.show');
    Route::livewire('leads/{lead}/edit', 'pages::leads.form')->name('leads.edit');

    Route::livewire('pipeline', 'pages::pipeline')->name('pipeline');
    Route::livewire('tasks', 'pages::tasks.index')->name('tasks.index');

    Route::livewire('settings/workspace', 'pages::workspace.settings')->name('workspace.settings');
    Route::livewire('settings/members', 'pages::workspace.members')->name('workspace.members');
    Route::post('workspaces/{workspace}/switch', SwitchWorkspaceController::class)->name('workspaces.switch');
});

require __DIR__.'/settings.php';
