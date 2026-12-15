<?php

namespace App\Modules\Pets\Inventory\Actions;

use App\Models\Pet;
use App\Modules\Pets\Inventory\Models\PetInventory;
use App\Modules\Pets\Needs\Actions\InitializePetNeeds;
use App\Modules\Pets\Needs\Services\PetNeedCalculator;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class ConsumePetItem
{
    private const RECOVERY_POINTS = 20;

    public function __construct(
        private readonly InitializePetInventory $initializePetInventory,
        private readonly InitializePetNeeds $initializePetNeeds,
        private readonly PetNeedCalculator $petNeedCalculator,
    ) {}

    public function consumeFood(Pet $pet): void
    {
        $this->consume($pet, 'food_count', 'hunger', 'Não há alimento no inventário.');
    }

    public function consumeWater(Pet $pet): void
    {
        $this->consume($pet, 'water_count', 'thirst', 'Não há água no inventário.');
    }

    private function consume(Pet $pet, string $inventoryColumn, string $needKey, string $emptyMessage): void
    {
        DB::transaction(function () use ($pet, $inventoryColumn, $needKey, $emptyMessage): void {
            $pet = Pet::withTrashed()
                ->whereKey($pet->getKey())
                ->lockForUpdate()
                ->firstOrFail();
            abort_if($pet->trashed(), 403, 'Pets arquivados não podem consumir itens.');

            $inventory = $this->initializePetInventory->execute($pet);
            $inventory = PetInventory::query()->lockForUpdate()->findOrFail($inventory->getKey());
            abort_if($inventory->{$inventoryColumn} < 1, 409, $emptyMessage);

            $this->initializePetNeeds->execute($pet);

            $restoredAt = CarbonImmutable::now((string) config('app.timezone'));
            $needState = $pet->needStates()
                ->where('need_key', $needKey)
                ->lockForUpdate()
                ->firstOrFail();
            $currentValue = $this->petNeedCalculator->currentValue($needState, $restoredAt);

            $inventory->{$inventoryColumn}--;
            $inventory->save();

            $needState->value = min(100.0, $currentValue + self::RECOVERY_POINTS);
            $needState->anchored_at = $restoredAt;
            $needState->save();
        });
    }
}
