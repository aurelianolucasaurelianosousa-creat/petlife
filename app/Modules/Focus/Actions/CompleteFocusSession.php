<?php

namespace App\Modules\Focus\Actions;

use App\Models\FocusSession;
use App\Models\User;
use App\Modules\Focus\Enums\FocusSessionStatus;
use Illuminate\Support\Facades\DB;

class CompleteFocusSession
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

            $completedAt = now();
            abort_if(
                $completedAt->lt(
                    $focusSession->started_at->copy()->addMinutes($focusSession->duration_minutes->value),
                ),
                422,
                'A duração escolhida da sessão ainda não foi concluída.',
            );

            $focusSession->status = FocusSessionStatus::Completed;
            $focusSession->completed_at = $completedAt;
            $focusSession->cancelled_at = null;
            $focusSession->save();

            return $focusSession;
        });
    }
}
