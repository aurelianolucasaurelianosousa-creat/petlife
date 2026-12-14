<?php

namespace App\Modules\Pets\Actions;

use App\Models\Pet;
use App\Modules\Pets\Events\PetArchived;
use App\Modules\Pets\Needs\Actions\InitializePetNeeds;
use App\Modules\Pets\Needs\Services\PetNeedCalculator;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

class ArchivePet
{
    public function __construct(
        private InitializePetNeeds $initializePetNeeds,
        private PetNeedCalculator $petNeedCalculator,
    ) {}

    public function execute(Pet $pet): void
    {
        DB::transaction(function () use ($pet): void {
            $pet = Pet::withTrashed()
                ->whereKey($pet->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($pet->trashed()) {
                return;
            }

            $this->initializePetNeeds->execute($pet);
            $archivedAt = CarbonImmutable::now((string) config('app.timezone'));

            foreach ($pet->needStates()->lockForUpdate()->get() as $needState) {
                $needState->value = $this->petNeedCalculator->currentValue($needState, $archivedAt);
                $needState->anchored_at = $archivedAt;
                $needState->is_frozen = true;
                $needState->save();
            }

            $pet->delete();

            Event::dispatch(new PetArchived((int) $pet->getKey()));
        });
    }
}
