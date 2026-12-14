<?php

namespace App\Policies;

use App\Models\FocusSession;
use App\Models\User;

class FocusSessionPolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, FocusSession $focusSession): bool
    {
        return $user->is($focusSession->user);
    }

    public function create(User $user): bool
    {
        return true;
    }

    public function update(User $user, FocusSession $focusSession): bool
    {
        return $user->is($focusSession->user);
    }
}
