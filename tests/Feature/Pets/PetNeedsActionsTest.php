<?php

use App\Models\Pet;
use App\Models\User;
use App\Modules\Pets\Actions\ArchivePet;
use App\Modules\Pets\Actions\CreatePet;
use App\Modules\Pets\Inventory\Actions\ConsumePetItem;
use App\Modules\Pets\Needs\Actions\InitializePetNeeds;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

function createPetForNeedActions(User $user): Pet
{
    $pet = $user->pets()->create([
        'name' => 'Mimi',
        'species' => 'cat',
    ]);

    $pet->inventory()->create([
        'food_count' => 0,
        'water_count' => 0,
    ]);

    return $pet;
}

function setPetNeedValue(Pet $pet, string $needKey, string $value, CarbonImmutable $anchoredAt): void
{
    $pet->needStates()->where('need_key', $needKey)->update([
        'value' => $value,
        'anchored_at' => $anchoredAt,
    ]);
}

afterEach(function (): void {
    CarbonImmutable::setTestNow();
});

it('feeds an owned pet, applying hunger decay and flashing success', function () {
    $restoredAt = CarbonImmutable::parse('2026-12-14 12:00:00', 'America/Sao_Paulo');
    CarbonImmutable::setTestNow($restoredAt);
    $user = User::factory()->create();
    $pet = createPetForNeedActions($user);
    app(InitializePetNeeds::class)->execute($pet);
    $pet->inventory()->update(['food_count' => 1]);
    setPetNeedValue($pet, 'hunger', '80.00', $restoredAt->subHours(6));

    $this->actingAs($user)
        ->post(route('pets.feed', $pet))
        ->assertRedirect(route('pets.show', $pet))
        ->assertSessionHas('status', 'Alimento consumido. Fome recuperada em até 20 pontos.');

    $hunger = $pet->needStates()->where('need_key', 'hunger')->firstOrFail();
    $inventory = $pet->inventory()->firstOrFail();

    expect($hunger->value)->toBe('75.00')
        ->and($hunger->anchored_at->equalTo($restoredAt))->toBeTrue()
        ->and($inventory->food_count)->toBe(0);
});

it('gives water to an owned pet and restores thirst', function () {
    $restoredAt = CarbonImmutable::parse('2026-12-14 12:00:00', 'America/Sao_Paulo');
    CarbonImmutable::setTestNow($restoredAt);
    $user = User::factory()->create();
    $pet = createPetForNeedActions($user);
    app(InitializePetNeeds::class)->execute($pet);
    $pet->inventory()->update(['water_count' => 1]);
    setPetNeedValue($pet, 'thirst', '40.00', $restoredAt);

    $this->actingAs($user)
        ->post(route('pets.water', $pet))
        ->assertRedirect(route('pets.show', $pet))
        ->assertSessionHas('status', 'Água consumida. Sede recuperada em até 20 pontos.');

    $thirst = $pet->needStates()->where('need_key', 'thirst')->firstOrFail();
    $inventory = $pet->inventory()->firstOrFail();

    expect($thirst->value)->toBe('60.00')
        ->and($thirst->anchored_at->equalTo($restoredAt))->toBeTrue()
        ->and($inventory->water_count)->toBe(0);
});

it('limits feeding and watering recovery to one hundred', function (string $route, string $needKey) {
    $restoredAt = CarbonImmutable::parse('2026-12-14 12:00:00', 'America/Sao_Paulo');
    CarbonImmutable::setTestNow($restoredAt);
    $user = User::factory()->create();
    $pet = createPetForNeedActions($user);
    app(InitializePetNeeds::class)->execute($pet);
    $pet->inventory()->update([$needKey === 'hunger' ? 'food_count' : 'water_count' => 1]);
    setPetNeedValue($pet, $needKey, '95.00', $restoredAt);

    $this->actingAs($user)->post(route($route, $pet))->assertRedirect();

    expect($pet->needStates()->where('need_key', $needKey)->value('value'))
        ->toBe('100.00');
    expect($pet->inventory()->value($needKey === 'hunger' ? 'food_count' : 'water_count'))
        ->toBe(0);
})->with([
    ['pets.feed', 'hunger'],
    ['pets.water', 'thirst'],
]);

