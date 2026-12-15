<?php

namespace App\Modules\Tasks\Actions;

use App\Models\Pet;
use App\Models\Task;
use App\Models\TaskSeries;
use App\Modules\Pets\Inventory\Actions\GrantTaskRewards;
use App\Modules\Pets\Needs\Actions\RewardPetHappiness;
use App\Modules\Tasks\Enums\TaskStatus;
use App\Modules\Tasks\Services\RecurrenceScheduler;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class ResolveTask
{
    public function __construct(
        private readonly RecurrenceScheduler $scheduler,
        private readonly RewardPetHappiness $rewardPetHappiness,
        private readonly GrantTaskRewards $grantTaskRewards,
    ) {}

    public function execute(Task $task, TaskStatus $status): Task
    {
        abort_unless(in_array($status, [TaskStatus::Completed, TaskStatus::Canceled], true), 422);

        return DB::transaction(function () use ($task, $status): Task {
            $task = Task::query()->lockForUpdate()->findOrFail($task->getKey());
            abort_unless($task->status === TaskStatus::Pending, 409, 'Esta tarefa já foi concluída ou cancelada.');

            $pet = Pet::withTrashed()
                ->whereKey($task->pet_id)
                ->where('user_id', $task->user_id)
                ->lockForUpdate()
                ->first();
            abort_unless($pet !== null, 404);

            $resolvedAt = CarbonImmutable::now((string) config('app.timezone'));
            $task->status = $status;
            $task->completed_at = $status === TaskStatus::Completed ? $resolvedAt : null;
            $task->cancelled_at = $status === TaskStatus::Canceled ? $resolvedAt : null;
            $task->save();

            if ($status === TaskStatus::Completed) {
                $this->rewardPetHappiness->execute($pet, $resolvedAt);
                $this->grantTaskRewards->execute($task);
            }

            if ($task->task_series_id === null) {
                return $task;
            }

            $series = TaskSeries::query()
                ->where('user_id', $task->user_id)
                ->where('pet_id', $task->pet_id)
                ->lockForUpdate()
                ->find($task->task_series_id);

            abort_unless($series !== null, 404);

            if (! $series->isActive()) {
                return $task;
            }

            $nextNumber = ((int) $series->tasks()->max('occurrence_number')) + 1;
            $nextOccurrence = $this->scheduler->nextOccurrence($series, $task, $nextNumber);

            $series->tasks()->create([
                'user_id' => $series->user_id,
                'pet_id' => $series->pet_id,
                'occurrence_number' => $nextOccurrence['occurrence_number'],
                'title' => $series->title,
                'description' => $series->description,
                'scheduled_date' => $nextOccurrence['scheduled_date'],
                'scheduled_time' => $nextOccurrence['scheduled_time'],
            ]);

            return $task;
        });
    }
}
