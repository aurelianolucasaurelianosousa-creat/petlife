<?php

namespace App\Modules\Pets\Inventory\Actions;

use App\Models\Pet;
use App\Modules\Pets\Inventory\Models\PetInventory;
use Illuminate\Support\Facades\DB;

class InitializePetInventory
{
    public function execute(Pet $pet): PetInventory
    {
        return DB::transaction(function () use ($pet): PetInventory {
            $pet = Pet::withTrashed()
                ->whereKey($pet->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $inventory = $pet->inventory()->firstOrCreate([], [
                'food_count' => 0,
                'water_count' => 0,
            ]);

            return PetInventory::query()
                ->lockForUpdate()
                ->findOrFail($inventory->getKey());
        });
    }
}
