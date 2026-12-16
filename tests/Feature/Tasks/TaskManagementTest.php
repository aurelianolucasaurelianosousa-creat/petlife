<?php

use App\Models\Pet;
use App\Models\Task;
use App\Models\TaskSeries;
use App\Models\User;
use App\Modules\Pets\Needs\Actions\InitializePetNeeds;
use App\Modules\Pets\Needs\Actions\RewardPetHappiness;
use App\Modules\Tasks\Actions\ResolveTask;
use App\Modules\Tasks\Enums\TaskStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

function createTaskFor(User $user, Pet $pet, array $overrides = []): Task
{
    return $user->tasks()->create(array_merge([
        'pet_id' => $pet->getKey(),
        'title' => 'Dar banho',
        'description' => 'Usar shampoo neutro.',
        'scheduled_date' => now()->toDateString(),
        'scheduled_time' => null,
    ], $overrides));
}

function createRecurringTaskFor(
    User $user,
    Pet $pet,
    string $frequency,
    string $startDate,
    ?string $startTime = null,
    array $overrides = [],
): Task {
    $series = $user->taskSeries()->create(array_merge([
        'pet_id' => $pet->getKey(),
        'title' => 'Dar banho',
        'description' => 'Usar shampoo neutro.',
        'frequency' => $frequency,
        'start_date' => $startDate,
        'start_time' => $startTime,
    ], $overrides));

    return $user->tasks()->create([
        'pet_id' => $pet->getKey(),
        'task_series_id' => $series->getKey(),
        'occurrence_number' => 1,
        'title' => $series->title,
        'description' => $series->description,
        'scheduled_date' => $startDate,
        'scheduled_time' => $startTime,
    ]);
}

it('requires authentication and creates a one-time task for an owned pet', function () {
    $this->get(route('tasks.index'))->assertRedirect(route('login'));

    $user = User::factory()->create();
    $pet = $user->pets()->create([
        'name' => 'Rex',
        'species' => 'dog',
    ]);
    $this->actingAs($user);

    $this->post(route('tasks.store'), [
        'pet_id' => $pet->id,
        'title' => 'Consulta veterinária',
        'description' => '',
        'scheduled_date' => now()->addDay()->toDateString(),
        'scheduled_time' => '',
        'is_recurring' => false,
        'frequency' => '',
    ])->assertRedirect();

    $task = $user->tasks()->sole();

    expect($task->pet_id)->toBe($pet->id)
        ->and($task->task_series_id)->toBeNull()
        ->and($task->status)->toBe(TaskStatus::Pending);
});

it('rejects invalid input and pets that belong to another user', function () {
    $user = User::factory()->create();
    $otherUserPet = User::factory()->create()->pets()->create([
        'name' => 'Luna',
        'species' => 'cat',
    ]);
    $this->actingAs($user);

    $this->post(route('tasks.store'), [
        'pet_id' => $otherUserPet->id,
        'title' => '',
        'scheduled_date' => 'not-a-date',
        'is_recurring' => true,
        'frequency' => '',
    ])->assertSessionHasErrors(['pet_id', 'title', 'scheduled_date', 'frequency']);

    expect($user->tasks()->count())->toBe(0);
});

it('creates the next weekly occurrence after completing the current task', function () {
    CarbonImmutable::setTestNow('2026-12-04 10:00:00');
    $user = User::factory()->create();
    $pet = $user->pets()->create([
        'name' => 'Rex',
        'species' => 'dog',
    ]);
    $this->actingAs($user);

    $this->post(route('tasks.store'), [
        'pet_id' => $pet->id,
        'title' => 'Passear',
        'description' => 'Parque da cidade.',
        'scheduled_date' => '2026-12-04',
        'scheduled_time' => '09:00',
        'is_recurring' => true,
        'frequency' => 'weekly',
    ])->assertRedirect();

    $first = $user->tasks()->sole();
    expect($first->task_series_id)->not->toBeNull();

    $this->patch(route('tasks.complete', $first))
        ->assertRedirect(route('tasks.index'));

    expect($first->fresh()->status)->toBe(TaskStatus::Completed)
        ->and($first->fresh()->completed_at)->not->toBeNull();

    $next = $user->tasks()->where('occurrence_number', 2)->sole();
    expect($next->scheduled_date->toDateString())->toBe('2026-12-11')
        ->and($next->scheduled_time)->toStartWith('09:00')
        ->and($next->title)->toBe('Passear')
        ->and($user->tasks()->count())->toBe(2);
});

