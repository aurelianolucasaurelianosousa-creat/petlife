<?php

use App\Models\Task;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    CarbonImmutable::setTestNow('2026-12-13 12:00:00');
});

afterEach(function (): void {
    CarbonImmutable::setTestNow();
});

test('focus session endpoints require authentication', function () {
    $this->getJson(route('api.focus-sessions.index'))->assertUnauthorized();
    $this->postJson(route('api.focus-sessions.store'))->assertUnauthorized();
});

test('a user can start sessions with supported categories and durations using server timestamps', function () {
    foreach ([
        ['category' => 'study', 'duration_minutes' => 15],
        ['category' => 'work', 'duration_minutes' => 25],
        ['category' => 'leisure', 'duration_minutes' => 50],
    ] as $sessionData) {
        $user = User::factory()->create();
        $this->actingAs($user);
        $serverStartedAt = CarbonImmutable::now()->format('Y-m-d H:i:s');

        $response = $this->postJson(route('api.focus-sessions.store'), [
            ...$sessionData,
            'started_at' => '2000-01-01 00:00:00',
            'status' => 'completed',
            'completed_at' => '2000-01-01 00:10:00',
        ])->assertCreated()
            ->assertJsonPath('data.category', $sessionData['category'])
            ->assertJsonPath('data.duration_minutes', $sessionData['duration_minutes'])
            ->assertJsonPath('data.status', 'running');

        $this->assertDatabaseHas('focus_sessions', [
            'id' => $response->json('data.id'),
            'user_id' => $user->id,
            'started_at' => $serverStartedAt,
            'status' => 'running',
            'completed_at' => null,
        ]);
    }
});

test('unsupported categories and durations are rejected', function () {
    $this->actingAs(User::factory()->create());

    $this->postJson(route('api.focus-sessions.store'), [
        'category' => 'gaming',
        'duration_minutes' => 25,
    ])->assertUnprocessable();

    $this->postJson(route('api.focus-sessions.store'), [
        'category' => 'study',
        'duration_minutes' => 30,
    ])->assertUnprocessable();

    $this->assertDatabaseCount('focus_sessions', 0);
});

test('a session can link only to a task owned by the authenticated user', function () {
    $user = User::factory()->create();
    $otherUser = User::factory()->create();
    $taskPet = $user->pets()->create(['name' => 'Own pet', 'species' => 'dog']);
    $otherPet = $otherUser->pets()->create(['name' => 'Other pet', 'species' => 'dog']);
    $task = Task::factory()->for($taskPet)->create();
    $otherTask = Task::factory()->for($otherPet)->create();
    $this->actingAs($user);

    $this->postJson(route('api.focus-sessions.store'), [
        'category' => 'study',
        'duration_minutes' => 25,
        'task_id' => $task->id,
    ])->assertCreated()
        ->assertJsonPath('data.task.id', $task->id);

    $this->postJson(route('api.focus-sessions.store'), [
        'category' => 'work',
        'duration_minutes' => 15,
        'task_id' => $otherTask->id,
    ])->assertUnprocessable();

    $this->assertDatabaseCount('focus_sessions', 1);
});

test('a user cannot start a second running session but another user can', function () {
    $user = User::factory()->create();
    $otherUser = User::factory()->create();

    $this->actingAs($user);
    $this->postJson(route('api.focus-sessions.store'), [
        'category' => 'study',
        'duration_minutes' => 15,
    ])->assertCreated();

    $this->postJson(route('api.focus-sessions.store'), [
        'category' => 'work',
        'duration_minutes' => 25,
    ])->assertConflict();

    $this->actingAs($otherUser);
    $this->postJson(route('api.focus-sessions.store'), [
        'category' => 'leisure',
        'duration_minutes' => 50,
    ])->assertCreated();

    $this->assertDatabaseCount('focus_sessions', 2);
});

test('users can list and access only their own sessions', function () {
    $user = User::factory()->create();
    $otherUser = User::factory()->create();
    $this->actingAs($user);
    $ownSession = $this->postJson(route('api.focus-sessions.store'), [
        'category' => 'study',
        'duration_minutes' => 25,
    ])->assertCreated()->json('data.id');

    $this->actingAs($otherUser);
    $otherSession = $this->postJson(route('api.focus-sessions.store'), [
        'category' => 'work',
        'duration_minutes' => 15,
    ])->assertCreated()->json('data.id');

    $this->actingAs($user);
    $this->getJson(route('api.focus-sessions.index'))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $ownSession);
    $this->getJson(route('api.focus-sessions.show', $ownSession))
        ->assertOk()
        ->assertJsonPath('data.id', $ownSession);
    $this->getJson(route('api.focus-sessions.show', $otherSession))->assertNotFound();
    $this->patchJson(route('api.focus-sessions.complete', $otherSession))->assertNotFound();
});

