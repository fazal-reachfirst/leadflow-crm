<?php

namespace App\Support;

use App\Exceptions\MissingWorkspaceContext;
use App\Models\Workspace;
use Closure;

/**
 * Which workspace the current code is operating in (plan §4.1).
 *
 * It holds the workspace only: no role, membership or authorization decision.
 * Who may do what is answered by policies from verified membership.
 *
 * Registered as a scoped binding, so it is reset at the end of every request
 * and queued job. It is only ever set by trusted code (the workspace and job
 * middleware, and runAs()), never from request input.
 */
class WorkspaceContext
{
    private ?Workspace $workspace = null;

    /**
     * @throws MissingWorkspaceContext
     */
    public function current(): Workspace
    {
        return $this->workspace ?? throw MissingWorkspaceContext::make();
    }

    /**
     * @throws MissingWorkspaceContext
     */
    public function id(): int
    {
        return $this->current()->id;
    }

    public function has(): bool
    {
        return $this->workspace !== null;
    }

    public function set(Workspace $workspace): void
    {
        $this->workspace = $workspace;
    }

    public function forget(): void
    {
        $this->workspace = null;
    }

    /**
     * Run $callback inside $workspace, then restore whatever context was active
     * before (including none), even if the callback throws. Nests safely.
     *
     * @template TReturn
     *
     * @param  Closure(Workspace): TReturn  $callback
     * @return TReturn
     */
    public function runAs(Workspace $workspace, Closure $callback): mixed
    {
        $previous = $this->workspace;
        $this->workspace = $workspace;

        try {
            return $callback($workspace);
        } finally {
            $this->workspace = $previous;
        }
    }
}
