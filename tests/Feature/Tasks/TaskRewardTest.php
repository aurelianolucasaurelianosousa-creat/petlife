<?php

use App\Models\Pet;
use App\Models\Task;
use App\Models\User;
use App\Modules\Pets\Actions\ArchivePet;
use App\Modules\Pets\Inventory\Actions\GrantTaskRewards;
use App\Modules\Pets\Inventory\Actions\InitializePetInventory;
use App\Modules\Pets\Inventory\Models\TaskRewardGrant;
use App\Modules\Pets\Needs\Actions\InitializePetNeeds;
use App\Modules\Tasks\Actions\ResolveTask;
use App\Modules\Tasks\Enums\TaskStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

function createPetForTaskRewards(User $user): Pet
{
    return $user->pets()->create([
        'name' => 'Tico',
        'species' => 'dog',
    ]);
}

function createTaskForRewards(User $user, Pet $pet): Task
{
    return $user->tasks()->create([
        'pet_id' => $pet->getKey(),
        'title' => 'Passear',
        'scheduled_date' => now()->toDateString(),
    ]);
}

function setNeedForTaskRewards(Pet $pet, string $needKey, string $value, CarbonImmutable $anchoredAt): void
{
    $pet->needStates()->where('need_key', $needKey)->update([
        'value' => $value,
        'anchored_at' => $anchoredAt,
    ]);
}

afterEach(function (): void {
    CarbonImmutable::setTestNow();
});

it('grants one food and one water on first completion and preserves happiness reward', function () {
    $completedAt = CarbonImmutable::parse('2026-12-14 12:00:00', 'America/Sao_Paulo');
    CarbonImmutable::setTestNow($completedAt);
    $user = User::factory()->create();
    $pet = createPetForTaskRewards($user);
    app(InitializePetNeeds::class)->execute($pet);
    setNeedForTaskRewards($pet, 'happiness', '80.00', $completedAt);
    $task = createTaskForRewards($user, $pet);

    $this->actingAs($user)
        ->patch(route('tasks.complete', $task))
        ->assertRedirect(route('tasks.index'));

    $inventory = $pet->inventory()->firstOrFail();
    $happiness = $pet->needStates()->where('need_key', 'happiness')->firstOrFail();
    $grant = TaskRewardGrant::query()->where('task_id', $task->getKey())->sole();

    expect($task->fresh()->status)->toBe(TaskStatus::Completed)
        ->and($inventory->food_count)->toBe(1)
        ->and($inventory->water_count)->toBe(1)
        ->and($grant->food_added)->toBe(1)
        ->and($grant->water_added)->toBe(1)
        ->and($happiness->value)->toBe('85.00')
        ->and($happiness->anchored_at->equalTo($completedAt))->toBeTrue();
});

it('discards item overflow permanently when the stock is full', function (
    int $foodCount,
    int $waterCount,
    int $foodAdded,
    int $waterAdded,
) {
    $user = User::factory()->create();
    $pet = createPetForTaskRewards($user);
    app(InitializePetInventory::class)->execute($pet);
    $pet->inventory()->update([
        'food_count' => $foodCount,
        'water_count' => $waterCount,
    ]);
    $task = createTaskForRewards($user, $pet);

    $this->actingAs($user)
        ->patch(route('tasks.complete', $task))
        ->assertRedirect(route('tasks.index'));

    $inventory = $pet->inventory()->firstOrFail();
    $grant = TaskRewardGrant::query()->where('task_id', $task->getKey())->sole();

    expect($inventory->food_count)->toBe(3)
        ->and($inventory->water_count)->toBe(3)
        ->and($grant->food_added)->toBe($foodAdded)
        ->and($grant->water_added)->toBe($waterAdded);
})->with([
    [2, 2, 1, 1],
    [3, 2, 0, 1],
    [3, 3, 0, 0],
]);

it('does not duplicate a task reward and enforces task id uniqueness', function () {
    $user = User::factory()->create();
    $pet = createPetForTaskRewards($user);
    app(InitializePetInventory::class)->execute($pet);
    $task = createTaskForRewards($user, $pet);
    $this->actingAs($user)
        ->patch(route('tasks.complete', $task))
        ->assertRedirect(route('tasks.index'));

    app(GrantTaskRewards::class)->execute($task->fresh());

    expect($pet->inventory()->value('food_count'))->toBe(1)
        ->and($pet->inventory()->value('water_count'))->toBe(1)
        ->and(TaskRewardGrant::query()->where('task_id', $task->getKey())->count())->toBe(1);

    expect(fn () => DB::table('task_reward_grants')->insert([
        'task_id' => $task->getKey(),
        'food_added' => 1,
        'water_added' => 1,
        'created_at' => now(),
        'updated_at' => now(),
    ]))->toThrow(QueryException::class);
});

