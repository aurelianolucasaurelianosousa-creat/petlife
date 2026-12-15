<?php

namespace App\Modules\Pets\Inventory\Actions;

use App\Models\Pet;
use App\Models\Task;
use App\Modules\Pets\Inventory\Models\PetInventory;
use App\Modules\Pets\Inventory\Models\TaskRewardGrant;
use App\Modules\Tasks\Enums\TaskStatus;
use Illuminate\Support\Facades\DB;

class GrantTaskRewards
{
    public function __construct(private readonly InitializePetInventory $initializePetInventory) {}

    public function execute(Task $task): void
    {
        DB::transaction(function () use ($task): void {
            $task = Task::query()->lockForUpdate()->findOrFail($task->getKey());
            abort_unless($task->status === TaskStatus::Completed, 409);

            if (TaskRewardGrant::query()->where('task_id', $task->getKey())->lockForUpdate()->exists()) {
                return;
            }

            $pet = Pet::withTrashed()
                ->whereKey($task->pet_id)
                ->where('user_id', $task->user_id)
                ->lockForUpdate()
                ->firstOrFail();
            $inventory = $this->initializePetInventory->execute($pet);
            $inventory = PetInventory::query()
                ->lockForUpdate()
                ->findOrFail($inventory->getKey());

            $foodAdded = $pet->trashed() ? 0 : min(1, 3 - $inventory->food_count);
            $waterAdded = $pet->trashed() ? 0 : min(1, 3 - $inventory->water_count);

            TaskRewardGrant::query()->create([
                'task_id' => $task->getKey(),
                'food_added' => $foodAdded,
                'water_added' => $waterAdded,
            ]);

            if ($foodAdded === 0 && $waterAdded === 0) {
                return;
            }

            $inventory->food_count += $foodAdded;
            $inventory->water_count += $waterAdded;
            $inventory->save();
        });
    }
}
