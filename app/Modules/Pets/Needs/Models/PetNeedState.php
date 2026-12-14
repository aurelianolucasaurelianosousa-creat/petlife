<?php

namespace App\Modules\Pets\Needs\Models;

use App\Models\Pet;
use App\Modules\Pets\Needs\NeedDefinition;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use InvalidArgumentException;

class PetNeedState extends Model
{
    protected $fillable = [
        'need_key',
        'value',
        'anchored_at',
    ];

    protected static function booted(): void
    {
        static::saving(function (PetNeedState $state): void {
            NeedDefinition::for((string) $state->need_key);

            $value = $state->getAttributes()['value'] ?? null;

            if (! is_numeric($value) || ! is_finite((float) $value) || $value < 0 || $value > 100) {
                throw new InvalidArgumentException('Pet need values must be between 0 and 100.');
            }
        });
    }

    protected function casts(): array
    {
        return [
            'value' => 'decimal:2',
            'anchored_at' => 'immutable_datetime',
            'is_frozen' => 'boolean',
        ];
    }

    public function pet(): BelongsTo
    {
        return $this->belongsTo(Pet::class)->withTrashed();
    }
}