it('initializes inventory idempotently and rejects duplicate pet inventory rows', function () {
    $pet = createPetForTaskRewards(User::factory()->create());
    $initializer = app(InitializePetInventory::class);

    $firstInventory = $initializer->execute($pet);
    $firstInventory->update([
        'food_count' => 2,
        'water_count' => 1,
    ]);
    $secondInventory = $initializer->execute($pet);

    expect($secondInventory->getKey())->toBe($firstInventory->getKey())
        ->and($secondInventory->food_count)->toBe(2)
        ->and($secondInventory->water_count)->toBe(1)
        ->and($pet->inventory()->count())->toBe(1);

    expect(fn () => DB::table('pet_inventories')->insert([
        'pet_id' => $pet->getKey(),
        'food_count' => 0,
        'water_count' => 0,
        'created_at' => now(),
        'updated_at' => now(),
    ]))->toThrow(QueryException::class);
});

it('backfills missing inventories without changing existing stock and protects rollback data', function () {
    $user = User::factory()->create();
    $existingInventoryPet = createPetForTaskRewards($user);
    $missingInventoryPet = createPetForTaskRewards($user);
    $existingInventoryPet->inventory()->create([
        'food_count' => 2,
        'water_count' => 1,
    ]);

    $migration = require database_path(
        'migrations/2026_12_14_190500_create_pet_inventories_and_task_reward_grants_tables.php',
    );
    $migration->up();

    expect($existingInventoryPet->inventory()->firstOrFail()->food_count)->toBe(2)
        ->and($existingInventoryPet->inventory()->firstOrFail()->water_count)->toBe(1)
        ->and($missingInventoryPet->inventory()->firstOrFail()->food_count)->toBe(0)
        ->and($missingInventoryPet->inventory()->firstOrFail()->water_count)->toBe(0);

    expect(fn () => $migration->down())
        ->toThrow(RuntimeException::class, 'contains data')
        ->and($existingInventoryPet->inventory()->count())->toBe(1)
        ->and($existingInventoryPet->inventory()->value('food_count'))->toBe(2);
});

it('surfaces inventory backfill insert failures and can retry without losing existing stock', function () {
    $pet = createPetForTaskRewards(User::factory()->create());
    $migration = require database_path(
        'migrations/2026_12_14_190500_create_pet_inventories_and_task_reward_grants_tables.php',
    );

    DB::unprepared(<<<'SQL'
        CREATE TRIGGER reject_pet_inventory_backfill
        BEFORE INSERT ON pet_inventories
        BEGIN
            SELECT RAISE(ABORT, 'Inventory backfill failed.');
        END
        SQL);

    try {
        expect(fn () => $migration->up())->toThrow(QueryException::class);
    } finally {
        DB::unprepared('DROP TRIGGER IF EXISTS reject_pet_inventory_backfill');
    }

    expect($pet->inventory()->exists())->toBeFalse();

    $migration->up();

    expect($pet->inventory()->firstOrFail()->food_count)->toBe(0)
        ->and($pet->inventory()->firstOrFail()->water_count)->toBe(0);
});