it('rewards happiness after applying elapsed decay and resets its anchor', function () {
    $resolvedAt = CarbonImmutable::parse('2026-12-13 12:00:00', 'America/Sao_Paulo');
    CarbonImmutable::setTestNow($resolvedAt);

    try {
        $user = User::factory()->create();
        $pet = $user->pets()->create(['name' => 'Rex', 'species' => 'dog']);
        app(InitializePetNeeds::class)->execute($pet);

        $happiness = $pet->needStates()->where('need_key', 'happiness')->firstOrFail();
        $originalAnchor = $resolvedAt->subDay();
        $happiness->update([
            'value' => '80.00',
            'anchored_at' => $originalAnchor,
        ]);
        $task = createTaskFor($user, $pet);

        $this->actingAs($user)
            ->patch(route('tasks.complete', $task))
            ->assertRedirect(route('tasks.index'));

        $happiness->refresh();

        expect($happiness->value)->toBe('35.00')
            ->and($happiness->anchored_at->equalTo($resolvedAt))->toBeTrue()
            ->and($happiness->is_frozen)->toBeFalse()
            ->and($task->fresh()->completed_at->equalTo($resolvedAt))->toBeTrue();
    } finally {
        CarbonImmutable::setTestNow();
    }
});

it('caps task happiness rewards at one hundred', function () {
    $user = User::factory()->create();
    $pet = $user->pets()->create(['name' => 'Mimi', 'species' => 'cat']);
    app(InitializePetNeeds::class)->execute($pet);
    $pet->needStates()->where('need_key', 'happiness')->update([
        'value' => '98.00',
        'anchored_at' => CarbonImmutable::now((string) config('app.timezone')),
    ]);
    $task = createTaskFor($user, $pet);

    $this->actingAs($user)
        ->patch(route('tasks.complete', $task))
        ->assertRedirect(route('tasks.index'));

    expect($pet->needStates()->where('need_key', 'happiness')->value('value'))
        ->toBe('100.00');
});

it('does not reward a task more than once or reward a task that was already completed', function () {
    $user = User::factory()->create();
    $pet = $user->pets()->create(['name' => 'Luna', 'species' => 'cat']);
    app(InitializePetNeeds::class)->execute($pet);
    $happiness = $pet->needStates()->where('need_key', 'happiness')->firstOrFail();
    $happiness->update([
        'value' => '60.00',
        'anchored_at' => CarbonImmutable::now((string) config('app.timezone')),
    ]);
    $task = createTaskFor($user, $pet);
    $this->actingAs($user);

    $this->patch(route('tasks.complete', $task))->assertRedirect(route('tasks.index'));
    $happiness->refresh();
    $valueAfterFirstCompletion = $happiness->value;
    $anchorAfterFirstCompletion = $happiness->anchored_at;

    $this->patch(route('tasks.complete', $task))->assertForbidden();

    $happiness->refresh();
    expect($happiness->value)->toBe($valueAfterFirstCompletion)
        ->and($happiness->anchored_at->equalTo($anchorAfterFirstCompletion))->toBeTrue();

    $alreadyCompletedTask = createTaskFor($user, $pet, [
        'status' => TaskStatus::Completed,
        'completed_at' => CarbonImmutable::now((string) config('app.timezone')),
    ]);
    $this->patch(route('tasks.complete', $alreadyCompletedTask))->assertForbidden();
    $happiness->refresh();

    expect($happiness->value)->toBe($valueAfterFirstCompletion)
        ->and($happiness->anchored_at->equalTo($anchorAfterFirstCompletion))->toBeTrue();
});

it('rolls back task completion when the happiness reward fails', function () {
    $user = User::factory()->create();
    $pet = $user->pets()->create(['name' => 'Nemo', 'species' => 'fish']);
    app(InitializePetNeeds::class)->execute($pet);
    $happiness = $pet->needStates()->where('need_key', 'happiness')->firstOrFail();
    $happiness->update([
        'value' => '72.00',
        'anchored_at' => CarbonImmutable::now((string) config('app.timezone')),
    ]);
    $originalAnchor = $happiness->anchored_at;
    $task = createTaskFor($user, $pet);

    $reward = Mockery::mock(RewardPetHappiness::class);
    $reward->shouldReceive('execute')
        ->once()
        ->andThrow(new RuntimeException('Happiness reward failed.'));
    $this->app->instance(RewardPetHappiness::class, $reward);

    expect(fn () => app(ResolveTask::class)->execute($task, TaskStatus::Completed))
        ->toThrow(RuntimeException::class, 'Happiness reward failed.');

    expect($task->fresh()->status)->toBe(TaskStatus::Pending)
        ->and($task->fresh()->completed_at)->toBeNull()
        ->and($happiness->fresh()->value)->toBe('72.00')
        ->and($happiness->fresh()->anchored_at->equalTo($originalAnchor))->toBeTrue();
});

