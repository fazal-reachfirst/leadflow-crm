<?php

/*
| Architecture rules for multi-tenancy (milestone-3-plan Step 7, M2 §5.1, §7.1, §9.6).
|
| These scan the source of app/ and resources/views (Livewire pages are Blade
| files, so class-based arch rules can't see them). Every rule has a matching
| "catches a violation" test that feeds it a known-bad snippet, so a rule that
| silently stops matching would fail here too.
*/

use App\Models\Activity;
use App\Models\Concerns\BelongsToWorkspace;
use App\Models\Lead;
use App\Models\Task;
use App\Models\WorkspaceInvitation;
use App\Models\WorkspaceMembership;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * @return array<string, string> relative path => contents
 */
function sourceFiles(): array
{
    $files = [];
    $roots = [base_path('app'), base_path('resources/views')];

    foreach ($roots as $root) {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            if ($file->isFile() && str_ends_with($file->getFilename(), '.php')) {
                $relative = str_replace('\\', '/', Str::after($file->getPathname(), base_path().DIRECTORY_SEPARATOR));
                $files[$relative] = file_get_contents($file->getPathname());
            }
        }
    }

    return $files;
}

/**
 * Rule 1: WorkspaceScope may only be bypassed in allowlisted places, and every
 * bypass needs a `// workspace-scope-bypass: <reason>` comment on the line above.
 *
 * @param  array<string, string>  $files
 * @return list<string>
 */
function scopeBypassViolations(array $files): array
{
    $allowed = [
        'app/Models/Concerns/BelongsToWorkspace.php',          // defines the sanctioned bypass
        'app/Actions/Invitations/FindInvitationByToken.php',  // D-M3-9
    ];
    $allowedPrefixes = ['app/Console/Commands/'];

    $violations = [];
    foreach ($files as $path => $source) {
        $lines = preg_split('/\R/', $source);
        foreach ($lines as $i => $line) {
            if (! preg_match('/withoutGlobalScopes?\(|withoutWorkspaceScope\(/', $line)) {
                continue;
            }
            if (str_contains($line, 'function scopeWithoutWorkspaceScope') || preg_match('/^\s*(\*|\/\/)/', $line)) {
                continue; // the definition itself, or a comment
            }
            $isAllowed = in_array($path, $allowed, true) || Str::startsWith($path, $allowedPrefixes);
            $hasReason = $path === 'app/Models/Concerns/BelongsToWorkspace.php'
                || str_contains($lines[$i - 1] ?? '', 'workspace-scope-bypass:');

            if (! $isAllowed) {
                $violations[] = "{$path}:".($i + 1).' bypasses WorkspaceScope outside the allowlist';
            } elseif (! $hasReason) {
                $violations[] = "{$path}:".($i + 1).' bypass is missing a "// workspace-scope-bypass: <reason>" comment';
            }
        }
    }

    return $violations;
}

/**
 * Rule 2: workspace_user rows are only written by the membership actions.
 *
 * @param  array<string, string>  $files
 * @return list<string>
 */
function membershipWriteViolations(array $files): array
{
    $allowedPrefixes = [
        'app/Actions/Workspaces/',
        'app/Actions/Invitations/',
        'app/Actions/Users/DeleteUserAccount.php',
        'app/Support/WorkspaceOwnership.php',
    ];
    $patterns = [
        '/WorkspaceMembership::(create|forceCreate|insert|upsert|updateOrCreate|firstOrCreate)\(/',
        '/WorkspaceMembership::query\(\)[^;]*->(update|delete|forceDelete|insert)\(/s',
        '/table\(\s*[\'"]workspace_user[\'"]\s*\)[^;]*->(insert|update|delete|upsert)\(/s',
        '/->memberships\(\)\s*->\s*(create|update|delete|save)/',
        '/->(members|workspaces)\(\)\s*->\s*(attach|detach|sync|syncWithoutDetaching|updateExistingPivot)\(/',
    ];

    $violations = [];
    foreach ($files as $path => $source) {
        if (Str::startsWith($path, $allowedPrefixes)) {
            continue;
        }
        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $source, $m)) {
                $violations[] = "{$path} writes workspace memberships ({$m[0]})";
            }
        }
    }

    return $violations;
}

/**
 * Rule 5: no plain `exists:` / Rule::exists() against tenant tables — use
 * WorkspaceRules::exists()/member(), which add the workspace condition.
 *
 * @param  array<string, string>  $files
 * @return list<string>
 */
function unscopedExistsViolations(array $files): array
{
    $tenantTables = 'leads|tasks|activities|workspace_invitations|workspace_user';
    $violations = [];

    foreach ($files as $path => $source) {
        if ($path === 'app/Support/WorkspaceRules.php') {
            continue;
        }
        if (preg_match("/['\"][^'\"]*exists:({$tenantTables})[,'\"]/", $source, $m)
            || preg_match("/(Rule::exists|new Exists)\(\s*['\"]({$tenantTables})['\"]/", $source, $m)) {
            $violations[] = "{$path} validates against a tenant table without the workspace scope ({$m[0]})";
        }
    }

    return $violations;
}

/**
 * Rule 6: workspace Livewire pages must extend WorkspaceComponent (stale-tab
 * pinning, §6.4). User-level areas are excluded.
 *
 * @param  array<string, string>  $files
 * @return list<string>
 */
