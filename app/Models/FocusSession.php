<?php

namespace App\Models;

use App\Modules\Focus\Enums\FocusSessionCategory;
use App\Modules\Focus\Enums\FocusSessionDuration;
use App\Modules\Focus\Enums\FocusSessionStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FocusSession extends Model
{
    protected $fillable = [
        'task_id',
        'category',
        'status',
        'duration_minutes',
        'started_at',
        'completed_at',
        'cancelled_at',
    ];

    protected function casts(): array
    {
        return [
            'category' => FocusSessionCategory::class,
            'status' => FocusSessionStatus::class,
            'duration_minutes' => FocusSessionDuration::class,
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }
}