it('enforces binary task reward counts and rejects an unchecked ledger on migration resumption', function () {
    $user = User::factory()->create();
    $pet = createPetForTaskRewards($user);
    $foodTask = createTaskForRewards($user, $pet);
    $waterTask = createTaskForRewards($user, $pet);

    $baseGrant = [
        'food_added' => 0,
        'water_added' => 0,
        'created_at' => now(),
        'updated_at' => now(),
    ];

    expect(fn () => DB::table('task_reward_grants')->insert(array_merge($baseGrant, [
        'task_id' => $foodTask->getKey(),
        'food_added' => 2,
    ])))->toThrow(QueryException::class)
        ->and(fn () => DB::table('task_reward_grants')->insert(array_merge($baseGrant, [
            'task_id' => $waterTask->getKey(),
            'water_added' => 2,
        ])))->toThrow(QueryException::class);

    Schema::drop('task_reward_grants');
    Schema::create('task_reward_grants', function (Blueprint $table): void {
        $table->id();
        $table->foreignId('task_id')->unique()->constrained()->cascadeOnDelete();
        $table->unsignedTinyInteger('food_added')->default(0);
        $table->unsignedTinyInteger('water_added')->default(0);
        $table->timestamps();
    });

    DB::table('task_reward_grants')->insert(array_merge($baseGrant, [
        'task_id' => $foodTask->getKey(),
        'food_added' => 1,
        'water_added' => 1,
    ]));

    $migration = require database_path(
        'migrations/2026_12_14_190500_create_pet_inventories_and_task_reward_grants_tables.php',
    );

    expect(fn () => $migration->up())
        ->toThrow(RuntimeException::class, 'has no expected CHECK constraint')
        ->and(DB::table('task_reward_grants')->count())->toBe(1)
        ->and(DB::table('task_reward_grants')->value('food_added'))->toBe(1)
        ->and(DB::table('task_reward_grants')->value('water_added'))->toBe(1);
});

it('rewards each completed recurring occurrence independently but not canceled tasks', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-14 10:00:00', 'America/Sao_Paulo'));
    $user = User::factory()->create();
    $pet = createPetForTaskRewards($user);
    $series = $user->taskSeries()->create([
        'pet_id' => $pet->getKey(),
        'title' => 'Passear',
        'frequency' => 'weekly',
        'start_date' => '2026-12-14',
    ]);
    $first = $user->tasks()->create([
        'pet_id' => $pet->getKey(),
        'task_series_id' => $series->getKey(),
        'occurrence_number' => 1,
        'title' => $series->title,
        'scheduled_date' => '2026-12-14',
    ]);

    $this->actingAs($user)
        ->patch(route('tasks.complete', $first))
        ->assertRedirect(route('tasks.index'));
    $second = $user->tasks()->where('occurrence_number', 2)->sole();

    $this->patch(route('tasks.complete', $second))->assertRedirect(route('tasks.index'));

    $canceled = createTaskForRewards($user, $pet);
    $this->patch(route('tasks.cancel', $canceled))->assertRedirect(route('tasks.index'));

    expect(TaskRewardGrant::query()->count())->toBe(2)
        ->and($pet->inventory()->value('food_count'))->toBe(2)
        ->and($pet->inventory()->value('water_count'))->toBe(2);
});

it('records no item reward when a pending task for an archived pet is completed', function () {
    $user = User::factory()->create();
    $pet = createPetForTaskRewards($user);
    app(InitializePetInventory::class)->execute($pet);
    app(ArchivePet::class)->execute($pet);
    $task = createTaskForRewards($user, $pet);

    $this->actingAs($user)
        ->patch(route('tasks.complete', $task))
        ->assertRedirect(route('tasks.index'));

    $grant = TaskRewardGrant::query()->where('task_id', $task->getKey())->sole();

    expect($grant->food_added)->toBe(0)
        ->and($grant->water_added)->toBe(0)
        ->and($pet->inventory()->value('food_count'))->toBe(0)
        ->and($pet->inventory()->value('water_count'))->toBe(0);
});

it('rolls back task completion, happiness and inventory when item granting fails', function () {
    $user = User::factory()->create();
    $pet = createPetForTaskRewards($user);
    app(InitializePetInventory::class)->execute($pet);
    app(InitializePetNeeds::class)->execute($pet);
    setNeedForTaskRewards($pet, 'happiness', '60.00', CarbonImmutable::now((string) config('app.timezone')));
    $task = createTaskForRewards($user, $pet);

    $grant = Mockery::mock(GrantTaskRewards::class);
    $grant->shouldReceive('execute')
        ->once()
        ->andThrow(new RuntimeException('Inventory grant failed.'));
    $this->app->instance(GrantTaskRewards::class, $grant);

    expect(fn () => app(ResolveTask::class)->execute($task, TaskStatus::Completed))
        ->toThrow(RuntimeException::class, 'Inventory grant failed.');

    expect($task->fresh()->status)->toBe(TaskStatus::Pending)
        ->and($pet->inventory()->value('food_count'))->toBe(0)
        ->and($pet->inventory()->value('water_count'))->toBe(0)
        ->and($pet->needStates()->where('need_key', 'happiness')->value('value'))->toBe('60.00')
        ->and(TaskRewardGrant::query()->count())->toBe(0);
});
