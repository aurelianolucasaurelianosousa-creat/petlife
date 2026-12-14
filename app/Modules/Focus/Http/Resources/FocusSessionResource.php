<?php

namespace App\Modules\Focus\Http\Resources;

use App\Models\Task;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class FocusSessionResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->getKey(),
            'task_id' => $this->task_id,
            'category' => $this->category->value,
            'status' => $this->status->value,
            'duration_minutes' => $this->duration_minutes->value,
            'started_at' => $this->started_at->toISOString(),
            'completed_at' => $this->completed_at?->toISOString(),
            'cancelled_at' => $this->cancelled_at?->toISOString(),
            'task' => $this->whenLoaded('task', function (?Task $task): ?array {
                if ($task === null) {
                    return null;
                }

                return [
                    'id' => $task->getKey(),
                    'title' => $task->title,
                ];
            }),
        ];
    }
}