it('skips elapsed daily occurrences and uses the configured timezone', function () {
    CarbonImmutable::setTestNow('2026-12-04 10:00:00');
    expect(config('app.timezone'))->toBe('America/Sao_Paulo');

    $user = User::factory()->create();
    $pet = $user->pets()->create([
        'name' => 'Mimi',
        'species' => 'cat',
    ]);
    $task = createRecurringTaskFor($user, $pet, 'daily', '2026-12-01', '08:00:00');
    $this->actingAs($user);

    $this->patch(route('tasks.complete', $task))->assertRedirect(route('tasks.index'));

    $next = $user->tasks()->where('occurrence_number', 5)->sole();
    expect($next->scheduled_date->toDateString())->toBe('2026-12-05')
        ->and($next->scheduled_time)->toStartWith('08:00');
});

it('uses the last day of a short month for a monthly recurrence', function () {
    CarbonImmutable::setTestNow('2027-01-31 10:00:00');
    $user = User::factory()->create();
    $pet = $user->pets()->create([
        'name' => 'Nemo',
        'species' => 'fish',
    ]);
    $task = createRecurringTaskFor($user, $pet, 'monthly', '2027-01-31');
    $this->actingAs($user);

    $this->patch(route('tasks.complete', $task))->assertRedirect(route('tasks.index'));

    $next = $user->tasks()->where('occurrence_number', 2)->sole();
    expect($next->scheduled_date->toDateString())->toBe('2027-02-28');
});

it('continues a recurring series after canceling one occurrence and can end the series', function () {
    CarbonImmutable::setTestNow('2026-12-04 10:00:00');
    $user = User::factory()->create();
    $pet = $user->pets()->create([
        'name' => 'Rex',
        'species' => 'dog',
    ]);
    $task = createRecurringTaskFor($user, $pet, 'weekly', '2026-12-04');
    $this->actingAs($user);

    $this->patch(route('tasks.cancel', $task))->assertRedirect(route('tasks.index'));

    expect($task->fresh()->status)->toBe(TaskStatus::Canceled);
    $next = $user->tasks()->where('occurrence_number', 2)->sole();
    expect($next->scheduled_date->toDateString())->toBe('2026-12-11');

    $series = TaskSeries::findOrFail($task->task_series_id);
    $this->patch(route('task-series.end', $series))->assertRedirect();
    expect($series->fresh()->isActive())->toBeFalse();

    $this->patch(route('tasks.complete', $next))->assertRedirect(route('tasks.index'));
    expect($user->tasks()->count())->toBe(2);
});

it('ends pet recurring series on archive and preserves tasks across resolution and restoration', function () {
    CarbonImmutable::setTestNow('2026-12-10 10:00:00');
    $user = User::factory()->create();
    $pet = $user->pets()->create([
        'name' => 'Rex',
        'species' => 'dog',
    ]);
    $completedTask = createRecurringTaskFor($user, $pet, 'daily', '2026-12-10', '09:00:00');
    $this->actingAs($user);

    $this->patch(route('tasks.complete', $completedTask))->assertRedirect(route('tasks.index'));

    $completedSeriesId = $completedTask->task_series_id;
    $pendingTask = $user->tasks()
        ->where('task_series_id', $completedSeriesId)
        ->where('occurrence_number', 2)
        ->sole();
    $canceledTask = createRecurringTaskFor($user, $pet, 'weekly', '2026-12-10');
    $oneTimeTask = createTaskFor($user, $pet, ['title' => 'Consulta única']);
    $canceledSeriesId = $canceledTask->task_series_id;
    $originalTaskIds = $user->tasks()->orderBy('id')->pluck('id')->all();

    $this->delete(route('pets.destroy', $pet))->assertRedirect(route('pets.index'));

    expect(TaskSeries::findOrFail($completedSeriesId)->isActive())->toBeFalse()
        ->and(TaskSeries::findOrFail($canceledSeriesId)->isActive())->toBeFalse()
        ->and($user->tasks()->orderBy('id')->pluck('id')->all())->toBe($originalTaskIds);

    $this->get(route('tasks.edit', $oneTimeTask))->assertForbidden();
    $this->put(route('tasks.update', $oneTimeTask), [
        'title' => 'Tentar editar pet arquivado',
        'description' => '',
        'scheduled_date' => '2026-12-10',
        'scheduled_time' => '',
    ])->assertForbidden();

    expect($oneTimeTask->fresh()->title)->toBe('Consulta única');

    $this->patch(route('tasks.cancel', $canceledTask))->assertRedirect(route('tasks.index'));

    expect($canceledTask->fresh()->status)->toBe(TaskStatus::Canceled)
        ->and($oneTimeTask->fresh()->status)->toBe(TaskStatus::Pending)
        ->and($oneTimeTask->fresh()->task_series_id)->toBeNull()
        ->and($user->tasks()->orderBy('id')->pluck('id')->all())->toBe($originalTaskIds);

    $this->patch(route('pets.restore', $pet->getKey()))->assertRedirect(route('pets.index'));

    expect($pet->fresh()->trashed())->toBeFalse()
        ->and(TaskSeries::findOrFail($completedSeriesId)->isActive())->toBeFalse()
        ->and(TaskSeries::findOrFail($canceledSeriesId)->isActive())->toBeFalse()
        ->and($user->tasks()->orderBy('id')->pluck('id')->all())->toBe($originalTaskIds);

    $this->patch(route('tasks.complete', $pendingTask))->assertRedirect(route('tasks.index'));

    expect($pendingTask->fresh()->status)->toBe(TaskStatus::Completed)
        ->and($user->tasks()->orderBy('id')->pluck('id')->all())->toBe($originalTaskIds);
});

