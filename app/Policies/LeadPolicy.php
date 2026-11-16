<?php

namespace App\Policies;

use App\Models\Lead;
use App\Models\User;
use App\Policies\Concerns\AuthorizesWorkspaceRecords;

class LeadPolicy
{
    use AuthorizesWorkspaceRecords;

    public function viewAny(User $user): bool
    {
        return $this->isMemberOfCurrentWorkspace($user);
    }

    public function view(User $user, Lead $lead): bool
    {
        return $this->ownsRecord($user, $lead);
    }

    public function create(User $user): bool
    {
        return $this->isMemberOfCurrentWorkspace($user);
    }

    public function update(User $user, Lead $lead): bool
    {
        return $this->ownsRecord($user, $lead);
    }

    public function delete(User $user, Lead $lead): bool
    {
        return $this->ownsRecord($user, $lead);
    }
}
