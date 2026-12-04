<?php

namespace App\Console\Commands;

use App\Actions\Workspaces\TransferOwnership;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Support runbook tool (milestone-3-plan §5.3, M2 §7.5). Uses the same locked
 * TransferOwnership action as the app, so the Owner invariant still holds.
 * Never edit workspace_user rows by hand instead.
 */
class TransferWorkspaceOwnership extends Command
{
    protected $signature = 'workspace:transfer-ownership
        {workspace : The workspace slug}
        {email : Email of the member who becomes Owner}
        {--demote-current= : Email of the current Owner, who becomes Admin}
        {--operator= : Email of the support operator running this (required)}
        {--ticket= : Support ticket reference (required)}
        {--force : Skip the confirmation prompt}';

    protected $description = 'Transfer workspace ownership to an existing member (support use only)';

    public function handle(TransferOwnership $transferOwnership): int
    {
        $operator = trim((string) $this->option('operator'));
        $ticket = trim((string) $this->option('ticket'));

        if ($operator === '' || $ticket === '') {
            $this->error('Both --operator and --ticket are required.');

            return self::FAILURE;
        }

        $workspace = Workspace::query()->where('slug', (string) $this->argument('workspace'))->first();

        if ($workspace === null) {
            $this->error('No active workspace has that slug.');

            return self::FAILURE;
        }

        $recipient = User::query()->where('email', strtolower(trim((string) $this->argument('email'))))->first();

        if ($recipient === null || $recipient->membershipFor($workspace) === null) {
            $this->error('The new Owner must already be a member of this workspace.');

            return self::FAILURE;
        }

        $current = null;
        if (($demote = $this->option('demote-current')) !== null) {
            $current = User::query()->where('email', strtolower(trim((string) $demote)))->first();

            if ($current === null) {
                $this->error('No user has the --demote-current email.');

                return self::FAILURE;
            }
        }

        $this->table(['', ''], [
            ['Workspace', "{$workspace->name} ({$workspace->slug})"],
            ['New Owner', $recipient->email],
            ['Demote to Admin', $current !== null ? $current->email : '(nobody)'],
            ['Operator', $operator],
            ['Ticket', $ticket],
        ]);

        if (! $this->option('force') && ! $this->confirm('Transfer ownership?')) {
            $this->warn('Cancelled. Nothing was changed.');

            return self::FAILURE;
        }

        try {
            $transferOwnership->asOperator($workspace, $recipient, $current, $operator, $ticket);
        } catch (ModelNotFoundException) {
            $this->error('The new Owner is no longer a member of this workspace.');

            return self::FAILURE;
        } catch (AuthorizationException $e) {
            $this->error($e->getMessage() ?: 'Transfer refused.');

            return self::FAILURE;
        }

        $this->info('Ownership transferred. Both parties have been emailed.');

        return self::SUCCESS;
    }
}
