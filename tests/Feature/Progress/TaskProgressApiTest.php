<?php

use App\Models\Pet;
use App\Models\Task;
use App\Models\User;
use App\Modules\Tasks\Enums\TaskStatus;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Schema;

function createTaskProgressTask(User $user, Pet $pet, array $overrides = []): Task
{
    return $user->tasks()->create(array_merge([
        'pet_id' => $pet->getKey(),
        'title' => 'Cuidado diário',
        'description' => null,
        'scheduled_date' => '2026-12-04',
        'scheduled_time' => null,
        'status' => TaskStatus::Pending,
    ], $overrides));
}

function createTaskProgressPet(User $user, string $name = 'Rex'): Pet
{
    return $user->pets()->create([
        'name' => $name,
        'species' => 'dog',
    ]);
}

it('adds a nullable cancellation timestamp without replacing task data', function () {
    expect(Schema::hasColumn('tasks', 'cancelled_at'))->toBeTrue();

    $user = User::factory()->create();
    $pet = createTaskProgressPet($user);
    $task = createTaskProgressTask($user, $pet, [
        'title' => 'Registro existente',
        'status' => TaskStatus::Canceled,
        'updated_at' => '2026-12-03 12:00:00',
    ]);

    expect($task->fresh()->title)->toBe('Registro existente')
        ->and($task->fresh()->cancelled_at)->toBeNull();
});

it('records cancellation and keeps the cancellation timestamp null on completion', function () {
    CarbonImmutable::setTestNow('2026-12-04 09:32:28');
    $user = User::factory()->create();
    $pet = createTaskProgressPet($user);
    $canceled = createTaskProgressTask($user, $pet);
    $completed = createTaskProgressTask($user, $pet, [
        'title' => 'Tarefa concluída',
        'cancelled_at' => '2026-12-01 10:00:00',
    ]);

    $this->actingAs($user)
        ->patch(route('tasks.cancel', $canceled))
        ->assertRedirect(route('tasks.index'));

    $this->patch(route('tasks.complete', $completed))
        ->assertRedirect(route('tasks.index'));

    expect($canceled->fresh()->status)->toBe(TaskStatus::Canceled)
        ->and($canceled->fresh()->cancelled_at?->format('Y-m-d H:i:s'))->toBe('2026-12-04 09:32:28')
        ->and($canceled->fresh()->completed_at)->toBeNull()
        ->and($completed->fresh()->status)->toBe(TaskStatus::Completed)
        ->and($completed->fresh()->completed_at?->format('Y-m-d H:i:s'))->toBe('2026-12-04 09:32:28')
        ->and($completed->fresh()->cancelled_at)->toBeNull();

    CarbonImmutable::setTestNow();
});

it('reflects task completion, cancellation, and edits in progress metrics and history', function () {
    CarbonImmutable::setTestNow('2026-12-04 09:32:28');
    $user = User::factory()->create();
    $pet = createTaskProgressPet($user);
    $overdueTask = createTaskProgressTask($user, $pet, [
        'scheduled_date' => '2026-12-03',
        'scheduled_time' => '08:00:00',
    ]);
    $futureTask = createTaskProgressTask($user, $pet, [
        'scheduled_date' => '2026-12-05',
        'scheduled_time' => '10:00:00',
    ]);
    $taskOutsidePeriod = createTaskProgressTask($user, $pet, [
        'scheduled_date' => '2026-12-06',
    ]);
    $filters = [
        'from' => '2026-12-03',
        'to' => '2026-12-05',
    ];

    $this->actingAs($user)
        ->getJson(route('api.task-progress.index', $filters))
        ->assertOk()
        ->assertJsonPath('metrics.pending', 1)
        ->assertJsonPath('metrics.overdue', 1)
        ->assertJsonPath('metrics.canceled', 0);

    $this->patch(route('tasks.cancel', $overdueTask))->assertRedirect(route('tasks.index'));
    $this->patch(route('tasks.complete', $futureTask))->assertRedirect(route('tasks.index'));
    $this->put(route('tasks.update', $taskOutsidePeriod), [
        'title' => 'Tarefa reagendada',
        'description' => null,
        'scheduled_date' => '2026-12-03',
        'scheduled_time' => '08:00',
    ])->assertRedirect(route('tasks.show', $taskOutsidePeriod));

    $this->getJson(route('api.task-progress.index', $filters))
        ->assertOk()
        ->assertJsonPath('metrics.completed', 1)
        ->assertJsonPath('metrics.pending', 0)
        ->assertJsonPath('metrics.overdue', 1)
        ->assertJsonPath('metrics.canceled', 1)
        ->assertJsonPath('metrics.completion_rate', 0.5)
        ->assertJsonCount(3, 'history.data')
        ->assertJsonFragment(['id' => $overdueTask->id, 'status' => 'canceled'])
        ->assertJsonFragment(['id' => $futureTask->id, 'status' => 'completed'])
        ->assertJsonFragment(['id' => $taskOutsidePeriod->id, 'title' => 'Tarefa reagendada', 'is_overdue' => true]);

    CarbonImmutable::setTestNow();
});

