<?php

use App\Modules\Pets\Needs\Models\PetNeedState;
use App\Modules\Pets\Needs\NeedDefinition;
use App\Modules\Pets\Needs\Services\PetNeedCalculator;
use Carbon\CarbonImmutable;

it('calculates the configured decay rate for each need', function () {
    $calculator = new PetNeedCalculator;
    $anchoredAt = CarbonImmutable::parse('2026-12-12 00:00:00', 'UTC');

    expect($calculator->calculate('hunger', 100, $anchoredAt, $anchoredAt->addHours(12)))->toBe(50.0)
        ->and($calculator->calculate('thirst', 100, $anchoredAt, $anchoredAt->addHours(8)))->toBe(50.0)
        ->and($calculator->calculate('happiness', 100, $anchoredAt, $anchoredAt->addHours(24)))->toBe(50.0);
});

it('reaches zero after the configured depletion duration', function () {
    $calculator = new PetNeedCalculator;
    $anchoredAt = CarbonImmutable::parse('2026-12-12 00:00:00', 'UTC');

    foreach (['hunger' => 24, 'thirst' => 16, 'happiness' => 48] as $needKey => $hours) {
        expect($calculator->calculate($needKey, 100, $anchoredAt, $anchoredAt->addHours($hours)))
            ->toBe(0.0);
    }
});

it('decays from the stored value and never increases before its anchor', function () {
    $calculator = new PetNeedCalculator;
    $anchoredAt = CarbonImmutable::parse('2026-12-12 00:00:00', 'UTC');

    expect($calculator->calculate('hunger', 80, $anchoredAt, $anchoredAt->addHours(6)))->toBe(55.0)
        ->and($calculator->calculate('hunger', 80, $anchoredAt, $anchoredAt->subHour()))->toBe(80.0);
});

it('clamps calculated values to the zero-to-one-hundred range', function () {
    $calculator = new PetNeedCalculator;
    $anchoredAt = CarbonImmutable::parse('2026-12-12 00:00:00', 'UTC');

    expect($calculator->calculate('hunger', 120, $anchoredAt, $anchoredAt))->toBe(100.0)
        ->and($calculator->calculate('hunger', -10, $anchoredAt, $anchoredAt))->toBe(0.0)
        ->and($calculator->calculate('hunger', 50, $anchoredAt, $anchoredAt->addHours(48)))->toBe(0.0);
});

it('rejects unknown need keys instead of applying an implicit rate', function () {
    expect(fn () => NeedDefinition::for('energy'))
        ->toThrow(InvalidArgumentException::class, 'Unknown pet need [energy].');
});

it('keeps frozen values unchanged regardless of elapsed time', function () {
    $calculator = new PetNeedCalculator;
    $anchoredAt = CarbonImmutable::parse('2026-12-12 00:00:00', 'UTC');
    $state = new PetNeedState;
    $state->setDateFormat('Y-m-d H:i:s');
    $state->setRawAttributes([
        'need_key' => 'hunger',
        'value' => '63.00',
        'anchored_at' => $anchoredAt->toDateTimeString(),
        'is_frozen' => true,
    ]);

    expect($calculator->currentValue($state, $anchoredAt->addDays(3)))->toBe(63.0);
});
