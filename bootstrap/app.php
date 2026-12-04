<?php

use App\Exceptions\StaleWorkspace;
use App\Http\Middleware\EnsureWorkspace;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'workspace' => EnsureWorkspace::class,
        ]);

        // The context must be set before route model binding, so bound tenant
        // models resolve through WorkspaceScope (another workspace's id → 404).
        $middleware->prependToPriorityList(
            before: SubstituteBindings::class,
            prepend: EnsureWorkspace::class,
        );
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Invitation tokens are bearer credentials: never flash them back into the session.
        $exceptions->dontFlash(['invitation']);

        // A stale tab (milestone-3-plan §6.4): explain and offer a reload.
        $exceptions->render(fn (StaleWorkspace $e, Request $request) => $request->expectsJson() && ! $request->hasHeader('X-Livewire')
            ? response()->json(['message' => $e->getMessage()], 409)
            : response()->view('errors.stale-workspace', [], 409));

        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