it('calculates status metrics and completion rate from completed and canceled tasks only', function () {
    CarbonImmutable::setTestNow('2026-12-04 09:32:28');
    $user = User::factory()->create();
    $pet = createTaskProgressPet($user);
    createTaskProgressTask($user, $pet, [
        'status' => TaskStatus::Completed,
        'completed_at' => '2026-12-04 08:00:00',
    ]);
    $future = createTaskProgressTask($user, $pet, [
        'scheduled_date' => '2026-12-05',
        'scheduled_time' => '10:00:00',
    ]);
    createTaskProgressTask($user, $pet, [
        'scheduled_date' => '2026-12-03',
    ]);
    createTaskProgressTask($user, $pet, [
        'status' => TaskStatus::Canceled,
        'cancelled_at' => '2026-12-04 09:00:00',
    ]);

    $response = $this->actingAs($user)->getJson(route('api.task-progress.index', [
        'from' => '2026-12-03',
        'to' => '2026-12-05',
        'pet_id' => $pet->id,
    ]))->assertOk();

    $response->assertJsonPath('metrics.completed', 1)
        ->assertJsonPath('metrics.pending', 1)
        ->assertJsonPath('metrics.overdue', 1)
        ->assertJsonPath('metrics.canceled', 1)
        ->assertJsonPath('metrics.completion_rate', 0.5)
        ->assertJsonPath('history.data.0.id', $future->id)
        ->assertJsonPath('history.data.0.is_overdue', false)
        ->assertJsonPath('history.data.3.is_overdue', true);

    CarbonImmutable::setTestNow();
});

it('includes overdue pending tasks carried into the current period while keeping period and pet filters', function () {
    CarbonImmutable::setTestNow(
        CarbonImmutable::create(2026, 12, 15, 9, 32, 0, (string) config('app.timezone')),
    );
    $user = User::factory()->create();
    $pet = createTaskProgressPet($user, 'Rex');
    $otherPet = createTaskProgressPet($user, 'Luna');
    $overdue = createTaskProgressTask($user, $pet, [
        'scheduled_date' => '2026-11-30',
    ]);
    createTaskProgressTask($user, $otherPet, [
        'scheduled_date' => '2026-11-29',
    ]);
    $future = createTaskProgressTask($user, $pet, [
        'scheduled_date' => '2026-12-20',
        'scheduled_time' => '10:00',
    ]);
    createTaskProgressTask($user, $pet, [
        'scheduled_date' => '2027-01-02',
    ]);

    $currentPeriod = $this->actingAs($user)->getJson(route('api.task-progress.index', [
        'from' => '2026-12-01',
        'to' => '2026-12-31',
        'pet_id' => $pet->id,
    ]))->assertOk();

    $currentPeriod->assertJsonPath('metrics.pending', 1)
        ->assertJsonPath('metrics.overdue', 1)
        ->assertJsonCount(2, 'history.data')
        ->assertJsonFragment(['id' => $overdue->id, 'status' => 'pending', 'is_overdue' => true])
        ->assertJsonFragment(['id' => $future->id, 'status' => 'pending', 'is_overdue' => false]);

    $this->getJson(route('api.task-progress.index', [
        'from' => '2026-12-20',
        'to' => '2026-12-31',
        'pet_id' => $pet->id,
    ]))->assertOk()
        ->assertJsonPath('metrics.pending', 1)
        ->assertJsonPath('metrics.overdue', 0)
        ->assertJsonCount(1, 'history.data')
        ->assertJsonPath('history.data.0.id', $future->id);

    CarbonImmutable::setTestNow();
});