it('edits only the current occurrence and preserves the series template for the next one', function () {
    CarbonImmutable::setTestNow('2026-12-04 10:00:00');
    $user = User::factory()->create();
    $pet = $user->pets()->create([
        'name' => 'Luna',
        'species' => 'cat',
    ]);
    $task = createRecurringTaskFor($user, $pet, 'weekly', '2026-12-04');
    $this->actingAs($user);

    $this->put(route('tasks.update', $task), [
        'title' => 'Banho especial',
        'description' => 'Somente nesta vez.',
        'scheduled_date' => '2026-12-06',
        'scheduled_time' => '',
    ])->assertRedirect(route('tasks.show', $task));

    $this->patch(route('tasks.complete', $task))->assertRedirect(route('tasks.index'));

    $next = $user->tasks()->where('occurrence_number', 2)->sole();
    expect($next->title)->toBe('Dar banho')
        ->and($next->description)->toBe('Usar shampoo neutro.')
        ->and($next->scheduled_date->toDateString())->toBe('2026-12-11');
});

it('isolates task details, updates, completion and filters by user', function () {
    $owner = User::factory()->create();
    $ownerPet = $owner->pets()->create([
        'name' => 'Rex',
        'species' => 'dog',
    ]);
    $task = createTaskFor($owner, $ownerPet);
    $other = User::factory()->create();
    $otherPet = $other->pets()->create([
        'name' => 'Luna',
        'species' => 'cat',
    ]);
    createTaskFor($other, $otherPet);
    $this->actingAs($other);

    $this->get(route('tasks.show', $task))->assertNotFound();
    $this->put(route('tasks.update', $task), [
        'title' => 'Alteração indevida',
        'scheduled_date' => now()->toDateString(),
        'scheduled_time' => '',
    ])->assertNotFound();
    $this->patch(route('tasks.complete', $task))->assertNotFound();

    $this->get(route('tasks.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Tasks/Index')
            ->where('tasks.data.0.pet_name', 'Luna')
            ->missing('tasks.data.1'));
});

