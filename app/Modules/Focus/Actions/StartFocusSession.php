<?php

namespace App\Modules\Focus\Actions;

use App\Models\FocusSession;
use App\Models\User;
use App\Modules\Focus\Enums\FocusSessionCategory;
use App\Modules\Focus\Enums\FocusSessionDuration;
use App\Modules\Focus\Enums\FocusSessionStatus;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

class StartFocusSession
{
    public function execute(
        User $user,
        FocusSessionCategory $category,
        FocusSessionDuration $duration,
        ?int $taskId = null,
    ): FocusSession {
        try {
            return DB::transaction(function () use ($user, $category, $duration, $taskId): FocusSession {
                $user = User::query()->lockForUpdate()->findOrFail($user->getKey());

                $runningSession = $user->focusSessions()
                    ->where('status', FocusSessionStatus::Running->value)
                    ->lockForUpdate()
                    ->first();

                abort_if(
                    $runningSession !== null,
                    409,
                    'Já existe uma sessão de foco em andamento.',
                );

                $task = $taskId === null
                    ? null
                    : $user->tasks()->lockForUpdate()->findOrFail($taskId);

                return $user->focusSessions()->create([
                    'task_id' => $task?->getKey(),
                    'category' => $category,
                    'status' => FocusSessionStatus::Running,
                    'duration_minutes' => $duration,
                    'started_at' => now(),
                ]);
            });
        } catch (QueryException $exception) {
            if (
                ($exception->errorInfo[0] ?? null) === '23000'
                && str_contains($exception->getMessage(), 'running_user_id')
            ) {
                abort(409, 'Já existe uma sessão de foco em andamento.');
            }

            throw $exception;
        }
    }
}