it('compares today task times consistently at and around the current second', function () {
    CarbonImmutable::setTestNow(
        CarbonImmutable::create(2026, 12, 15, 9, 32, 0, (string) config('app.timezone')),
    );
    $user = User::factory()->create();
    $pet = createTaskProgressPet($user);
    $future = createTaskProgressTask($user, $pet, [
        'scheduled_date' => '2026-12-15',
        'scheduled_time' => '09:32:01',
    ]);
    $atCurrentTime = createTaskProgressTask($user, $pet, [
        'scheduled_date' => '2026-12-15',
        'scheduled_time' => '09:32',
    ]);
    $past = createTaskProgressTask($user, $pet, [
        'scheduled_date' => '2026-12-15',
        'scheduled_time' => '09:31:59',
    ]);
    $withoutTime = createTaskProgressTask($user, $pet, [
        'scheduled_date' => '2026-12-15',
    ]);

    $response = $this->actingAs($user)->getJson(route('api.task-progress.index', [
        'from' => '2026-12-15',
        'to' => '2026-12-15',
    ]))->assertOk();

    $response->assertJsonFragment(['id' => $past->id, 'is_overdue' => true])
        ->assertJsonPath('metrics.pending', 3)
        ->assertJsonPath('metrics.overdue', 1)
        ->assertJsonFragment(['id' => $future->id, 'is_overdue' => false])
        ->assertJsonFragment(['id' => $atCurrentTime->id, 'is_overdue' => false])
        ->assertJsonFragment(['id' => $past->id, 'is_overdue' => true])
        ->assertJsonFragment(['id' => $withoutTime->id, 'is_overdue' => false]);

    CarbonImmutable::setTestNow();
});

it('counts pending and overdue tasks as mutually exclusive categories', function () {
    CarbonImmutable::setTestNow(
        CarbonImmutable::create(2026, 12, 15, 9, 32, 0, (string) config('app.timezone')),
    );
    $user = User::factory()->create();
    $pet = createTaskProgressPet($user);
    $pending = createTaskProgressTask($user, $pet, [
        'scheduled_date' => '2026-12-15',
        'scheduled_time' => '09:32:00',
    ]);
    $overdue = createTaskProgressTask($user, $pet, [
        'scheduled_date' => '2026-12-15',
        'scheduled_time' => '09:31:59',
    ]);
    $completed = createTaskProgressTask($user, $pet, [
        'status' => TaskStatus::Completed,
        'scheduled_date' => '2026-12-14',
        'completed_at' => '2026-12-15 09:00:00',
    ]);
    $canceled = createTaskProgressTask($user, $pet, [
        'status' => TaskStatus::Canceled,
        'scheduled_date' => '2026-12-14',
        'cancelled_at' => '2026-12-15 09:00:00',
    ]);

    $response = $this->actingAs($user)->getJson(route('api.task-progress.index', [
        'from' => '2026-12-15',
        'to' => '2026-12-15',
    ]))->assertOk();

    $response->assertJsonPath('metrics.pending', 1)
        ->assertJsonPath('metrics.overdue', 1)
        ->assertJsonPath('metrics.completed', 1)
        ->assertJsonPath('metrics.canceled', 1)
        ->assertJsonFragment(['id' => $pending->id, 'status' => 'pending', 'is_overdue' => false])
        ->assertJsonFragment(['id' => $overdue->id, 'status' => 'pending', 'is_overdue' => true])
        ->assertJsonFragment(['id' => $completed->id, 'status' => 'completed', 'is_overdue' => false])
        ->assertJsonFragment(['id' => $canceled->id, 'status' => 'canceled', 'is_overdue' => false]);

    expect($response->json('metrics.pending') + $response->json('metrics.overdue'))->toBe(2);

    CarbonImmutable::setTestNow();
});

