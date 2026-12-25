<?php

namespace App\Policies;

use App\Models\DealerReturnCategory;
use App\Models\User;

class DealerReturnCategoryPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('ViewAny:DealerReturnCategory');
    }

    public function update(User $user, DealerReturnCategory $record): bool
    {
        return $this->viewAny($user) && $user->can('Update:DealerReturnCategory');
    }

    public function create(User $user): bool
    {
        return $this->viewAny($user) && $user->can('Create:DealerReturnCategory');
    }

    public function delete(User $user, DealerReturnCategory $record): bool
    {
        return $this->viewAny($user) && $user->can('Delete:DealerReturnCategory');
    }
}
