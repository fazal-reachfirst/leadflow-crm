<?php

use App\Exceptions\CrossWorkspaceWriteException;
use App\Exceptions\LastOwnerException;
use App\Exceptions\MissingWorkspaceContext;
use App\Exceptions\OwnershipTransferRequired;
use App\Models\Workspace;
use App\Support\WorkspaceContext;

function workspaceContext(): WorkspaceContext
{
    return app(WorkspaceContext::class);
}

test('with no workspace set, has() is false', function () {
    expect(workspaceContext()->has())->toBeFalse();
});

test('current() throws when no workspace is set', function () {
    workspaceContext()->current();
})->throws(MissingWorkspaceContext::class, 'No workspace context is set.');

test('id() throws when no workspace is set', function () {
    workspaceContext()->id();
})->throws(MissingWorkspaceContext::class);

test('set() makes the workspace current and forget() clears it', function () {
    $workspace = Workspace::factory()->create();

    workspaceContext()->set($workspace);

    expect(workspaceContext()->has())->toBeTrue()
        ->and(workspaceContext()->current()->is($workspace))->toBeTrue()
        ->and(workspaceContext()->id())->toBe($workspace->id);

    workspaceContext()->forget();

    expect(workspaceContext()->has())->toBeFalse()
        ->and(fn () => workspaceContext()->current())->toThrow(MissingWorkspaceContext::class);
});

test('runAs() makes the workspace available inside the callback and returns its result', function () {
    $workspace = Workspace::factory()->create();

    $result = workspaceContext()->runAs($workspace, function (Workspace $given) use ($workspace) {
        expect($given->is($workspace))->toBeTrue()
            ->and(workspaceContext()->id())->toBe($workspace->id);

        return 'done';
    });

    expect($result)->toBe('done');
});

test('runAs() restores an empty context afterwards', function () {
    workspaceContext()->runAs(Workspace::factory()->create(), fn () => null);

    expect(workspaceContext()->has())->toBeFalse();
});

test('runAs() restores the previous workspace after success', function () {
    [$a, $b] = Workspace::factory()->count(2)->create()->all();
    workspaceContext()->set($a);

    workspaceContext()->runAs($b, fn () => expect(workspaceContext()->id())->toBe($b->id));

    expect(workspaceContext()->id())->toBe($a->id);
});

test('nested runAs() restores each outer workspace in turn', function () {
    [$a, $b, $c] = Workspace::factory()->count(3)->create()->all();
    workspaceContext()->set($a);

    workspaceContext()->runAs($b, function () use ($b, $c) {
        workspaceContext()->runAs($c, fn () => expect(workspaceContext()->id())->toBe($c->id));

        expect(workspaceContext()->id())->toBe($b->id);
    });

    expect(workspaceContext()->id())->toBe($a->id);
});

test('runAs() restores the previous workspace when the callback throws', function () {
    [$a, $b, $c] = Workspace::factory()->count(3)->create()->all();
    workspaceContext()->set($a);

    $thrown = null;

    try {
        workspaceContext()->runAs($b, function () use ($c) {
            workspaceContext()->runAs($c, fn () => throw new RuntimeException('boom'));
        });
    } catch (RuntimeException $e) {
        $thrown = $e;
    }

    expect($thrown?->getMessage())->toBe('boom')
        ->and(workspaceContext()->id())->toBe($a->id);
});

test('the context is a scoped binding: shared within a scope, fresh in a new one', function () {
    $workspace = Workspace::factory()->create();
    $first = app(WorkspaceContext::class);
    $first->set($workspace);

    expect(app(WorkspaceContext::class))->toBe($first);

    // What Laravel does at the end of each request and queued job.
    app()->forgetScopedInstances();

    $fresh = app(WorkspaceContext::class);

    expect($fresh)->not->toBe($first)
        ->and($fresh->has())->toBeFalse()
        ->and(app()->isShared(WorkspaceContext::class))->toBeTrue();
});

test('CrossWorkspaceWriteException describes the create and update cases', function () {
    expect(fn () => throw CrossWorkspaceWriteException::onCreate('Lead', 1, 2))
        ->toThrow(CrossWorkspaceWriteException::class, 'Cannot create Lead in workspace 2 while the active workspace is 1.')
        ->and(fn () => throw CrossWorkspaceWriteException::onUpdate('Lead', 1, 2))
        ->toThrow(CrossWorkspaceWriteException::class, 'Cannot move Lead from workspace 1 to workspace 2; workspace_id is immutable.');
});

test('LastOwnerException carries the workspace', function () {
    $workspace = Workspace::factory()->create(['name' => 'Acme']);
    $e = new LastOwnerException($workspace);

    expect($e->workspace->is($workspace))->toBeTrue()
        ->and($e->getMessage())->toBe('Workspace "Acme" must keep at least one Owner.')
        ->and(fn () => throw $e)->toThrow(LastOwnerException::class);
});

test('OwnershipTransferRequired lists every blocking workspace', function () {
    $a = Workspace::factory()->create(['name' => 'A']);
    $b = Workspace::factory()->create(['name' => 'B']);
    $e = new OwnershipTransferRequired([$a, $b]);

    expect($e->workspaceNames())->toBe(['A', 'B'])
        ->and($e->workspaces)->toHaveCount(2)
        ->and($e->getMessage())->toStartWith('You are the last Owner of: A, B.')
        ->and(fn () => throw $e)->toThrow(OwnershipTransferRequired::class);
});

test('OwnershipTransferRequired requires at least one workspace', function () {
    new OwnershipTransferRequired([]);
})->throws(InvalidArgumentException::class);