it('enforces task and series ownership relationships in the database', function () {
    $owner = User::factory()->create();
    $pet = $owner->pets()->create(['name' => 'Rex', 'species' => 'dog']);
    $anotherPet = $owner->pets()->create(['name' => 'Tico', 'species' => 'dog']);
    $otherPet = User::factory()->create()->pets()->create([
        'name' => 'Luna',
        'species' => 'cat',
    ]);

    $oneTimeTask = createTaskFor($owner, $pet);
    $seriesTask = createRecurringTaskFor($owner, $pet, 'weekly', now()->toDateString());

    expect($oneTimeTask->task_series_id)->toBeNull()
        ->and($oneTimeTask->getAttribute('task_series_user_id'))->toBeNull()
        ->and($oneTimeTask->getAttribute('task_series_pet_id'))->toBeNull()
        ->and($oneTimeTask->pet->is($pet))->toBeTrue()
        ->and($seriesTask->getAttribute('task_series_user_id'))->toBe($owner->id)
        ->and($seriesTask->getAttribute('task_series_pet_id'))->toBe($pet->id)
        ->and($seriesTask->series->pet->is($pet))->toBeTrue()
        ->and($seriesTask->series->user->is($owner))->toBeTrue();

    expect(fn () => $owner->taskSeries()->create([
        'pet_id' => $otherPet->id,
        'title' => 'Série incompatível',
        'frequency' => 'weekly',
        'start_date' => now()->toDateString(),
    ]))->toThrow(QueryException::class);

    expect(fn () => createTaskFor($owner, $otherPet))
        ->toThrow(QueryException::class);

    $anotherPetSeries = createRecurringTaskFor(
        $owner,
        $anotherPet,
        'daily',
        now()->toDateString(),
    )->series;

    expect(fn () => createTaskFor($owner, $pet, [
        'task_series_id' => $anotherPetSeries->id,
        'occurrence_number' => 2,
    ]))->toThrow(QueryException::class);

    expect(fn () => DB::table('tasks')
        ->where('id', $oneTimeTask->id)
        ->update(['task_series_id' => $anotherPetSeries->id]))
        ->toThrow(QueryException::class);

    expect(fn () => DB::table('task_series')
        ->where('id', $anotherPetSeries->id)
        ->update(['pet_id' => $pet->id]))
        ->toThrow(QueryException::class);

    $otherPetSeries = createRecurringTaskFor(
        $otherPet->user,
        $otherPet,
        'daily',
        now()->toDateString(),
    )->series;

    expect(fn () => createTaskFor($owner, $pet, [
        'task_series_id' => $otherPetSeries->id,
        'occurrence_number' => 2,
    ]))->toThrow(QueryException::class);

    expect(fn () => DB::table('tasks')
        ->where('id', $oneTimeTask->id)
        ->update([
            'task_series_user_id' => $otherPetSeries->user_id,
            'task_series_pet_id' => $otherPetSeries->pet_id,
            'task_series_id' => $otherPetSeries->id,
        ]))->toThrow(QueryException::class)
        ->and(fn () => DB::table('tasks')
            ->where('id', $oneTimeTask->id)
            ->update(['task_series_user_id' => $owner->id]))
        ->toThrow(QueryException::class);

    expect(fn () => DB::table('task_series')
        ->where('id', $seriesTask->task_series_id)
        ->delete())->toThrow(QueryException::class);

    expect($seriesTask->fresh()->task_series_id)->toBe($seriesTask->task_series_id)
        ->and($seriesTask->fresh()->getAttribute('task_series_user_id'))->toBe($owner->id)
        ->and($seriesTask->fresh()->getAttribute('task_series_pet_id'))->toBe($pet->id)
        ->and($seriesTask->fresh()->user_id)->toBe($owner->id)
        ->and($seriesTask->fresh()->pet_id)->toBe($pet->id)
        ->and($seriesTask->fresh()->status)->toBe(TaskStatus::Pending);
});

it('prevents changing ownership of a referenced series while allowing the series to end', function () {
    $owner = User::factory()->create();
    $pet = $owner->pets()->create(['name' => 'Rex', 'species' => 'dog']);
    $anotherPet = $owner->pets()->create(['name' => 'Tico', 'species' => 'dog']);
    $anotherOwner = User::factory()->create();
    $task = createRecurringTaskFor($owner, $pet, 'weekly', now()->toDateString());
    $series = $task->series;

    expect(fn () => DB::table('task_series')
        ->where('id', $series->id)
        ->update(['pet_id' => $anotherPet->id]))
        ->toThrow(QueryException::class);

    expect(fn () => DB::table('task_series')
        ->where('id', $series->id)
        ->update(['user_id' => $anotherOwner->id]))
        ->toThrow(QueryException::class);

    $series->refresh();
    expect($series->user_id)->toBe($owner->id)
        ->and($series->pet_id)->toBe($pet->id)
        ->and($series->ended_at)->toBeNull();

    DB::table('task_series')
        ->where('id', $series->id)
        ->update(['ended_at' => now()]);

    $series->refresh();
    $task->refresh();

    expect($series->ended_at)->not->toBeNull()
        ->and($task->task_series_id)->toBe($series->id)
        ->and($task->user_id)->toBe($series->user_id)
        ->and($task->pet_id)->toBe($series->pet_id);
});