function unpinnedComponentViolations(array $files): array
{
    $excluded = ['resources/views/pages/auth/', 'resources/views/pages/settings/', 'resources/views/pages/onboarding/'];
    $violations = [];

    foreach ($files as $path => $source) {
        if (! Str::startsWith($path, 'resources/views/pages/') || Str::startsWith($path, $excluded)) {
            continue;
        }
        if (preg_match('/class extends (\w+)/', $source, $m) && $m[1] !== 'WorkspaceComponent') {
            $violations[] = "{$path} extends {$m[1]} instead of WorkspaceComponent";
        }
    }

    return $violations;
}

/**
 * Tenant models: every app/Models class whose table has a workspace_id column.
 *
 * @return array<class-string<Model>, string> class => table
 */
function tenantModels(): array
{
    $models = [];
    foreach (glob(app_path('Models/*.php')) as $file) {
        $class = 'App\\Models\\'.basename($file, '.php');
        if (! class_exists($class) || ! is_subclass_of($class, Model::class) || (new ReflectionClass($class))->isAbstract()) {
            continue;
        }
        $table = (new $class)->getTable();
        if (Schema::hasColumn($table, 'workspace_id')) {
            $models[$class] = $table;
        }
    }

    return $models;
}

/*
| The rules, applied to the real code
*/

test('WorkspaceScope is only bypassed in allowlisted places, each with a reason', function () {
    expect(scopeBypassViolations(sourceFiles()))->toBe([]);
});

test('workspace memberships are only written by the membership actions', function () {
    expect(membershipWriteViolations(sourceFiles()))->toBe([]);
});

test('every model with a workspace_id column uses BelongsToWorkspace', function () {
    // workspace_user is the membership pivot itself: it is managed by the
    // locked membership actions (rule 2), not by WorkspaceScope.
    $exempt = [WorkspaceMembership::class];

    $tenant = tenantModels();
    expect(array_keys($tenant))->toContain(Lead::class, Task::class, Activity::class, WorkspaceInvitation::class);

    foreach ($tenant as $class => $table) {
        if (in_array($class, $exempt, true)) {
            continue;
        }
        expect(in_array(BelongsToWorkspace::class, class_uses_recursive($class), true))
            ->toBeTrue("{$class} ({$table}) has workspace_id but does not use BelongsToWorkspace");
    }
});

test('no tenant model allows mass assignment of workspace_id', function () {
    // The membership pivot is exempt for the same reason as above: it is only
    // ever created by the membership actions, which set workspace_id from a
    // locked, authorised workspace (rule 2).
    $exempt = [WorkspaceMembership::class];

    foreach (tenantModels() as $class => $table) {
        if (in_array($class, $exempt, true)) {
            continue;
        }
        $model = new $class;
        expect($model->isFillable('workspace_id'))->toBeFalse("{$class} lets workspace_id be mass-assigned");
    }
});

test('no validation uses a plain exists rule against tenant tables', function () {
    expect(unscopedExistsViolations(sourceFiles()))->toBe([]);
});

test('workspace Livewire pages are pinned to their workspace', function () {
    expect(unpinnedComponentViolations(sourceFiles()))->toBe([]);
});

/*
| Each rule catches a deliberate violation
*/

test('rule 1 catches an unapproved or unexplained bypass', function () {
    expect(scopeBypassViolations(['app/Http/Controllers/X.php' => "<?php\nLead::query()->withoutGlobalScopes()->get();"]))->toHaveCount(1)
        ->and(scopeBypassViolations(['resources/views/pages/x.blade.php' => "<?php\nLead::withoutWorkspaceScope()->get();"]))->toHaveCount(1)
        ->and(scopeBypassViolations(['app/Console/Commands/Fix.php' => "<?php\nLead::withoutWorkspaceScope()->get();"]))->toHaveCount(1)
        ->and(scopeBypassViolations(['app/Console/Commands/Fix.php' => "<?php\n// workspace-scope-bypass: nightly cleanup\nLead::withoutWorkspaceScope()->get();"]))->toBe([]);
});

test('rule 2 catches membership writes outside the actions', function () {
    expect(membershipWriteViolations(['app/Http/Controllers/X.php' => '<?php WorkspaceMembership::create([]);']))->toHaveCount(1)
        ->and(membershipWriteViolations(['resources/views/pages/x.blade.php' => "<?php WorkspaceMembership::query()->where('id', 1)->update(['role' => 'owner']);"]))->toHaveCount(1)
        ->and(membershipWriteViolations(['app/Models/X.php' => "<?php DB::table('workspace_user')->delete();"]))->toHaveCount(1)
        ->and(membershipWriteViolations(['app/X.php' => '<?php $user->workspaces()->attach(1);']))->toHaveCount(1)
        ->and(membershipWriteViolations(['app/Actions/Workspaces/X.php' => '<?php WorkspaceMembership::create([]);']))->toBe([]);
});

test('rule 5 catches plain exists rules on tenant tables', function () {
    expect(unscopedExistsViolations(['app/X.php' => "<?php ['lead_id' => 'required|exists:leads,id'];"]))->toHaveCount(1)
        ->and(unscopedExistsViolations(['app/X.php' => "<?php Rule::exists('tasks', 'id');"]))->toHaveCount(1)
        ->and(unscopedExistsViolations(['app/X.php' => "<?php ['user_id' => 'exists:users,id'];"]))->toBe([]);
});

test('rule 6 catches an unpinned workspace page', function () {
    expect(unpinnedComponentViolations(['resources/views/pages/leads/⚡x.blade.php' => '<?php new class extends Component {};']))->toHaveCount(1)
        ->and(unpinnedComponentViolations(['resources/views/pages/settings/⚡x.blade.php' => '<?php new class extends Component {};']))->toBe([]);
});
