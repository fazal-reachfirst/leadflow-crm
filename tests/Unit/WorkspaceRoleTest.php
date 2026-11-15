<?php

use App\Enums\WorkspaceRole;

test('roles have exactly the approved backing values', function () {
    expect(array_map(fn (WorkspaceRole $r) => $r->value, WorkspaceRole::cases()))
        ->toBe(['owner', 'admin', 'member']);
});

test('every role can access and switch into its workspace', function (WorkspaceRole $role) {
    expect($role->canAccessWorkspace())->toBeTrue();
})->with(WorkspaceRole::cases());

test('owners and admins can edit workspace details, members cannot', function () {
    expect(WorkspaceRole::Owner->canEditWorkspace())->toBeTrue()
        ->and(WorkspaceRole::Admin->canEditWorkspace())->toBeTrue()
        ->and(WorkspaceRole::Member->canEditWorkspace())->toBeFalse();
});

test('member management follows the role matrix', function (WorkspaceRole $actor, WorkspaceRole $target, bool $allowed) {
    expect($actor->canManageMember($target))->toBe($allowed)
        ->and($actor->canAssignRole($target))->toBe($allowed);
})->with([
    'owner manages owner' => [WorkspaceRole::Owner, WorkspaceRole::Owner, true],
    'owner manages admin' => [WorkspaceRole::Owner, WorkspaceRole::Admin, true],
    'owner manages member' => [WorkspaceRole::Owner, WorkspaceRole::Member, true],
    'admin cannot manage owner' => [WorkspaceRole::Admin, WorkspaceRole::Owner, false],
    'admin cannot manage admin' => [WorkspaceRole::Admin, WorkspaceRole::Admin, false],
    'admin manages member' => [WorkspaceRole::Admin, WorkspaceRole::Member, true],
    'member cannot manage owner' => [WorkspaceRole::Member, WorkspaceRole::Owner, false],
    'member cannot manage admin' => [WorkspaceRole::Member, WorkspaceRole::Admin, false],
    'member cannot manage member' => [WorkspaceRole::Member, WorkspaceRole::Member, false],
]);

test('only owners can transfer ownership', function () {
    expect(WorkspaceRole::Owner->canTransferOwnership())->toBeTrue()
        ->and(WorkspaceRole::Admin->canTransferOwnership())->toBeFalse()
        ->and(WorkspaceRole::Member->canTransferOwnership())->toBeFalse();
});
