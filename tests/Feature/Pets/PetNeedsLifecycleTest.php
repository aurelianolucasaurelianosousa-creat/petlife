<?php

use App\Models\Pet;
use App\Models\User;
use App\Modules\Pets\Actions\ArchivePet;
use App\Modules\Pets\Actions\CreatePet;
use App\Modules\Pets\Actions\RestorePet;
use App\Modules\Pets\Needs\Actions\InitializePetNeeds;
use App\Modules\Pets\Needs\Services\PetNeedCalculator;
use App\Modules\Pets\Needs\Services\PetNeedsReader;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

afterEach(function (): void {
    CarbonImmutable::setTestNow();
});

function createPetForNeedsLifecycle(User $owner): Pet
{
    return $owner->pets()->create([
        'name' => 'Mimi',
        'species' => 'cat',
    ]);
}

it('creates all needs at one hundred with the pet in the same transaction', function () {
    $createdAt = CarbonImmutable::parse('2026-12-12 08:00:00', 'America/Sao_Paulo');
    CarbonImmutable::setTestNow($createdAt);
    $owner = User::factory()->create();

    $pet = app(CreatePet::class)->execute($owner, [
        'name' => 'Mimi',
        'species' => 'cat',
    ]);

    $states = $pet->needStates()->get()->keyBy('need_key');

    expect($states)->toHaveCount(3);

    foreach (['hunger', 'thirst', 'happiness'] as $needKey) {
        expect($states->get($needKey)->value)->toBe('100.00')
            ->and($states->get($needKey)->anchored_at->equalTo($createdAt))->toBeTrue()
            ->and($states->get($needKey)->is_frozen)->toBeFalse();
    }

    expect($pet->inventory()->firstOrFail()->food_count)->toBe(0)
        ->and($pet->inventory()->firstOrFail()->water_count)->toBe(0);
});

it('rolls back pet creation if need initialization fails', function () {
    $owner = User::factory()->create();
    $initializer = Mockery::mock(InitializePetNeeds::class);
    $initializer->shouldReceive('execute')
        ->once()
        ->andThrow(new RuntimeException('Need initialization failed.'));
    $this->app->instance(InitializePetNeeds::class, $initializer);

    expect(fn () => app(CreatePet::class)->execute($owner, [
        'name' => 'Mimi',
        'species' => 'cat',
    ]))->toThrow(RuntimeException::class, 'Need initialization failed.');

    $this->assertDatabaseMissing('pets', [
        'user_id' => $owner->id,
        'name' => 'Mimi',
    ]);
});

it('initializes an existing pet from the initialization time, not its creation time', function () {
    $owner = User::factory()->create();
    $pet = createPetForNeedsLifecycle($owner);
    $pet->forceFill([
        'created_at' => CarbonImmutable::parse('2020-01-01 00:00:00', 'America/Sao_Paulo'),
    ])->save();
    $initializedAt = CarbonImmutable::parse('2026-12-12 09:00:00', 'America/Sao_Paulo');
    CarbonImmutable::setTestNow($initializedAt);

    app(InitializePetNeeds::class)->execute($pet);

    $states = $pet->needStates()->get();

    expect($states)->toHaveCount(3);

    foreach ($states as $state) {
        expect($state->value)->toBe('100.00')
            ->and($state->anchored_at->equalTo($initializedAt))->toBeTrue();
    }
});

it('initializes repeatedly without duplicating or overwriting existing state', function () {
    $owner = User::factory()->create();
    $pet = createPetForNeedsLifecycle($owner);
    $initializedAt = CarbonImmutable::parse('2026-12-12 09:00:00', 'America/Sao_Paulo');
    CarbonImmutable::setTestNow($initializedAt);
    $initializer = app(InitializePetNeeds::class);
    $initializer->execute($pet);

    $originalAnchor = $initializedAt->subHours(4);
    $pet->needStates()->where('need_key', 'hunger')->update([
        'value' => '42.50',
        'anchored_at' => $originalAnchor,
    ]);

    CarbonImmutable::setTestNow($initializedAt->addDays(2));
    $initializer->execute($pet);

    $hunger = $pet->needStates()->where('need_key', 'hunger')->firstOrFail();

    expect($pet->needStates()->count())->toBe(3)
        ->and($hunger->value)->toBe('42.50')
        ->and($hunger->anchored_at->equalTo($originalAnchor))->toBeTrue();
});

