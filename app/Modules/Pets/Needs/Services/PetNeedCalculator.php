<?php

namespace App\Modules\Pets\Needs\Services;

use App\Modules\Pets\Needs\Models\PetNeedState;
use App\Modules\Pets\Needs\NeedDefinition;
use Carbon\CarbonImmutable;

final class PetNeedCalculator
{
    public function currentValue(PetNeedState $state, CarbonImmutable $referenceAt): float
    {
        return $this->calculateValue(
            (string) $state->need_key,
            (string) $state->value,
            $state->anchored_at,
            $referenceAt,
            $state->is_frozen,
        );
    }

    public function calculate(
        string $needKey,
        int|float|string $storedValue,
        CarbonImmutable $anchoredAt,
        CarbonImmutable $referenceAt,
    ): float {
        return $this->calculateValue($needKey, $storedValue, $anchoredAt, $referenceAt, false);
    }

    private function calculateValue(
        string $needKey,
        int|float|string $storedValue,
        CarbonImmutable $anchoredAt,
        CarbonImmutable $referenceAt,
        bool $isFrozen,
    ): float {
        $definition = NeedDefinition::for($needKey);
        $normalizedValue = min(100.0, max(0.0, (float) $storedValue));

        if ($isFrozen) {
            return $normalizedValue;
        }

        $elapsedSeconds = max(0, $referenceAt->getTimestamp() - $anchoredAt->getTimestamp());
        $decrease = ($elapsedSeconds * 100) / ($definition->depletionHours * 60 * 60);
        $currentValue = $normalizedValue - $decrease;

        return min(100.0, max(0.0, $currentValue));
    }
}
