<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\DealerAlias;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Foundation\Auth\User as AuthUser;

class DealerAliasPolicy
{
    use HandlesAuthorization;

    public function viewAny(AuthUser $authUser): bool
    {
        return $authUser->can('ViewAny:DealerAlias');
    }

    public function view(AuthUser $authUser, DealerAlias $dealerAlias): bool
    {
        return $authUser->can('View:DealerAlias');
    }

    public function create(AuthUser $authUser): bool
    {
        return $authUser->can('Create:DealerAlias');
    }

    public function update(AuthUser $authUser, DealerAlias $dealerAlias): bool
    {
        return $authUser->can('Update:DealerAlias');
    }

    public function delete(AuthUser $authUser, DealerAlias $dealerAlias): bool
    {
        return $authUser->can('Delete:DealerAlias');
    }

    public function deleteAny(AuthUser $authUser): bool
    {
        return $authUser->can('DeleteAny:DealerAlias');
    }

    public function restore(AuthUser $authUser, DealerAlias $dealerAlias): bool
    {
        return $authUser->can('Restore:DealerAlias');
    }

    public function forceDelete(AuthUser $authUser, DealerAlias $dealerAlias): bool
    {
        return $authUser->can('ForceDelete:DealerAlias');
    }

    public function forceDeleteAny(AuthUser $authUser): bool
    {
        return $authUser->can('ForceDeleteAny:DealerAlias');
    }

    public function restoreAny(AuthUser $authUser): bool
    {
        return $authUser->can('RestoreAny:DealerAlias');
    }

    public function replicate(AuthUser $authUser, DealerAlias $dealerAlias): bool
    {
        return $authUser->can('Replicate:DealerAlias');
    }

    public function reorder(AuthUser $authUser): bool
    {
        return $authUser->can('Reorder:DealerAlias');
    }
}
