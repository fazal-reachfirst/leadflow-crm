<?php

namespace App\Policies;

use App\Models\Task;
use App\Models\User;
use App\Policies\Concerns\AuthorizesWorkspaceRecords;

class TaskPolicy
{
    use AuthorizesWorkspaceRecords;

    public function viewAny(User $user): bool
    {
        return $this->isMemberOfCurrentWorkspace($user);
    }

    public function create(User $user): bool
    {
        return $this->isMemberOfCurrentWorkspace($user);
    }

    public function update(User $user, Task $task): bool
    {
        return $this->ownsRecord($user, $task);
    }

    public function delete(User $user, Task $task): bool
    {
        return $this->ownsRecord($user, $task);
    }
}
