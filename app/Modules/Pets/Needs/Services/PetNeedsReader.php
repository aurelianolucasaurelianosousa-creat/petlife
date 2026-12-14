<?php

namespace App\Modules\Pets\Needs\Services;

use App\Models\Pet;
use App\Modules\Pets\Needs\Actions\InitializePetNeeds;
use App\Modules\Pets\Needs\Models\PetNeedState;
use Carbon\CarbonImmutable;

class PetNeedsReader
{
    public function __construct(
        private InitializePetNeeds $initializePetNeeds,
        private PetNeedCalculator $petNeedCalculator,
    ) {}

    /**
     * @return array<string, float>
     */
    public function currentValuesFor(Pet $pet): array
    {
        $this->initializePetNeeds->execute($pet);
        $referenceAt = CarbonImmutable::now((string) config('app.timezone'));

        return $pet->needStates()
            ->orderBy('need_key')
            ->get()
            ->mapWithKeys(fn (PetNeedState $state): array => [
                $state->need_key => $this->petNeedCalculator->currentValue($state, $referenceAt),
            ])
            ->all();
    }
}
