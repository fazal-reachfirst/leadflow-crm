<?php

namespace App\Support;

use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Structured audit events for changes to who holds Owner
 * (milestone-3-plan §5.4). Written to the `audit` log channel after the
 * transaction commits. Never include passwords or invitation tokens.
 */
class OwnershipAudit
{
    public const GRANTED = 'workspace.owner_granted';

    public const REVOKED = 'workspace.owner_revoked';

    public const TRANSFERRED = 'workspace.ownership_transferred';

    /**
     * @param  array<string, scalar|null>  $extra  e.g. operator/ticket for the CLI
     */
    public function record(string $event, int $workspaceId, ?int $previousOwnerId, ?int $newOwnerId, ?int $actorId, array $extra = []): void
    {
        Log::channel('audit')->info($event, [
            'event' => $event,
            'workspace_id' => $workspaceId,
            'previous_owner_id' => $previousOwnerId,
            'new_owner_id' => $newOwnerId,
            'actor_id' => $actorId,
            'occurred_at' => now()->utc()->toIso8601String(),
            'request_id' => self::requestId(),
            ...$extra,
        ]);
    }

    /**
     * The correlation id for this request or command run: X-Request-Id when
     * present, otherwise a UUID generated once and kept in Laravel's Context.
     */
    public static function requestId(): string
    {
        $id = Context::get('request_id');

        if (is_string($id) && $id !== '') {
            return $id;
        }

        $header = app()->runningInConsole() ? null : request()->header('X-Request-Id');
        $id = is_string($header) && preg_match('/^[A-Za-z0-9._-]{1,100}$/', $header) ? $header : (string) Str::uuid();

        Context::add('request_id', $id);

        return $id;
    }
}
