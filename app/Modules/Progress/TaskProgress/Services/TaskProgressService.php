<?php

namespace App\Modules\Progress\TaskProgress\Services;

use App\Models\Task;
use App\Models\User;
use App\Modules\Tasks\Enums\TaskStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

class TaskProgressService
{
    /**
     * @param  array{from: string, to: string, pet_id?: int|string|null}  $filters
     * @return array<string, mixed>
     */
    public function forUser(User $user, array $filters): array
    {
        $timezone = (string) config('app.timezone', 'America/Sao_Paulo');
        $now = CarbonImmutable::now($timezone)->startOfSecond();
        $petId = isset($filters['pet_id']) && $filters['pet_id'] !== ''
            ? (int) $filters['pet_id']
            : null;
        $query = $this->tasksForPeriod($user, $filters['from'], $filters['to'], $petId, $now);
        $overdueCondition = <<<'SQL'
            DATE(scheduled_date) < ?
            OR (
                DATE(scheduled_date) = ?
                AND scheduled_time IS NOT NULL
                AND TIME(scheduled_time) < ?
            )
            SQL;

        $counts = (clone $query)
            ->selectRaw(
                <<<SQL
                    COALESCE(SUM(CASE WHEN status = ? THEN 1 ELSE 0 END), 0) AS completed_count,
                    COALESCE(SUM(CASE
                        WHEN status = ? AND NOT ({$overdueCondition})
                        THEN 1 ELSE 0
                    END), 0) AS pending_count,
                    COALESCE(SUM(CASE WHEN status = ? THEN 1 ELSE 0 END), 0) AS canceled_count,
                    COALESCE(SUM(CASE
                        WHEN status = ?
                        AND ({$overdueCondition})
                        THEN 1 ELSE 0
                    END), 0) AS overdue_count
                    SQL,
                [
                    TaskStatus::Completed->value,
                    TaskStatus::Pending->value,
                    $now->toDateString(),
                    $now->toDateString(),
                    $now->format('H:i:s'),
                    TaskStatus::Canceled->value,
                    TaskStatus::Pending->value,
                    $now->toDateString(),
                    $now->toDateString(),
                    $now->format('H:i:s'),
                ],
            )
            ->first();

        $completed = (int) $counts->completed_count;
        $pending = (int) $counts->pending_count;
        $canceled = (int) $counts->canceled_count;
        $denominator = $completed + $canceled;

        $history = $query
            ->with([
                'pet' => fn ($relation) => $relation->withTrashed(),
                'series',
            ])
            ->orderByRaw(
                'CASE
                    WHEN status = ? AND completed_at IS NOT NULL THEN DATE(completed_at)
                    WHEN status = ? AND cancelled_at IS NOT NULL THEN DATE(cancelled_at)
                    ELSE DATE(scheduled_date)
                END DESC',
                [TaskStatus::Completed->value, TaskStatus::Canceled->value],
            )
            ->orderByRaw(
                'CASE
                    WHEN status = ? AND completed_at IS NOT NULL THEN TIME(completed_at)
                    WHEN status = ? AND cancelled_at IS NOT NULL THEN TIME(cancelled_at)
                    ELSE COALESCE(scheduled_time, ?)
                END DESC',
                [TaskStatus::Completed->value, TaskStatus::Canceled->value, '23:59:59'],
            )
            ->orderByDesc('id')
            ->paginate(15)
            ->appends($filters)
            ->through(fn (Task $task): array => $this->taskData($task, $now));

        return [
            'filters' => [
                'from' => $filters['from'],
                'to' => $filters['to'],
                'pet_id' => $petId,
            ],
            'timezone' => $timezone,
            'metrics' => [
                'completed' => $completed,
                'pending' => $pending,
                'overdue' => (int) $counts->overdue_count,
                'canceled' => $canceled,
                'completion_rate' => $denominator === 0 ? 0 : $completed / $denominator,
            ],
            'history' => $history,
        ];
    }

