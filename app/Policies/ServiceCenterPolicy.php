<?php

namespace App\Policies;

use App\Models\ServiceCenter;
use App\Models\User;

class ServiceCenterPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('ViewAny:ServiceCenter');
    }

    public function update(User $user, ServiceCenter $record): bool
    {
        return $this->viewAny($user) && $user->can('Update:ServiceCenter');
    }

    public function create(User $user): bool
    {
        return $this->viewAny($user) && $user->can('Create:ServiceCenter');
    }

    public function delete(User $user, ServiceCenter $record): bool
    {
        return false;
    }
}