test('completion requires the full server-measured duration and cannot be repeated', function () {
    foreach ([
        ['category' => 'study', 'duration_minutes' => 15],
        ['category' => 'work', 'duration_minutes' => 25],
        ['category' => 'leisure', 'duration_minutes' => 50],
    ] as $sessionData) {
        $user = User::factory()->create();
        $this->actingAs($user);
        $startedAt = CarbonImmutable::now();
        $sessionId = $this->postJson(route('api.focus-sessions.store'), [
            ...$sessionData,
        ])->assertCreated()->json('data.id');

        CarbonImmutable::setTestNow(
            $startedAt->addMinutes($sessionData['duration_minutes'])->subSecond(),
        );
        $this->patchJson(route('api.focus-sessions.complete', $sessionId), [
            'completed_at' => '2000-01-01 00:00:00',
        ])->assertUnprocessable();
        $this->assertDatabaseHas('focus_sessions', [
            'id' => $sessionId,
            'status' => 'running',
            'completed_at' => null,
        ]);

        CarbonImmutable::setTestNow($startedAt->addMinutes($sessionData['duration_minutes']));
        $this->patchJson(route('api.focus-sessions.complete', $sessionId), [
            'completed_at' => '2000-01-01 00:00:00',
        ])->assertOk()
            ->assertJsonPath('data.status', 'completed');
        $this->assertDatabaseHas('focus_sessions', [
            'id' => $sessionId,
            'status' => 'completed',
            'completed_at' => CarbonImmutable::now()->format('Y-m-d H:i:s'),
        ]);
        $this->patchJson(route('api.focus-sessions.complete', $sessionId))->assertConflict();
        $this->patchJson(route('api.focus-sessions.cancel', $sessionId))->assertConflict();

        $this->postJson(route('api.focus-sessions.store'), [
            'category' => 'study',
            'duration_minutes' => 15,
        ])->assertCreated();
    }
});

test('a running session can be cancelled once without the minimum duration', function () {
    $user = User::factory()->create();
    $this->actingAs($user);
    $sessionId = $this->postJson(route('api.focus-sessions.store'), [
        'category' => 'leisure',
        'duration_minutes' => 50,
    ])->assertCreated()->json('data.id');

    $this->patchJson(route('api.focus-sessions.cancel', $sessionId), [
        'cancelled_at' => '2000-01-01 00:00:00',
    ])->assertOk()
        ->assertJsonPath('data.status', 'cancelled');
    $this->assertDatabaseHas('focus_sessions', [
        'id' => $sessionId,
        'status' => 'cancelled',
        'cancelled_at' => '2026-12-13 12:00:00',
        'completed_at' => null,
    ]);
    $this->patchJson(route('api.focus-sessions.cancel', $sessionId))->assertConflict();
    $this->patchJson(route('api.focus-sessions.complete', $sessionId))->assertConflict();

    $this->postJson(route('api.focus-sessions.store'), [
        'category' => 'study',
        'duration_minutes' => 15,
    ])->assertCreated();
});

test('database uniqueness allows only one running session per user', function () {
    $user = User::factory()->create();
    $sessionAttributes = [
        'category' => 'study',
        'duration_minutes' => 15,
        'started_at' => CarbonImmutable::now(),
    ];

    $user->focusSessions()->create([
        ...$sessionAttributes,
        'status' => 'running',
    ]);

    $user->focusSessions()->create([
        ...$sessionAttributes,
        'status' => 'completed',
        'completed_at' => CarbonImmutable::now(),
    ]);

    $user->focusSessions()->create([
        ...$sessionAttributes,
        'status' => 'cancelled',
        'cancelled_at' => CarbonImmutable::now(),
    ]);

    $this->assertSame(
        (int) $user->id,
        (int) DB::table('focus_sessions')
            ->where('status', 'running')
            ->value('running_user_id'),
    );

    try {
        $user->focusSessions()->create([
            ...$sessionAttributes,
            'status' => 'running',
        ]);
    } catch (QueryException $exception) {
        expect($exception->getMessage())->toContain('running_user_id');

        return;
    }

    $this->fail('The database allowed more than one running session for the same user.');
});