    private function tasksForPeriod(
        User $user,
        string $from,
        string $to,
        ?int $petId,
        CarbonImmutable $now,
    ): Builder {
        $exclusiveEnd = CarbonImmutable::parse($to, (string) config('app.timezone'))
            ->addDay()
            ->toDateString();
        $today = $now->toDateString();
        $periodIncludesToday = $from <= $today && $to >= $today;
        $resolvedDateRange = static function (
            Builder $query,
            string $timestampColumn,
        ) use ($from, $to, $exclusiveEnd): void {
            $query->where(function (Builder $query) use ($timestampColumn, $from, $to, $exclusiveEnd): void {
                $query->where(function (Builder $query) use ($timestampColumn, $from, $to): void {
                    $query->whereNotNull($timestampColumn)
                        ->whereDate($timestampColumn, '>=', $from)
                        ->whereDate($timestampColumn, '<=', $to);
                })->orWhere(function (Builder $query) use ($timestampColumn, $from, $exclusiveEnd): void {
                    $query->whereNull($timestampColumn)
                        ->where('scheduled_date', '>=', $from)
                        ->where('scheduled_date', '<', $exclusiveEnd);
                });
            });
        };

        return $user->tasks()->getQuery()
            ->where(function (Builder $query) use (
                $resolvedDateRange,
                $from,
                $exclusiveEnd,
                $periodIncludesToday,
            ): void {
                $query->where(function (Builder $query) use ($resolvedDateRange): void {
                    $query->where('status', TaskStatus::Completed->value)
                        ->where(function (Builder $query) use ($resolvedDateRange): void {
                            $resolvedDateRange($query, 'completed_at');
                        });
                })->orWhere(function (Builder $query) use ($resolvedDateRange): void {
                    $query->where('status', TaskStatus::Canceled->value)
                        ->where(function (Builder $query) use ($resolvedDateRange): void {
                            $resolvedDateRange($query, 'cancelled_at');
                        });
                })->orWhere(function (Builder $query) use ($from, $exclusiveEnd, $periodIncludesToday): void {
                    $query->where('status', TaskStatus::Pending->value)
                        ->where(function (Builder $query) use ($from, $exclusiveEnd, $periodIncludesToday): void {
                            $query->where('scheduled_date', '>=', $from)
                                ->where('scheduled_date', '<', $exclusiveEnd);

                            if ($periodIncludesToday) {
                                $query->orWhere('scheduled_date', '<', $from);
                            }
                        });
                });
            })
            ->when($petId !== null, fn (Builder $query) => $query->where('pet_id', $petId));
    }

    /**
     * @return array<string, mixed>
     */
    private function taskData(Task $task, CarbonImmutable $now): array
    {
        $pet = $task->pet;
        $pet = $pet !== null && (int) $pet->user_id === (int) $task->user_id
            ? $pet
            : null;
        $series = $task->series;
        $series = $pet !== null
            && $series !== null
            && (int) $series->user_id === (int) $task->user_id
            && (int) $series->pet_id === (int) $task->pet_id
                ? $series
                : null;

        return [
            'id' => $task->getKey(),
            'pet_id' => $pet?->getKey(),
            'pet_name' => $pet?->name ?? 'Pet indisponível',
            'pet_archived' => $pet?->trashed(),
            'title' => $task->title,
            'description' => $task->description,
            'scheduled_date' => $task->scheduled_date->toDateString(),
            'scheduled_time' => $task->scheduled_time === null
                ? null
                : substr($task->scheduled_time, 0, 5),
            'status' => $task->status->value,
            'is_overdue' => $this->isOverdue($task, $now),
            'completed_at' => $task->completed_at?->toISOString(),
            'cancelled_at' => $task->cancelled_at?->toISOString(),
            'event_at' => $this->eventAt($task),
            'series_id' => $series?->getKey(),
            'series_frequency' => $series?->frequency?->value,
            'occurrence_number' => $series === null ? null : $task->occurrence_number,
        ];
    }

    private function isOverdue(Task $task, CarbonImmutable $now): bool
    {
        if ($task->status !== TaskStatus::Pending) {
            return false;
        }

        $date = $task->scheduled_date->toDateString();
        $today = $now->toDateString();

        if ($date < $today) {
            return true;
        }

        if ($date > $today || $task->scheduled_time === null) {
            return false;
        }

        $scheduledAt = CarbonImmutable::parse(
            $date.' '.$task->scheduled_time,
            $now->getTimezone(),
        );

        return $scheduledAt->lessThan($now);
    }

    private function eventAt(Task $task): ?string
    {
        if ($task->status === TaskStatus::Completed) {
            return $task->completed_at?->toISOString();
        }

        if ($task->status === TaskStatus::Canceled) {
            return $task->cancelled_at?->toISOString();
        }

        return CarbonImmutable::parse(
            $task->scheduled_date->toDateString().' '.($task->scheduled_time ?? '23:59:59'),
            (string) config('app.timezone'),
        )->toISOString();
    }
}
