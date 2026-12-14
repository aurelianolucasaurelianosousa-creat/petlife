<?php

namespace App\Modules\Focus\Services;

use App\Models\User;
use App\Modules\Focus\Enums\FocusSessionStatus;
use Carbon\CarbonImmutable;

class FocusStreakService
{
    public function forUser(User $user): int
    {
        $timezone = (string) config('app.timezone', 'America/Sao_Paulo');
        $today = CarbonImmutable::now($timezone)->startOfDay();
        $completedDates = $user->focusSessions()
            ->where('status', FocusSessionStatus::Completed->value)
            ->whereNotNull('completed_at')
            ->pluck('completed_at')
            ->map(fn (string $completedAt): string => CarbonImmutable::parse($completedAt, $timezone)
                ->setTimezone($timezone)
                ->toDateString())
            ->unique()
            ->flip();

        $date = $today;

        if (! $completedDates->has($date->toDateString())) {
            $date = $date->subDay();

            if (! $completedDates->has($date->toDateString())) {
                return 0;
            }
        }

        $streak = 0;

        while ($completedDates->has($date->toDateString())) {
            $streak++;
            $date = $date->subDay();
        }

        return $streak;
    }
}
