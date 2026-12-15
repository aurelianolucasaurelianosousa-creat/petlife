<?php

namespace App\Modules\Pets\Inventory\Models;

use App\Models\Task;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TaskRewardGrant extends Model
{
    protected $fillable = [
        'task_id',
        'food_added',
        'water_added',
    ];

    protected function casts(): array
    {
        return [
            'food_added' => 'integer',
            'water_added' => 'integer',
        ];
    }

    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }
}
