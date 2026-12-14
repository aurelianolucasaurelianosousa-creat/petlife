<?php

namespace App\Modules\Pets\Actions;

use App\Models\Pet;
use App\Modules\Pets\Needs\Actions\InitializePetNeeds;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class RestorePet
{
    public function __construct(private InitializePetNeeds $initializePetNeeds) {}

    public function execute(Pet $pet): void
    {
        DB::transaction(function () use ($pet): void {
            $pet = Pet::withTrashed()
                ->whereKey($pet->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if (! $pet->trashed()) {
                return;
            }

            $this->initializePetNeeds->execute($pet);
            $restoredAt = CarbonImmutable::now((string) config('app.timezone'));

            foreach ($pet->needStates()->lockForUpdate()->get() as $needState) {
                $needState->anchored_at = $restoredAt;
                $needState->is_frozen = false;
                $needState->save();
            }

            $pet->restore();
        });
    }
}