it('serializes task creation against concurrent series row locks on MySQL', function () {
    $connection = DB::connection();
    if ($connection->getDriverName() !== 'mysql') {
        test()->markTestSkipped(
            "Requires MySQL 8; the configured database driver is [{$connection->getDriverName()}].",
        );
    }

    if (! extension_loaded('pcntl') || ! extension_loaded('posix')) {
        test()->markTestSkipped('Requires the pcntl and posix PHP extensions for process-level concurrency.');
    }

    $serverVersion = (string) DB::selectOne('SELECT VERSION() AS version')->version;
    if (! preg_match('/^8\./', $serverVersion)) {
        test()->markTestSkipped("Requires MySQL 8; detected server version [{$serverVersion}].");
    }

    $databaseName = $connection->getDatabaseName();
    $tableEngines = DB::table('information_schema.TABLES')
        ->where('TABLE_SCHEMA', $databaseName)
        ->whereIn('TABLE_NAME', ['pets', 'task_series', 'tasks'])
        ->pluck('ENGINE', 'TABLE_NAME');
    $unsupportedTables = collect(['pets', 'task_series', 'tasks'])
        ->filter(fn (string $table): bool => strtolower((string) $tableEngines->get($table)) !== 'innodb')
        ->values()
        ->all();

    if ($tableEngines->count() !== 3 || $unsupportedTables !== []) {
        test()->markTestSkipped(
            'Requires InnoDB for pets, task_series, and tasks; unsupported or missing tables: '
            .implode(', ', $unsupportedTables).'.',
        );
    }

    $connectionName = 'task_integrity_concurrency';
    $observerConnectionName = 'task_integrity_observer';
    config([
        "database.connections.{$connectionName}" => config('database.connections.mysql'),
        "database.connections.{$observerConnectionName}" => config('database.connections.mysql'),
    ]);
    DB::purge($connectionName);
    DB::purge($observerConnectionName);

    $userId = null;
    $firstPetId = null;
    $seriesId = null;
    $sockets = null;
    $childPid = null;
    $childStatus = 0;
    $childReaped = false;
    $writer = null;
    $transactionOpen = false;
    $childResult = null;
    $firstAttemptMessage = null;
    $lockWaitObserved = false;
    $parentConnectionId = null;
    $socketTimeoutSeconds = 15;
    $readSocketLine = static function ($socket, string $phase) use ($socketTimeoutSeconds): string {
        $deadline = microtime(true) + $socketTimeoutSeconds;
        $line = '';

        while (true) {
            $remaining = $deadline - microtime(true);
            if ($remaining <= 0) {
                throw new RuntimeException("Timed out waiting for {$phase}.");
            }

            $seconds = (int) $remaining;
            $microseconds = (int) (($remaining - $seconds) * 1_000_000);
            $readSockets = [$socket];
            $writeSockets = null;
            $exceptSockets = null;
            $ready = stream_select($readSockets, $writeSockets, $exceptSockets, $seconds, $microseconds);

            if ($ready === false) {
                throw new RuntimeException("Unable to wait for {$phase}.");
            }
            if ($ready === 0) {
                throw new RuntimeException("Timed out waiting for {$phase}.");
            }

            $character = fread($socket, 1);
            if ($character === false || $character === '') {
                throw new RuntimeException("Socket closed while waiting for {$phase}.");
            }
            if ($character === "\n") {
                return rtrim($line, "\r");
            }

            $line .= $character;
        }
    };
    $writeSocketLine = static function ($socket, string $line, string $phase) use ($socketTimeoutSeconds): void {
        $message = $line."\n";
        $deadline = microtime(true) + $socketTimeoutSeconds;
        $offset = 0;
        $messageLength = strlen($message);

        while ($offset < $messageLength) {
            $remaining = $deadline - microtime(true);
            if ($remaining <= 0) {
                throw new RuntimeException("Timed out sending {$phase}.");
            }

            $seconds = (int) $remaining;
            $microseconds = (int) (($remaining - $seconds) * 1_000_000);
            $readSockets = null;
            $writeSockets = [$socket];
            $exceptSockets = null;
            $ready = stream_select($readSockets, $writeSockets, $exceptSockets, $seconds, $microseconds);

            if ($ready === false) {
                throw new RuntimeException("Unable to wait to send {$phase}.");
            }
            if ($ready === 0) {
                throw new RuntimeException("Timed out sending {$phase}.");
            }

            $written = fwrite($socket, substr($message, $offset));
            if ($written === false || $written === 0) {
                throw new RuntimeException("Unable to send {$phase}.");
            }

            $offset += $written;
        }

        if (! fflush($socket)) {
            throw new RuntimeException("Unable to flush {$phase}.");
        }
    };

    try {
        $setup = DB::connection($connectionName);
        $timestamp = now();
        $userId = $setup->table('users')->insertGetId([
            'name' => 'Concurrency owner',
            'email' => fake()->unique()->safeEmail(),
            'password' => 'test-password-hash',
            'created_at' => $timestamp,
            'updated_at' => $timestamp,
        ]);
        $firstPetId = $setup->table('pets')->insertGetId([
            'user_id' => $userId,
            'name' => 'First pet',
            'species' => 'dog',
            'created_at' => $timestamp,
            'updated_at' => $timestamp,
        ]);
        $seriesId = $setup->table('task_series')->insertGetId([
            'user_id' => $userId,
            'pet_id' => $firstPetId,
            'title' => 'Recurring task',
            'frequency' => 'weekly',
            'start_date' => $timestamp->toDateString(),
            'created_at' => $timestamp,
            'updated_at' => $timestamp,
        ]);
        DB::disconnect($connectionName);

        $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        if ($sockets === false) {
            throw new RuntimeException('Unable to create sockets for the MySQL concurrency test.');
        }

        [$parentSocket, $childSocket] = $sockets;

        $childPid = pcntl_fork();
        if ($childPid === -1) {
            throw new RuntimeException('Unable to fork the MySQL concurrency test process.');
        }

        if ($childPid === 0) {
            fclose($parentSocket);

            try {
                $childConnection = DB::connection($connectionName);
                $childConnection->statement('SET SESSION innodb_lock_wait_timeout = 2');
                $connectionId = (int) $childConnection->selectOne('SELECT CONNECTION_ID() AS id')->id;
                $writeSocketLine($childSocket, "READY:{$connectionId}", 'child readiness');

                if ($readSocketLine($childSocket, 'GO signal') !== 'GO') {
                    throw new RuntimeException('MySQL concurrency worker did not receive its start signal.');
                }

                $insertTask = static function () use ($childConnection, $userId, $firstPetId, $seriesId, $timestamp): void {
                    $childConnection->table('tasks')->insert([
                        'user_id' => $userId,
                        'pet_id' => $firstPetId,
                        'task_series_user_id' => $userId,
                        'task_series_pet_id' => $firstPetId,
                        'task_series_id' => $seriesId,
                        'occurrence_number' => 1,
                        'title' => 'Concurrent task',
                        'scheduled_date' => $timestamp->toDateString(),
                        'created_at' => $timestamp,
                        'updated_at' => $timestamp,
                    ]);
                };

                try {
                    $insertTask();
                    $firstAttemptResult = 'INSERTED';
                } catch (QueryException $exception) {
                    $sqlState = (string) ($exception->errorInfo[0] ?? $exception->getCode());
                    $errorNumber = (int) ($exception->errorInfo[1] ?? 0);
                    $firstAttemptResult = $sqlState === 'HY000' && $errorNumber === 1205
                        ? 'LOCK_TIMEOUT:1205'
                        : "FIRST_ERROR:SQLSTATE:{$sqlState}:{$errorNumber}";
                }

                $writeSocketLine($childSocket, "ATTEMPT:{$firstAttemptResult}", 'first attempt result');

                if ($readSocketLine($childSocket, 'CONTINUE signal') !== 'CONTINUE') {
                    throw new RuntimeException('MySQL concurrency worker did not receive its continuation signal.');
                }

                if ($firstAttemptResult !== 'LOCK_TIMEOUT:1205') {
                    $childResult = "UNEXPECTED_FIRST_ATTEMPT:{$firstAttemptResult}";
                } else {
                    try {
                        $insertTask();
                        $childResult = 'INSERTED_ON_RETRY';
                    } catch (QueryException $exception) {
                        $sqlState = (string) ($exception->errorInfo[0] ?? $exception->getCode());
                        $childResult = $sqlState === '45000'
                            ? 'REJECTED:45000'
                            : "ERROR:SQLSTATE:{$sqlState}";
                    }
                }
            } catch (Throwable $exception) {
                $childResult = 'ERROR:'.get_class($exception);
            }

            $writeSocketLine($childSocket, "RESULT:{$childResult}", 'child result');

            // Avoid destructing inherited PDO connections in the forked process.
            if (! posix_kill(getmypid(), SIGKILL)) {
                exit(1);
            }
        }

        fclose($childSocket);

        $readyMessage = $readSocketLine($parentSocket, 'child readiness');
        if (! preg_match('/^READY:(\d+)$/', $readyMessage, $matches)) {
            throw new RuntimeException("MySQL concurrency worker failed to start: {$readyMessage}");
        }
        $childConnectionId = (int) $matches[1];

        $writer = DB::connection($connectionName);
        $parentConnectionId = (int) $writer->selectOne('SELECT CONNECTION_ID() AS id')->id;
        $writer->beginTransaction();
        $transactionOpen = true;
        $lockedSeries = $writer->table('task_series')
            ->where('id', $seriesId)
            ->lockForUpdate()
            ->first();
        if ($lockedSeries === null) {
            throw new RuntimeException('Unable to lock the task series for the concurrency test.');
        }

        $writeSocketLine($parentSocket, 'GO', 'GO signal');
        $firstAttemptMessage = $readSocketLine($parentSocket, 'first attempt result');
        if ($firstAttemptMessage !== 'ATTEMPT:LOCK_TIMEOUT:1205') {
            throw new RuntimeException(
                "Expected the child insert to wait for the series row lock and return error 1205; got [{$firstAttemptMessage}].",
            );
        }
        $lockWaitObserved = true;

        $writer->commit();
        $transactionOpen = false;
        $writeSocketLine($parentSocket, 'CONTINUE', 'CONTINUE signal');

        $childResultMessage = $readSocketLine($parentSocket, 'child result');
        if (! str_starts_with($childResultMessage, 'RESULT:')) {
            throw new RuntimeException("Unexpected MySQL concurrency worker response: {$childResultMessage}");
        }
        $childResult = substr($childResultMessage, strlen('RESULT:'));

        $waitResult = pcntl_waitpid($childPid, $childStatus, WNOHANG);
        if ($waitResult === 0) {
            if (! posix_kill($childPid, SIGKILL)) {
                throw new RuntimeException('Unable to terminate the MySQL concurrency worker.');
            }
            $waitResult = pcntl_waitpid($childPid, $childStatus);
        }
        if ($waitResult !== $childPid) {
            throw new RuntimeException('Unable to reap the MySQL concurrency worker.');
        }
        $childReaped = true;

        $observer = DB::connection($observerConnectionName);
        $seriesPetId = (int) $observer->table('task_series')
            ->where('id', $seriesId)
            ->value('pet_id');
        $incompatibleTaskExists = $observer->table('tasks')
            ->join('task_series', 'task_series.id', '=', 'tasks.task_series_id')
            ->where('task_series.id', $seriesId)
            ->where(function ($query): void {
                $query->whereColumn('tasks.user_id', '!=', 'task_series.user_id')
                    ->orWhereColumn('tasks.pet_id', '!=', 'task_series.pet_id');
            })
            ->exists();
        $concurrentTaskExists = $observer->table('tasks')
            ->where('user_id', $userId)
            ->where('pet_id', $firstPetId)
            ->where('task_series_id', $seriesId)
            ->where('title', 'Concurrent task')
            ->exists();

        expect($parentConnectionId)->not->toBe($childConnectionId)
            ->and($lockWaitObserved)->toBeTrue()
            ->and($childResult)->toBe('INSERTED_ON_RETRY')
            ->and($seriesPetId)->toBe((int) $firstPetId)
            ->and($incompatibleTaskExists)->toBeFalse()
            ->and($concurrentTaskExists)->toBeTrue();
    } finally {
        $cleanupError = null;

        if ($childPid !== null && $childPid > 0 && ! $childReaped) {
            try {
                $signalSent = posix_kill($childPid, SIGKILL);
                $waitResult = pcntl_waitpid($childPid, $childStatus, WNOHANG);
                if ($waitResult === 0 && $signalSent) {
                    $waitResult = pcntl_waitpid($childPid, $childStatus);
                }
                if ($waitResult !== $childPid) {
                    throw new RuntimeException('Unable to stop and reap the MySQL concurrency worker.');
                }
                $childReaped = true;
            } catch (Throwable $exception) {
                $cleanupError = $exception;
            }
        }

        if ($transactionOpen && $writer !== null) {
            try {
                $writer->rollBack();
            } catch (Throwable $exception) {
                $cleanupError ??= $exception;
            }
        }

        if (is_array($sockets)) {
            foreach ($sockets as $socket) {
                if (is_resource($socket)) {
                    fclose($socket);
                }
            }
        }

        try {
            if ($userId !== null) {
                $cleanup = DB::connection($connectionName);
                $cleanup->table('tasks')->where('user_id', $userId)->delete();
                $cleanup->table('task_series')->where('user_id', $userId)->delete();
                $cleanup->table('pets')->where('user_id', $userId)->delete();
                $cleanup->table('users')->where('id', $userId)->delete();
            }
        } catch (Throwable $exception) {
            $cleanupError ??= $exception;
        } finally {
            DB::purge($connectionName);
            DB::purge($observerConnectionName);
        }

        if ($cleanupError !== null) {
            throw $cleanupError;
        }
    }
});

it('filters tasks by pet, date and overdue status', function () {
    CarbonImmutable::setTestNow('2026-12-04 10:00:00');
    $user = User::factory()->create();
    $pet = $user->pets()->create([
        'name' => 'Mimi',
        'species' => 'cat',
    ]);
    $overdue = createTaskFor($user, $pet, [
        'scheduled_date' => '2026-12-03',
        'scheduled_time' => null,
    ]);
    createTaskFor($user, $pet, [
        'title' => 'A tarefa de hoje',
        'scheduled_date' => '2026-12-04',
        'scheduled_time' => '11:00:00',
    ]);
    $this->actingAs($user);

    $this->get(route('tasks.index', ['pet_id' => $pet->id, 'date' => '2026-12-03']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('tasks.data.0.id', $overdue->id)
            ->where('filters.date', '2026-12-03'));

    $this->get(route('tasks.index', ['status' => 'overdue']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('tasks.data.0.id', $overdue->id)
            ->where('tasks.data.0.is_overdue', true));
});
