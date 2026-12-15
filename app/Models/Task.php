<?php

namespace App\Models;

use App\Modules\Pets\Inventory\Models\TaskRewardGrant;
use App\Modules\Tasks\Enums\TaskStatus;
use Database\Factories\TaskFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Task extends Model
{
    /** @use HasFactory<TaskFactory> */
    use HasFactory;

    protected static function booted(): void
    {
        static::saving(static function (Task $task): void {
            $hasSeries = $task->task_series_id !== null;

            $task->setAttribute('task_series_user_id', $hasSeries ? $task->user_id : null);
            $task->setAttribute('task_series_pet_id', $hasSeries ? $task->pet_id : null);
        });
    }

    protected $fillable = [
        'user_id',
        'pet_id',
        'task_series_id',
        'occurrence_number',
        'title',
        'description',
        'scheduled_date',
        'scheduled_time',
        'status',
        'completed_at',
        'cancelled_at',
    ];

    protected $hidden = [
        'task_series_user_id',
        'task_series_pet_id',
        'task_series_ownership_guard',
    ];

    protected function casts(): array
    {
        return [
            'scheduled_date' => 'date',
            'completed_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'status' => TaskStatus::class,
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function pet(): BelongsTo
    {
        return $this->belongsTo(Pet::class);
    }

    public function series(): BelongsTo
    {
        return $this->belongsTo(TaskSeries::class, 'task_series_id');
    }

    public function focusSessions(): HasMany
    {
        return $this->hasMany(FocusSession::class);
    }

    public function rewardGrant(): HasOne
    {
        return $this->hasOne(TaskRewardGrant::class);
    }
}
