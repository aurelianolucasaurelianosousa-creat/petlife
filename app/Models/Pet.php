<?php

namespace App\Models;

use App\Modules\Pets\Inventory\Models\PetInventory;
use App\Modules\Pets\Needs\Models\PetNeedState;
use App\Modules\Progress\PetDevelopment\Models\PetDevelopmentRecord;
use App\Modules\Progress\PetDevelopment\Models\PetMilestone;
use Database\Factories\PetFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class Pet extends Model
{
    /** @use HasFactory<PetFactory> */
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'name',
        'species',
        'breed',
        'birth_date',
        'sex',
        'weight',
        'photo_path',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'birth_date' => 'date',
            'weight' => 'decimal:2',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function tasks(): HasMany
    {
        return $this->hasMany(Task::class);
    }

    public function taskSeries(): HasMany
    {
        return $this->hasMany(TaskSeries::class);
    }

    public function milestones(): HasMany
    {
        return $this->hasMany(PetMilestone::class);
    }

    public function developmentRecords(): HasMany
    {
        return $this->hasMany(PetDevelopmentRecord::class);
    }

    public function needStates(): HasMany
    {
        return $this->hasMany(PetNeedState::class);
    }

    public function inventory(): HasOne
    {
        return $this->hasOne(PetInventory::class);
    }
}
