<?php

namespace App\Policies;

use App\Models\DealerReturn;
use App\Models\User;

class DealerReturnPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('ViewAny:DealerReturn');
    }

    public function view(User $user, DealerReturn $record): bool
    {
        return $this->viewAny($user) && $user->can('View:DealerReturn')
            && ($user->hasRole('super_admin') || ! $user->depo_id || $user->depo_id === $record->depo_id);
    }

    public function create(User $user): bool
    {
        return $this->viewAny($user) && $user->can('Create:DealerReturn');
    }

    public function update(User $user, DealerReturn $record): bool
    {
        return $this->canHandle($user, $record) && $record->reviewStatus() === 'pending';
    }

    public function receive(User $user, DealerReturn $record): bool
    {
        return $this->canHandle($user, $record) && $record->status === 'approved';
    }

    public function inspect(User $user, DealerReturn $record): bool
    {
        return $this->canHandle($user, $record) && $record->status === 'awaiting_inspection';
    }

    private function canHandle(User $user, DealerReturn $record): bool
    {
        return $this->view($user, $record) && $user->can('Update:DealerReturn');
    }
}
