<?php

namespace Tests\MySql;

use App\Enums\WorkspaceRole;
use App\Models\Workspace;
use App\Models\WorkspaceMembership;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Base for the MySQL concurrency suite (milestone-3-plan Step 8).
 *
 * Data must be committed for the worker processes to see it, so this suite
 * truncates tables between tests instead of wrapping them in a transaction.
 *
 * race() is deterministic, never timing-based: the test itself holds a row
 * lock on a workspace, starts every worker, waits until MySQL reports each
 * worker's transaction as blocked on a lock (LOCK WAIT), and only then
 * releases its lock. All workers are therefore genuinely contending for the
 * same rows when the race starts. If an action stopped taking its row locks,
 * its worker would never block and race() fails loudly.
 */
abstract class MySqlTestCase extends TestCase
{
    use DatabaseTruncation;

    private const WORKER_TIMEOUT_SECONDS = 60;

    private const LOCK_WAIT_TIMEOUT_SECONDS = 30;

    protected function beforeTruncatingDatabase(): void
    {
        $connection = config('database.default');
        $database = (string) config("database.connections.{$connection}.database");

        if ($connection !== 'mysql' || ! str_ends_with($database, '_testing')) {
            throw new RuntimeException("The MySQL suite truncates every table; refusing to run against [{$connection}:{$database}]. Use phpunit.mysql.xml.");
        }
    }

    /**
     * Run each job in its own process, released together while all are
     * blocked on $gateWorkspace's row lock. Returns one result per job, in
     * the same order: ['ok' => bool, 'exception' => ?string, 'message' => ?string].
     *
     * @param  array<int, array{0: string, 1: array<string, mixed>}>  $jobs  [action, arguments]
     * @return array<int, array{ok: bool, exception?: string, message?: string, code?: int|string}>
     */
    protected function race(Workspace $gateWorkspace, array $jobs): array
    {
        $processes = [];

        DB::beginTransaction();

        try {
            DB::select('select id from workspaces where id = ? for update', [$gateWorkspace->id]);

            foreach ($jobs as [$action, $arguments]) {
                $process = new Process(
                    [PHP_BINARY, base_path('tests/MySql/worker.php'), $action, json_encode($arguments, JSON_THROW_ON_ERROR)],
                    base_path(),
                    $this->workerEnvironment(),
                    timeout: self::WORKER_TIMEOUT_SECONDS,
                );
                $process->start();
                $processes[] = $process;
            }

            $this->waitUntilBlocked(count($jobs), $processes);
        } finally {
            // Release the gate (also on failure, so no worker is left hanging).
            DB::commit();
        }

        return array_map(function (Process $process): array {
            $process->wait();

            $output = trim($process->getOutput());

            if (! $process->isSuccessful() || $output === '') {
                throw new RuntimeException("Worker failed (exit {$process->getExitCode()}):\n{$output}\n{$process->getErrorOutput()}");
            }

            /** @var array{ok: bool, exception?: string, message?: string, code?: int|string} */
            return json_decode($output, true, flags: JSON_THROW_ON_ERROR);
        }, $processes);
    }

    /**
     * Poll MySQL until $count transactions on this database are waiting for a
     * lock. This is a state check, not a sleep-and-hope.
     *
     * @param  array<int, Process>  $processes
     */
    private function waitUntilBlocked(int $count, array $processes): void
    {
        $database = (string) config('database.connections.mysql.database');
        $deadline = microtime(true) + self::LOCK_WAIT_TIMEOUT_SECONDS;

        while (true) {
            $waiting = (int) DB::scalar(
                "select count(*) from information_schema.innodb_trx t
                 join information_schema.processlist p on p.id = t.trx_mysql_thread_id
                 where t.trx_state = 'LOCK WAIT' and p.db = ?",
                [$database],
            );

            if ($waiting >= $count) {
                return;
            }

            foreach ($processes as $process) {
                if (! $process->isRunning()) {
                    throw new RuntimeException(
                        "A worker finished before the gate was released, so it never waited for the workspace row lock.\n"
                        ."Did an action stop locking (WorkspaceOwnership::lock)?\n".$process->getOutput().$process->getErrorOutput()
                    );
                }
            }

            if (microtime(true) > $deadline) {
                foreach ($processes as $process) {
                    $process->stop(0);
                }

                $sessions = DB::select('select id, command, state, info from information_schema.processlist where db = ?', [$database]);
                $output = implode("\n", array_map(fn (Process $p): string => $p->getOutput().$p->getErrorOutput(), $processes));

                throw new RuntimeException(
                    "Only {$waiting} of {$count} workers were blocked on a lock after ".self::LOCK_WAIT_TIMEOUT_SECONDS."s.\n"
                    .'Sessions: '.json_encode($sessions)."\nWorker output: {$output}"
                );
            }

            // InnoDB refreshes the INNODB_TRX cache only when it has not been
            // read for 100 ms; polling faster would keep reading stale data.
            usleep(250_000);
        }
    }

    /**
     * The worker connects to the same database as this test.
     *
     * @return array<string, string>
     */
    private function workerEnvironment(): array
    {
        $db = config('database.connections.mysql');

        return [
            'APP_ENV' => 'testing',
            'DB_CONNECTION' => 'mysql',
            'DB_URL' => '',
            'DB_HOST' => (string) $db['host'],
            'DB_PORT' => (string) $db['port'],
            'DB_DATABASE' => (string) $db['database'],
            'DB_USERNAME' => (string) $db['username'],
            'DB_PASSWORD' => (string) $db['password'],
            'BCRYPT_ROUNDS' => '4',
            'CACHE_STORE' => 'array',
            'SESSION_DRIVER' => 'array',
            'MAIL_MAILER' => 'array',
            'QUEUE_CONNECTION' => 'sync',
            'BROADCAST_CONNECTION' => 'null',
        ];
    }

    /**
     * Assert exactly one job succeeded and every other one failed with $expected.
     *
     * @param  array<int, array{ok: bool, exception?: string}>  $results
     * @param  class-string|array<int, class-string>  $expected
     * @return int index of the winning job
     */
    protected function assertExactlyOneWins(array $results, string|array $expected): int
    {
        $winners = array_keys(array_filter($results, fn (array $r): bool => $r['ok']));

        expect($winners)->toHaveCount(1, 'Expected exactly one success, got: '.json_encode($results));

        foreach ($results as $index => $result) {
            if ($index !== $winners[0]) {
                expect($result['exception'] ?? null)->toBeIn((array) $expected, 'Unexpected failure: '.json_encode($result));
            }
        }

        return $winners[0];
    }

    protected function ownerCount(Workspace $workspace): int
    {
        return WorkspaceMembership::query()
            ->where('workspace_id', $workspace->id)
            ->where('role', WorkspaceRole::Owner->value)
            ->count();
    }
}
