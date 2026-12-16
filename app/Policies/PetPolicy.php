<?php

namespace App\Policies;

use App\Models\Pet;
use App\Models\User;

class PetPolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function create(User $user): bool
    {
        return true;
    }

    public function view(User $user, Pet $pet): bool
    {
        return $user->is($pet->user);
    }

    public function update(User $user, Pet $pet): bool
    {
        return $user->is($pet->user) && ! $pet->trashed();
    }

    public function delete(User $user, Pet $pet): bool
    {
        return $user->is($pet->user) && ! $pet->trashed();
    }

    public function forceDelete(User $user, Pet $pet): bool
    {
        return $user->is($pet->user);
    }

    public function restore(User $user, Pet $pet): bool
    {
        return $user->is($pet->user);
    }
}
