<?php

use App\Models\User;
use Carbon\CarbonImmutable;
use Inertia\Testing\AssertableInertia as Assert;

it('includes a task scheduled tomorrow in the default period and lists owned pets including archived pets', function () {
    CarbonImmutable::setTestNow('2026-12-04 09:43:32');
    $owner = User::factory()->create();
    $activePet = $owner->pets()->create([
        'name' => 'Rex',
        'species' => 'dog',
    ]);
    $archivedPet = $owner->pets()->create([
        'name' => 'Luna',
        'species' => 'cat',
    ]);
    $archivedPet->delete();

    $this->actingAs($owner)
        ->post(route('tasks.store'), [
            'pet_id' => $activePet->id,
            'title' => 'Consulta veterinária',
            'description' => '',
            'scheduled_date' => '2026-12-05',
            'scheduled_time' => '',
            'is_recurring' => false,
            'frequency' => '',
        ])
        ->assertRedirect();

    $task = $owner->tasks()->sole();

    $this->actingAs($owner)
        ->get(route('task-progress.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('TaskProgress/Index')
            ->where('filters.from', '2026-12-01')
            ->where('filters.to', '2026-12-31')
            ->where('timezone', 'America/Sao_Paulo')
            ->has('pets', 2)
            ->where('pets.0.id', $archivedPet->id)
            ->where('pets.0.archived', true)
            ->where('pets.1.id', $activePet->id)
            ->where('pets.1.archived', false)
            ->missing('pets.0.user_id'));

    $this->getJson(route('api.task-progress.index', [
        'from' => '2026-12-01',
        'to' => '2026-12-31',
    ]))
        ->assertOk()
        ->assertJsonPath('history.data.0.id', $task->id);

    CarbonImmutable::setTestNow();
});

it('does not expose another user pets on the task progress page', function () {
    $pet = User::factory()->create()->pets()->create([
        'name' => 'Luna',
        'species' => 'cat',
    ]);

    $this->actingAs(User::factory()->create())
        ->get(route('task-progress.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('TaskProgress/Index')
            ->has('pets', 0)
            ->missing('pets.0.id'));
});

it('requires authentication to open the task progress page', function () {
    $this->get(route('task-progress.index'))
        ->assertRedirect(route('login'));
});
