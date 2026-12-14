<?php

namespace App\Modules\Pets\Needs\Actions;

use App\Models\Pet;
use App\Modules\Pets\Needs\Services\PetNeedCalculator;
use Carbon\CarbonImmutable;

class RewardPetHappiness
{
    public function __construct(
        private readonly InitializePetNeeds $initializePetNeeds,
        private readonly PetNeedCalculator $petNeedCalculator,
    ) {}

    public function execute(Pet $pet, CarbonImmutable $rewardedAt): void
    {
        $this->initializePetNeeds->execute($pet);

        $happiness = $pet->needStates()
            ->where('need_key', 'happiness')
            ->lockForUpdate()
            ->firstOrFail();
        $currentValue = $this->petNeedCalculator->currentValue($happiness, $rewardedAt);

        $happiness->value = min(100.0, $currentValue + 5.0);
        $happiness->anchored_at = $rewardedAt;
        $happiness->save();
    }
}