it('filters resolved tasks by event date and pending tasks by scheduled date', function () {
    $user = User::factory()->create();
    $pet = createTaskProgressPet($user);
    $completedInRange = createTaskProgressTask($user, $pet, [
        'scheduled_date' => '2026-12-01',
        'status' => TaskStatus::Completed,
        'completed_at' => '2026-12-04 08:00:00',
    ]);
    $canceledInRange = createTaskProgressTask($user, $pet, [
        'scheduled_date' => '2026-12-01',
        'status' => TaskStatus::Canceled,
        'cancelled_at' => '2026-12-04 09:00:00',
    ]);
    $completedOutsideRange = createTaskProgressTask($user, $pet, [
        'scheduled_date' => '2026-12-04',
        'status' => TaskStatus::Completed,
        'completed_at' => '2026-12-05 08:00:00',
    ]);
    $canceledOutsideRange = createTaskProgressTask($user, $pet, [
        'scheduled_date' => '2026-12-04',
        'status' => TaskStatus::Canceled,
        'cancelled_at' => '2026-12-05 09:00:00',
    ]);
    $pendingInRange = createTaskProgressTask($user, $pet, [
        'scheduled_date' => '2026-12-04',
    ]);
    createTaskProgressTask($user, $pet, [
        'scheduled_date' => '2026-12-03',
    ]);

    $response = $this->actingAs($user)->getJson(route('api.task-progress.index', [
        'from' => '2026-12-04',
        'to' => '2026-12-04',
    ]))->assertOk();

    $response->assertJsonPath('metrics.completed', 1)
        ->assertJsonPath('metrics.pending', 1)
        ->assertJsonPath('metrics.canceled', 1)
        ->assertJsonPath('metrics.completion_rate', 0.5)
        ->assertJsonCount(3, 'history.data')
        ->assertJsonFragment(['id' => $completedInRange->id, 'status' => 'completed'])
        ->assertJsonFragment(['id' => $canceledInRange->id, 'status' => 'canceled'])
        ->assertJsonFragment(['id' => $pendingInRange->id, 'status' => 'pending'])
        ->assertJsonMissing(['id' => $completedOutsideRange->id])
        ->assertJsonMissing(['id' => $canceledOutsideRange->id]);
});

it('uses scheduled date when completed or canceled timestamps are null', function () {
    $user = User::factory()->create();
    $pet = createTaskProgressPet($user);
    $completedInRange = createTaskProgressTask($user, $pet, [
        'status' => TaskStatus::Completed,
    ]);
    $canceledInRange = createTaskProgressTask($user, $pet, [
        'status' => TaskStatus::Canceled,
    ]);
    $completedOutsideRange = createTaskProgressTask($user, $pet, [
        'scheduled_date' => '2026-12-03',
        'status' => TaskStatus::Completed,
    ]);
    $canceledOutsideRange = createTaskProgressTask($user, $pet, [
        'scheduled_date' => '2026-12-03',
        'status' => TaskStatus::Canceled,
    ]);

    $response = $this->actingAs($user)->getJson(route('api.task-progress.index', [
        'from' => '2026-12-04',
        'to' => '2026-12-04',
    ]))->assertOk();

    $response->assertJsonPath('metrics.completed', 1)
        ->assertJsonPath('metrics.canceled', 1)
        ->assertJsonPath('metrics.completion_rate', 0.5)
        ->assertJsonCount(2, 'history.data')
        ->assertJsonFragment(['id' => $completedInRange->id, 'status' => 'completed'])
        ->assertJsonFragment(['id' => $canceledInRange->id, 'status' => 'canceled'])
        ->assertJsonMissing(['id' => $completedOutsideRange->id])
        ->assertJsonMissing(['id' => $canceledOutsideRange->id]);
});

it('counts each recurring occurrence and includes both date-range boundaries', function () {
    $user = User::factory()->create();
    $pet = createTaskProgressPet($user);
    $series = $user->taskSeries()->create([
        'pet_id' => $pet->id,
        'title' => 'Alimentar',
        'frequency' => 'daily',
        'start_date' => '2026-12-03',
        'start_time' => '08:00:00',
    ]);

    $first = $series->tasks()->create([
        'user_id' => $user->id,
        'pet_id' => $pet->id,
        'occurrence_number' => 1,
        'title' => 'Alimentar',
        'scheduled_date' => '2026-12-03',
        'status' => TaskStatus::Completed,
        'completed_at' => '2026-12-03 08:30:00',
    ]);
    $last = $series->tasks()->create([
        'user_id' => $user->id,
        'pet_id' => $pet->id,
        'occurrence_number' => 2,
        'title' => 'Alimentar',
        'scheduled_date' => '2026-12-04',
        'status' => TaskStatus::Pending,
    ]);
    createTaskProgressTask($user, $pet, [
        'scheduled_date' => '2026-12-02',
    ]);

    $response = $this->actingAs($user)->getJson(route('api.task-progress.index', [
        'from' => '2026-12-03',
        'to' => '2026-12-04',
    ]))->assertOk();

    $response->assertJsonPath('metrics.completed', 1)
        ->assertJsonPath('metrics.pending', 1)
        ->assertJsonPath('metrics.completion_rate', 1)
        ->assertJsonCount(2, 'history.data')
        ->assertJsonPath('history.data.0.id', $last->id)
        ->assertJsonPath('history.data.1.id', $first->id);
});