it('initializes legacy needs idempotently when current values are read', function () {
    $owner = User::factory()->create();
    $pet = createPetForNeedsLifecycle($owner);
    $firstReadAt = CarbonImmutable::parse('2026-12-12 09:00:00', 'America/Sao_Paulo');
    CarbonImmutable::setTestNow($firstReadAt);
    $reader = app(PetNeedsReader::class);

    expect($reader->currentValuesFor($pet))->toBe([
        'happiness' => 100.0,
        'hunger' => 100.0,
        'thirst' => 100.0,
    ])->and($pet->needStates()->count())->toBe(3);

    $originalAnchor = $pet->needStates()->value('anchored_at');
    CarbonImmutable::setTestNow($firstReadAt->addHours(6));

    expect($reader->currentValuesFor($pet))->toBe([
        'happiness' => 87.5,
        'hunger' => 75.0,
        'thirst' => 62.5,
    ])->and($pet->needStates()->count())->toBe(3)
        ->and($pet->needStates()->value('anchored_at')->equalTo($originalAnchor))->toBeTrue();
});

it('loads archived pets and freezes newly initialized legacy states', function () {
    $owner = User::factory()->create();
    $pet = createPetForNeedsLifecycle($owner);
    $archivedAt = CarbonImmutable::parse('2026-12-12 09:00:00', 'America/Sao_Paulo');
    CarbonImmutable::setTestNow($archivedAt);
    $pet->delete();

    $reader = app(PetNeedsReader::class);
    expect($reader->currentValuesFor($pet))->toBe([
        'happiness' => 100.0,
        'hunger' => 100.0,
        'thirst' => 100.0,
    ]);

    $state = $pet->needStates()->firstOrFail();
    expect($state->is_frozen)->toBeTrue()
        ->and($state->pet->trashed())->toBeTrue();

    CarbonImmutable::setTestNow($archivedAt->addDays(2));
    expect($reader->currentValuesFor($pet))->toBe([
        'happiness' => 100.0,
        'hunger' => 100.0,
        'thirst' => 100.0,
    ])->and($pet->needStates()->count())->toBe(3);
});

it('reconciles existing unfrozen states at the archive time and remains idempotent', function () {
    $owner = User::factory()->create();
    $pet = createPetForNeedsLifecycle($owner);
    $initializedAt = CarbonImmutable::parse('2026-12-12 08:00:00', 'America/Sao_Paulo');
    CarbonImmutable::setTestNow($initializedAt);
    app(InitializePetNeeds::class)->execute($pet);

    $archivedAt = $initializedAt->addHours(12);
    $pet->needStates()->where('need_key', 'hunger')->update([
        'value' => '80.00',
        'anchored_at' => $archivedAt->subHours(6),
    ]);
    CarbonImmutable::setTestNow($archivedAt);
    $pet->delete();

    $reader = app(PetNeedsReader::class);
    $expectedValues = [
        'happiness' => 75.0,
        'hunger' => 55.0,
        'thirst' => 25.0,
    ];

    expect($reader->currentValuesFor($pet))->toBe($expectedValues);

    $states = $pet->needStates()->get()->keyBy('need_key');
    foreach ($states as $state) {
        expect($state->is_frozen)->toBeTrue()
            ->and($state->anchored_at->equalTo($archivedAt))->toBeTrue()
            ->and((float) $state->value)->toBe($expectedValues[$state->need_key]);
    }

    CarbonImmutable::setTestNow($archivedAt->addDays(2));
    expect($reader->currentValuesFor($pet))->toBe($expectedValues)
        ->and($pet->needStates()->count())->toBe(3);
});

it('rejects invalid need keys and values when saving a state', function () {
    $owner = User::factory()->create();
    $pet = createPetForNeedsLifecycle($owner);
    $anchoredAt = CarbonImmutable::parse('2026-12-12 09:00:00', 'America/Sao_Paulo');

    expect(fn () => $pet->needStates()->create([
        'need_key' => 'energy',
        'value' => '50.00',
        'anchored_at' => $anchoredAt,
    ]))->toThrow(InvalidArgumentException::class, 'Unknown pet need [energy].');

    expect(fn () => $pet->needStates()->create([
        'need_key' => 'hunger',
        'value' => '100.001',
        'anchored_at' => $anchoredAt,
    ]))->toThrow(InvalidArgumentException::class, 'Pet need values must be between 0 and 100.');
});

