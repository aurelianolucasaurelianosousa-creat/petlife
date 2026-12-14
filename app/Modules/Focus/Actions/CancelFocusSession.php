<?php

namespace App\Modules\Focus\Actions;

use App\Models\FocusSession;
use App\Models\User;
use App\Modules\Focus\Enums\FocusSessionStatus;
use Illuminate\Support\Facades\DB;

class CancelFocusSession
{
    public function execute(User $user, string $focusSessionId): FocusSession
    {
        return DB::transaction(function () use ($user, $focusSessionId): FocusSession {
            $focusSession = $user->focusSessions()
                ->lockForUpdate()
                ->findOrFail($focusSessionId);

            abort_unless(
                $focusSession->status === FocusSessionStatus::Running,
                409,
                'Esta sessão já foi encerrada.',
            );

            $focusSession->status = FocusSessionStatus::Cancelled;
            $focusSession->cancelled_at = now();
            $focusSession->completed_at = null;
            $focusSession->save();

            return $focusSession;
        });
    }
}
