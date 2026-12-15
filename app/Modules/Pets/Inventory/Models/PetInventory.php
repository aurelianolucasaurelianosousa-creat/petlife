<?php

namespace App\Modules\Pets\Inventory\Models;

use App\Models\Pet;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use InvalidArgumentException;

class PetInventory extends Model
{
    protected $fillable = [
        'food_count',
        'water_count',
    ];

    protected static function booted(): void
    {
        static::saving(function (PetInventory $inventory): void {
            foreach (['food_count', 'water_count'] as $item) {
                $count = $inventory->getAttributes()[$item] ?? null;
                $integerCount = filter_var($count, FILTER_VALIDATE_INT);

                if ($integerCount === false || $integerCount < 0 || $integerCount > 3) {
                    throw new InvalidArgumentException('Pet inventory counts must be between 0 and 3.');
                }
            }
        });
    }

    protected function casts(): array
    {
        return [
            'food_count' => 'integer',
            'water_count' => 'integer',
        ];
    }

    public function pet(): BelongsTo
    {
        return $this->belongsTo(Pet::class)->withTrashed();
    }
}