it('rejects care actions from unauthenticated and non-owning users', function () {
    $owner = User::factory()->create();
    $pet = createPetForNeedActions($owner);

    $this->post(route('pets.feed', $pet))->assertRedirect(route('login'));

    $this->actingAs(User::factory()->create())
        ->post(route('pets.water', $pet))
        ->assertNotFound();
});

it('rejects feeding and watering archived pets without changing frozen needs', function (string $route) {
    $user = User::factory()->create();
    $pet = createPetForNeedActions($user);
    app(InitializePetNeeds::class)->execute($pet);
    $pet->inventory()->update(['food_count' => 1, 'water_count' => 1]);
    app(ArchivePet::class)->execute($pet);
    $inventoryBeforeActions = $pet->inventory()->firstOrFail()->toArray();
    $statesBeforeActions = $pet->needStates()
        ->orderBy('need_key')
        ->get(['need_key', 'value', 'anchored_at', 'is_frozen'])
        ->toArray();

    $this->actingAs($user)->post(route($route, $pet))->assertForbidden();

    expect($pet->needStates()
        ->orderBy('need_key')
        ->get(['need_key', 'value', 'anchored_at', 'is_frozen'])
        ->toArray())->toBe($statesBeforeActions)
        ->and($pet->inventory()->firstOrFail()->toArray())->toBe($inventoryBeforeActions);
})->with([
    ['pets.feed'],
    ['pets.water'],
]);

it('rejects item consumption when the inventory is empty', function () {
    $user = User::factory()->create();
    $pet = createPetForNeedActions($user);
    app(InitializePetNeeds::class)->execute($pet);
    setPetNeedValue($pet, 'hunger', '42.00', CarbonImmutable::now((string) config('app.timezone')));

    $this->actingAs($user)
        ->post(route('pets.feed', $pet))
        ->assertConflict();

    expect($pet->inventory()->value('food_count'))->toBe(0)
        ->and($pet->needStates()->where('need_key', 'hunger')->value('value'))->toBe('42.00');
});

it('rolls back item consumption when need recovery fails', function () {
    $user = User::factory()->create();
    $pet = createPetForNeedActions($user);
    app(InitializePetNeeds::class)->execute($pet);
    $pet->inventory()->update(['food_count' => 1]);
    $anchor = CarbonImmutable::now((string) config('app.timezone'));
    setPetNeedValue($pet, 'hunger', '42.00', $anchor);

    DB::unprepared(<<<'SQL'
        CREATE TRIGGER reject_hunger_recovery
        BEFORE UPDATE ON pet_need_states
        WHEN OLD.need_key = 'hunger'
        BEGIN
            SELECT RAISE(ABORT, 'Need recovery failed.');
        END
        SQL);

    try {
        expect(fn () => app(ConsumePetItem::class)->consumeFood($pet))
            ->toThrow(QueryException::class);
    } finally {
        DB::unprepared('DROP TRIGGER IF EXISTS reject_hunger_recovery');
    }

    expect($pet->inventory()->value('food_count'))->toBe(1)
        ->and($pet->needStates()->where('need_key', 'hunger')->value('value'))->toBe('42.00')
        ->and($pet->needStates()->where('need_key', 'hunger')->value('anchored_at'))->toEqual($anchor->toDateTimeString());
});

it('initializes inventory for a pet created through the pet action', function () {
    $pet = app(CreatePet::class)->execute(
        User::factory()->create(),
        ['name' => 'Nina', 'species' => 'cat'],
    );

    expect($pet->inventory()->firstOrFail()->food_count)->toBe(0)
        ->and($pet->inventory()->firstOrFail()->water_count)->toBe(0);
});

it('enforces inventory capacity in the database', function () {
    $pet = createPetForNeedActions(User::factory()->create());

    expect(fn () => $pet->inventory()->update(['food_count' => 4]))
        ->toThrow(QueryException::class);
});