it('enforces the value range when writes bypass the Eloquent model', function () {
    $owner = User::factory()->create();
    $pet = createPetForNeedsLifecycle($owner);
    $anchoredAt = CarbonImmutable::parse('2026-12-12 09:00:00', 'America/Sao_Paulo');

    DB::table('pet_need_states')->insert([
        [
            'pet_id' => $pet->id,
            'need_key' => 'hunger',
            'value' => '0.00',
            'anchored_at' => $anchoredAt,
        ],
        [
            'pet_id' => $pet->id,
            'need_key' => 'thirst',
            'value' => '100.00',
            'anchored_at' => $anchoredAt,
        ],
    ]);

    expect(fn () => DB::table('pet_need_states')->insert([
        'pet_id' => $pet->id,
        'need_key' => 'happiness',
        'value' => '100.01',
        'anchored_at' => $anchoredAt,
    ]))->toThrow(QueryException::class);

    expect(fn () => DB::table('pet_need_states')->insert([
        'pet_id' => $pet->id,
        'need_key' => 'happiness',
        'value' => '-0.01',
        'anchored_at' => $anchoredAt,
    ]))->toThrow(QueryException::class);
});

it('freezes calculated values when archiving a pet', function () {
    $owner = User::factory()->create();
    $pet = createPetForNeedsLifecycle($owner);
    $anchoredAt = CarbonImmutable::parse('2026-12-12 08:00:00', 'America/Sao_Paulo');
    CarbonImmutable::setTestNow($anchoredAt);
    app(InitializePetNeeds::class)->execute($pet);

    $archivedAt = $anchoredAt->addHours(12);
    CarbonImmutable::setTestNow($archivedAt);
    app(ArchivePet::class)->execute($pet);

    $states = $pet->needStates()->get()->keyBy('need_key');
    $calculator = app(PetNeedCalculator::class);

    expect($pet->fresh()->trashed())->toBeTrue()
        ->and($states->get('hunger')->value)->toBe('50.00')
        ->and($states->get('thirst')->value)->toBe('25.00')
        ->and($states->get('happiness')->value)->toBe('75.00');

    foreach ($states as $state) {
        expect($state->is_frozen)->toBeTrue()
            ->and($state->anchored_at->equalTo($archivedAt))->toBeTrue()
            ->and($calculator->currentValue($state, $archivedAt->addDays(2)))
            ->toBe((float) $state->value);
    }
});

it('restores a pet without changing frozen values and reanchors them at restoration', function () {
    $owner = User::factory()->create();
    $pet = createPetForNeedsLifecycle($owner);
    $anchoredAt = CarbonImmutable::parse('2026-12-12 08:00:00', 'America/Sao_Paulo');
    CarbonImmutable::setTestNow($anchoredAt);
    app(InitializePetNeeds::class)->execute($pet);

    $archivedAt = $anchoredAt->addHours(12);
    CarbonImmutable::setTestNow($archivedAt);
    app(ArchivePet::class)->execute($pet);
    $valuesBeforeRestore = $pet->needStates()
        ->get()
        ->keyBy('need_key')
        ->map(fn ($state): string => $state->value)
        ->all();

    $restoredAt = $archivedAt->addDays(3);
    CarbonImmutable::setTestNow($restoredAt);
    app(RestorePet::class)->execute($pet);

    $states = $pet->needStates()->get()->keyBy('need_key');

    expect($pet->fresh()->trashed())->toBeFalse();

    foreach ($states as $state) {
        expect($state->value)->toBe($valuesBeforeRestore[$state->need_key])
            ->and($state->is_frozen)->toBeFalse()
            ->and($state->anchored_at->equalTo($restoredAt))->toBeTrue();
    }

    expect(app(PetNeedCalculator::class)->calculate(
        'hunger',
        $states->get('hunger')->value,
        $restoredAt,
        $restoredAt->addHours(6),
    ))->toBe(25.0);
});
