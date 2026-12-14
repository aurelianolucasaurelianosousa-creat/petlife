<?php

namespace App\Modules\Pets\Needs\Actions;

use App\Models\Pet;
use App\Modules\Pets\Needs\Models\PetNeedState;
use App\Modules\Pets\Needs\NeedDefinition;
use App\Modules\Pets\Needs\Services\PetNeedCalculator;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class InitializePetNeeds
{
    public function __construct(private PetNeedCalculator $petNeedCalculator) {}

    /**
     * SQLite serializes writes database-wide; lockForUpdate does not provide row locks.
     * SQLITE_BUSY is allowed to bubble up rather than being retried generically here.
     * A caller may retry the whole idempotent operation after rollback when its request is safe to repeat.
     */
    public function execute(Pet $pet): void
    {
        DB::transaction(function () use ($pet): void {
            $pet = Pet::withTrashed()
                ->whereKey($pet->getKey())
                ->lockForUpdate()
                ->firstOrFail();
            $archivedAt = $pet->trashed()
                ? CarbonImmutable::instance($pet->deleted_at)
                : null;
            $anchoredAt = $archivedAt ?? CarbonImmutable::now((string) config('app.timezone'));
            $states = $pet->needStates()
                ->lockForUpdate()
                ->get()
                ->keyBy('need_key');

            foreach (NeedDefinition::keys() as $needKey) {
                /** @var PetNeedState|null $state */
                $state = $states->get($needKey);

                if ($state instanceof PetNeedState) {
                    if ($archivedAt !== null && ! $state->is_frozen) {
                        $state->value = $this->petNeedCalculator->currentValue($state, $archivedAt);
                        $state->anchored_at = $archivedAt;
                        $state->is_frozen = true;
                        $state->save();
                    }

                    continue;
                }

                $state = $pet->needStates()->make([
                    'need_key' => $needKey,
                    'value' => '100.00',
                    'anchored_at' => $anchoredAt,
                ]);
                $state->is_frozen = $pet->trashed();
                $state->save();
            }
        });
    }
}
