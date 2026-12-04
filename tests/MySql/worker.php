<?php

/**
 * Runs ONE membership/invitation action in its own PHP process, with its own
 * MySQL connection and transaction, for the concurrency suite (tests/MySql).
 *
 *   php tests/MySql/worker.php <action> '<json arguments>'
 *
 * Prints one JSON line: {"ok":true} or {"ok":false,"exception":...,"message":...,"code":...}.
 * Exits 0 whenever the action ran (success or a domain exception), non-zero
 * only if the worker itself could not run.
 */

use App\Actions\Invitations\AcceptInvitation;
use App\Actions\Users\DeleteUserAccount;
use App\Actions\Workspaces\ChangeMemberRole;
use App\Actions\Workspaces\LeaveWorkspace;
use App\Actions\Workspaces\RemoveMember;
use App\Actions\Workspaces\TransferOwnership;
use App\Enums\WorkspaceRole;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMembership;
use Illuminate\Contracts\Console\Kernel;
use Monolog\Handler\NullHandler;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

// Safety: never touch anything but a MySQL *_testing database.
$connection = config('database.default');
$database = (string) config("database.connections.{$connection}.database");

if (! app()->environment('testing') || $connection !== 'mysql' || ! str_ends_with($database, '_testing')) {
    fwrite(STDERR, "Refusing to run: needs APP_ENV=testing and a MySQL database ending in _testing (got {$connection}:{$database}).\n");
    exit(2);
}

// Keep ownership audit events out of storage/logs/audit.log.
config(['logging.channels.audit' => ['driver' => 'monolog', 'handler' => NullHandler::class]]);

$action = $argv[1] ?? '';
/** @var array<string, mixed> $args */
$args = json_decode($argv[2] ?? '{}', true, flags: JSON_THROW_ON_ERROR);

$user = fn (string $key): User => User::query()->findOrFail($args[$key]);
$membership = fn (string $key): WorkspaceMembership => WorkspaceMembership::query()->findOrFail($args[$key]);
$workspace = fn (string $key): Workspace => Workspace::query()->findOrFail($args[$key]);

try {
    match ($action) {
        'leave' => app(LeaveWorkspace::class)->handle($user('user'), $workspace('workspace')),
        'remove' => app(RemoveMember::class)->handle($user('actor'), $membership('target')),
        'change-role' => app(ChangeMemberRole::class)->handle($user('actor'), $membership('target'), WorkspaceRole::from($args['role']), $args['password'] ?? null),
        'transfer' => app(TransferOwnership::class)->handle($user('actor'), $workspace('workspace'), $membership('recipient'), $args['password'], (bool) ($args['stay_owner'] ?? false)),
        'delete-account' => app(DeleteUserAccount::class)->handle($user('user')),
        'accept' => app(AcceptInvitation::class)->handle($user('user'), $args['token']),
        default => throw new InvalidArgumentException("Unknown worker action [{$action}]."),
    };

    $result = ['ok' => true];
} catch (Throwable $e) {
    $result = [
        'ok' => false,
        'exception' => $e::class,
        'message' => $e->getMessage(),
        'code' => $e->getCode(),
    ];
}

echo json_encode($result, JSON_THROW_ON_ERROR).PHP_EOL;
exit(0);