it('returns a zero completion rate when no completed tasks match', function () {
    $user = User::factory()->create();
    $pet = createTaskProgressPet($user);
    createTaskProgressTask($user, $pet, [
        'status' => TaskStatus::Canceled,
        'cancelled_at' => '2026-12-04 09:00:00',
    ]);
    createTaskProgressTask($user, $pet, [
        'scheduled_date' => '2026-12-04',
        'status' => TaskStatus::Pending,
    ]);

    $this->actingAs($user)
        ->getJson(route('api.task-progress.index', [
            'from' => '2026-12-04',
            'to' => '2026-12-04',
        ]))
        ->assertOk()
        ->assertJsonPath('metrics.completed', 0)
        ->assertJsonPath('metrics.pending', 1)
        ->assertJsonPath('metrics.canceled', 1)
        ->assertJsonPath('metrics.completion_rate', 0);
});

it('orders resolved tasks by event time and pending tasks by their scheduled time', function () {
    $user = User::factory()->create();
    $pet = createTaskProgressPet($user);
    $completed = createTaskProgressTask($user, $pet, [
        'scheduled_date' => '2026-12-03',
        'status' => TaskStatus::Completed,
        'completed_at' => '2026-12-04 10:00:00',
    ]);
    $pending = createTaskProgressTask($user, $pet, [
        'scheduled_date' => '2026-12-04',
        'scheduled_time' => '09:00:00',
    ]);

    $response = $this->actingAs($user)
        ->getJson(route('api.task-progress.index', [
            'from' => '2026-12-03',
            'to' => '2026-12-04',
        ]))->assertOk();

    $response
        ->assertJsonPath('history.data.0.id', $completed->id)
        ->assertJsonPath('history.data.0.event_at', '2026-12-04T13:00:00.000000Z')
        ->assertJsonPath('history.data.1.id', $pending->id)
        ->assertJsonPath('history.data.1.event_at', '2026-12-04T12:00:00.000000Z');
});

it('validates the period and isolates task progress by authenticated user', function () {
    $owner = User::factory()->create();
    $ownerPet = createTaskProgressPet($owner);
    $ownerTask = createTaskProgressTask($owner, $ownerPet);
    $otherUser = User::factory()->create();
    $otherPet = createTaskProgressPet($otherUser, 'Luna');
    createTaskProgressTask($otherUser, $otherPet);

    $this->actingAs($owner)
        ->getJson(route('api.task-progress.index', [
            'from' => '2026-12-05',
            'to' => '2026-12-04',
        ]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('to');

    $this->getJson(route('api.task-progress.index', [
        'from' => '2026-12-04',
        'to' => '2026-12-04',
        'pet_id' => $otherPet->id,
    ]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('pet_id');

    $response = $this->getJson(route('api.task-progress.index', [
        'from' => '2026-12-04',
        'to' => '2026-12-04',
    ]))->assertOk();

    $response->assertJsonPath('metrics.pending', 1)
        ->assertJsonPath('history.data.0.id', $ownerTask->id)
        ->assertJsonMissing(['id' => $otherPet->id]);
});

it('requires authentication and reports the application timezone', function () {
    $this->getJson(route('api.task-progress.index', [
        'from' => '2026-12-04',
        'to' => '2026-12-04',
    ]))->assertUnauthorized();

    $user = User::factory()->create();
    $pet = createTaskProgressPet($user);
    createTaskProgressTask($user, $pet);

    $this->actingAs($user)
        ->getJson(route('api.task-progress.index', [
            'from' => '2026-12-04',
            'to' => '2026-12-04',
        ]))
        ->assertOk()
        ->assertJsonPath('timezone', 'America/Sao_Paulo');
});
