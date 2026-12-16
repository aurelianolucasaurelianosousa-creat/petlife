<?php

use App\Models\User;
use App\Modules\Focus\Enums\FocusSessionStatus;
use App\Modules\Tasks\Enums\TaskStatus;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

function validPetData(array $overrides = []): array
{
    return array_merge([
        'name' => 'Mimi',
        'species' => 'cat',
        'breed' => 'SRD',
        'birth_date' => '2022-05-10',
        'sex' => 'female',
        'weight' => '4.25',
        'notes' => 'Gosta de brincar.',
    ], $overrides);
}

function recordCompletedFocusSession(User $user, string $startedAt, string $completedAt): void
{
    $user->focusSessions()->create([
        'category' => 'study',
        'status' => FocusSessionStatus::Completed,
        'duration_minutes' => 15,
        'started_at' => $startedAt,
        'completed_at' => $completedAt,
    ]);
}

beforeEach(function (): void {
    config(['app.timezone' => 'America/Sao_Paulo']);
});

afterEach(function (): void {
    CarbonImmutable::setTestNow();
});

it('requires authentication for Pet pages and actions', function () {
    $this->get(route('pets.index'))->assertRedirect(route('login'));
    $this->get(route('pets.create'))->assertRedirect(route('login'));
    $this->post(route('pets.store'), validPetData())->assertRedirect(route('login'));
});

it('creates and displays a pet owned by the authenticated user', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $this->post(route('pets.store'), validPetData())
        ->assertRedirect();

    $pet = $user->pets()->sole();

    $this->assertDatabaseHas('pets', [
        'id' => $pet->id,
        'user_id' => $user->id,
        'name' => 'Mimi',
        'species' => 'cat',
        'weight' => '4.25',
    ]);

    $this->get(route('pets.show', $pet))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Pets/Show')
            ->where('pet.id', $pet->id)
            ->where('pet.name', 'Mimi')
            ->where('pet.species_label', 'Gato')
            ->missing('pet.user_id'));

    $this->get(route('pets.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Pets/Index')
            ->where('pets.data.0.name', 'Mimi')
            ->where('archived', false));
});

it('renders the pet game dashboard from current needs, task metrics, and recorded milestones', function () {
    $user = User::factory()->create();
    $pet = $user->pets()->create(validPetData());
    $user->tasks()->create([
        'pet_id' => $pet->id,
        'title' => 'Passeio',
        'scheduled_date' => '2026-12-11',
        'status' => TaskStatus::Pending,
    ]);
    $pet->milestones()->create([
        'title' => 'Primeiro passeio',
        'occurred_at' => '2026-12-09',
    ]);

    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-10 12:00:00', 'America/Sao_Paulo'));
    $response = $this->actingAs($user)->get(route('pets.show', $pet));
    CarbonImmutable::setTestNow();

    $response->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Pets/Show')
            ->where('needs.hunger', 100)
            ->where('needs.thirst', 100)
            ->where('needs.happiness', 100)
            ->where('streak', 0)
            ->where('progress.pending', 1)
            ->where('milestones.0.title', 'Primeiro passeio')
            ->where('milestones.0.occurred_at', '2026-12-09'));
});

it('derives pet level and experience from completed task occurrences only', function () {
    $user = User::factory()->create();
    $pet = $user->pets()->create(validPetData());
    $series = $pet->taskSeries()->create([
        'user_id' => $user->id,
        'title' => 'Alimentação diária',
        'frequency' => 'daily',
        'start_date' => '2025-01-01',
        'ended_at' => '2025-01-10 08:00:00',
    ]);

    foreach (range(1, 10) as $occurrenceNumber) {
        $series->tasks()->create([
            'user_id' => $user->id,
            'pet_id' => $pet->id,
            'occurrence_number' => $occurrenceNumber,
            'title' => 'Alimentação diária',
            'scheduled_date' => '2025-01-'.str_pad((string) $occurrenceNumber, 2, '0', STR_PAD_LEFT),
            'status' => TaskStatus::Completed,
        ]);
    }

    $series->tasks()->create([
        'user_id' => $user->id,
        'pet_id' => $pet->id,
        'occurrence_number' => 11,
        'title' => 'Alimentação diária',
        'scheduled_date' => '2025-01-11',
        'status' => TaskStatus::Canceled,
    ]);
    $series->tasks()->create([
        'user_id' => $user->id,
        'pet_id' => $pet->id,
        'occurrence_number' => 12,
        'title' => 'Alimentação diária',
        'scheduled_date' => '2025-01-12',
        'status' => TaskStatus::Pending,
    ]);
    $user->tasks()->create([
        'pet_id' => $pet->id,
        'title' => 'Passeio',
        'scheduled_date' => '2025-01-12',
        'status' => TaskStatus::Completed,
    ]);
    $otherPet = $user->pets()->create(validPetData(['name' => 'Outro pet']));
    $user->tasks()->create([
        'pet_id' => $otherPet->id,
        'title' => 'Tarefa de outro pet',
        'scheduled_date' => '2025-01-12',
        'status' => TaskStatus::Completed,
    ]);

    $this->actingAs($user)
        ->get(route('pets.show', $pet))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Pets/Show')
            ->where('experience.level', 2)
            ->where('experience.xp', 110)
            ->where('experience.xp_progress', 10));
});

it('counts distinct consecutive local completion dates including sessions completed after midnight', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-13 18:00:00', 'America/Sao_Paulo'));

    $user = User::factory()->create();
    $pet = $user->pets()->create(validPetData());

    recordCompletedFocusSession($user, '2026-12-12 23:50:00', '2026-12-13 00:05:00');
    recordCompletedFocusSession($user, '2026-12-13 16:00:00', '2026-12-13 16:25:00');
    recordCompletedFocusSession($user, '2026-12-11 08:00:00', '2026-12-12 08:25:00');
    recordCompletedFocusSession($user, '2026-12-10 08:00:00', '2026-12-11 08:25:00');

    $this->actingAs($user)
        ->get(route('pets.show', $pet))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Pets/Show')
            ->where('streak', 3));

});

it('does not count a canceled focus session toward the streak', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-13 12:00:00', 'America/Sao_Paulo'));

    $user = User::factory()->create();
    $pet = $user->pets()->create(validPetData());
    recordCompletedFocusSession($user, '2026-12-11 08:00:00', '2026-12-12 08:25:00');
    $user->focusSessions()->create([
        'category' => 'study',
        'status' => FocusSessionStatus::Cancelled,
        'duration_minutes' => 15,
        'started_at' => '2026-12-13 11:00:00',
        'cancelled_at' => '2026-12-13 11:15:00',
    ]);

    $this->actingAs($user)
        ->get(route('pets.show', $pet))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Pets/Show')
            ->where('streak', 1));
});

it('preserves a streak through yesterday and resets it after a missed day', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-13 12:00:00', 'America/Sao_Paulo'));

    $user = User::factory()->create();
    $pet = $user->pets()->create(validPetData());
    recordCompletedFocusSession($user, '2026-12-11 08:00:00', '2026-12-11 08:25:00');
    recordCompletedFocusSession($user, '2026-12-12 08:00:00', '2026-12-12 08:25:00');

    $this->actingAs($user)
        ->get(route('pets.show', $pet))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Pets/Show')
            ->where('streak', 2));

    $user->focusSessions()->where('status', FocusSessionStatus::Completed->value)->delete();
    recordCompletedFocusSession($user, '2026-12-10 08:00:00', '2026-12-10 08:25:00');

    $this->get(route('pets.show', $pet))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Pets/Show')
            ->where('streak', 0));

});

it('keeps the previous streak across local midnight and expires it the following day', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-13 23:59:00', 'America/Sao_Paulo'));

    $user = User::factory()->create();
    $pet = $user->pets()->create(validPetData());
    recordCompletedFocusSession($user, '2026-12-12 23:45:00', '2026-12-13 00:05:00');
    recordCompletedFocusSession($user, '2026-12-11 08:00:00', '2026-12-12 08:25:00');

    $this->actingAs($user)
        ->get(route('pets.show', $pet))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Pets/Show')
            ->where('streak', 2));

    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-14 00:01:00', 'America/Sao_Paulo'));
    $this->get(route('pets.show', $pet))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Pets/Show')
            ->where('streak', 2));

    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-15 00:01:00', 'America/Sao_Paulo'));
    $this->get(route('pets.show', $pet))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Pets/Show')
            ->where('streak', 0));

});

it('validates required fields and rejects unsupported species and future birth dates', function () {
    $this->actingAs(User::factory()->create());

    $this->post(route('pets.store'), validPetData([
        'name' => '',
        'species' => 'dragon',
        'birth_date' => now()->addDay()->toDateString(),
    ]))->assertSessionHasErrors(['name', 'species', 'birth_date']);
});

it('updates a pet and archives and restores it without deleting its record', function () {
    $user = User::factory()->create();
    $pet = $user->pets()->create(validPetData());
    $this->actingAs($user);

    $this->put(route('pets.update', $pet), validPetData([
        'name' => 'Mimi Luna',
        'weight' => '4.50',
    ]))->assertRedirect(route('pets.show', $pet));

    expect($pet->fresh()->name)->toBe('Mimi Luna')
        ->and($pet->fresh()->weight)->toBe('4.50');

    $this->delete(route('pets.destroy', $pet))->assertRedirect(route('pets.index'));
    expect($pet->fresh()->trashed())->toBeTrue();
    $this->assertSoftDeleted('pets', ['id' => $pet->id]);

    $this->get(route('pets.index', ['archived' => 1]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Pets/Index')
            ->where('archived', true)
            ->where('pets.data.0.id', $pet->id));

    $this->patch(route('pets.restore', $pet->id))->assertRedirect(route('pets.index'));
    expect($pet->fresh()->trashed())->toBeFalse();
    $this->assertDatabaseHas('pets', [
        'id' => $pet->id,
        'deleted_at' => null,
    ]);
});

it('returns not found when another user tries to access or change a pet', function () {
    $owner = User::factory()->create();
    $pet = $owner->pets()->create(validPetData());
    $this->actingAs(User::factory()->create());

    $this->get(route('pets.show', $pet))->assertNotFound();
    $this->get(route('pets.edit', $pet))->assertNotFound();
    $this->put(route('pets.update', $pet), validPetData(['name' => 'Stolen']))->assertNotFound();
    $this->delete(route('pets.destroy', $pet))->assertNotFound();
    $this->delete(route('pets.force-destroy', $pet))->assertNotFound();

    expect($pet->fresh()->name)->toBe('Mimi')
        ->and($pet->fresh()->trashed())->toBeFalse();
});

it('permanently deletes only the selected pet and its dependent history', function () {
    Storage::fake('local');
    $owner = User::factory()->create();
    $pet = $owner->pets()->create(validPetData([
        'photo_path' => 'pets/'.$owner->id.'/mimi.png',
    ]));
    $otherPet = $owner->pets()->create(validPetData(['name' => 'Outro pet']));
    Storage::disk('local')->put($pet->photo_path, 'image');

    $series = $pet->taskSeries()->create([
        'user_id' => $owner->id,
        'title' => 'Passeio recorrente',
        'frequency' => 'daily',
        'start_date' => '2026-12-01',
    ]);
    $task = $series->tasks()->create([
        'user_id' => $owner->id,
        'pet_id' => $pet->id,
        'occurrence_number' => 1,
        'title' => 'Passeio recorrente',
        'scheduled_date' => '2026-12-01',
        'status' => TaskStatus::Completed,
    ]);
    $otherPetTask = $owner->tasks()->create([
        'pet_id' => $otherPet->id,
        'title' => 'Tarefa do outro pet',
        'scheduled_date' => '2026-12-01',
        'status' => TaskStatus::Pending,
    ]);
    $grant = $task->rewardGrant()->create([
        'food_added' => 1,
        'water_added' => 0,
    ]);
    $focusSession = $owner->focusSessions()->create([
        'task_id' => $task->id,
        'category' => 'work',
        'status' => 'completed',
        'duration_minutes' => 25,
        'started_at' => '2026-12-01 09:00:00',
        'completed_at' => '2026-12-01 09:25:00',
    ]);
    $pet->milestones()->create([
        'title' => 'Primeiro passeio',
        'occurred_at' => '2026-12-01',
    ]);
    $pet->developmentRecords()->create([
        'description' => 'Mais ativo.',
        'observed_at' => '2026-12-01',
    ]);
    DB::table('pet_weight_records')->insert([
        'pet_id' => $pet->id,
        'weight' => '4.20',
        'measured_at' => '2026-12-01',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    DB::table('pet_vaccination_records')->insert([
        'pet_id' => $pet->id,
        'vaccine_name' => 'Vacina',
        'applied_at' => '2026-12-01',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    DB::table('pet_veterinary_visits')->insert([
        'pet_id' => $pet->id,
        'visited_at' => '2026-12-01',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    DB::table('pet_medication_records')->insert([
        'pet_id' => $pet->id,
        'medication_name' => 'Medicamento',
        'started_at' => '2026-12-01',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    DB::table('pet_health_observations')->insert([
        'pet_id' => $pet->id,
        'title' => 'Observação',
        'description' => 'Registro de saúde.',
        'observed_at' => '2026-12-01',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    DB::table('pet_need_states')->insert([
        'pet_id' => $pet->id,
        'need_key' => 'hunger',
        'value' => '80.00',
        'anchored_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $pet->inventory()->create([
        'food_count' => 1,
        'water_count' => 1,
    ]);
    $pet->delete();

    $this->actingAs($owner)
        ->delete(route('pets.force-destroy', $pet->id))
        ->assertRedirect(route('pets.index'));

    $this->assertDatabaseMissing('pets', ['id' => $pet->id]);
    $this->assertDatabaseMissing('tasks', ['id' => $task->id]);
    $this->assertDatabaseMissing('task_series', ['id' => $series->id]);
    $this->assertDatabaseMissing('task_reward_grants', ['id' => $grant->id]);
    $this->assertDatabaseHas('focus_sessions', ['id' => $focusSession->id, 'task_id' => null]);
    $this->assertDatabaseHas('pets', ['id' => $otherPet->id]);
    $this->assertDatabaseHas('tasks', ['id' => $otherPetTask->id]);
    Storage::disk('local')->assertMissing($pet->photo_path);

    foreach ([
        'pet_weight_records',
        'pet_vaccination_records',
        'pet_veterinary_visits',
        'pet_medication_records',
        'pet_health_observations',
        'pet_milestones',
        'pet_development_records',
        'pet_need_states',
        'pet_inventories',
    ] as $table) {
        $this->assertDatabaseMissing($table, ['pet_id' => $pet->id]);
    }
});

it('allows the owner to view an archived pet while hiding it from other users', function () {
    $owner = User::factory()->create();
    $pet = $owner->pets()->create(validPetData());
    $this->actingAs($owner);

    $this->delete(route('pets.destroy', $pet))->assertRedirect(route('pets.index'));
    $archivedPet = $pet->fresh();

    $this->get(route('pets.show', $pet))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Pets/Show')
            ->where('pet.id', $pet->id)
            ->where('pet.deleted_at', $archivedPet->deleted_at->toISOString()));

    $this->actingAs(User::factory()->create());
    $this->get(route('pets.show', $pet))->assertNotFound();
});

it('allows owners to view and restore archived pets but denies update and delete', function () {
    $owner = User::factory()->create();
    $pet = $owner->pets()->create(validPetData());
    $pet->delete();

    expect($owner->can('view', $pet))->toBeTrue()
        ->and($owner->can('restore', $pet))->toBeTrue()
        ->and($owner->can('update', $pet))->toBeFalse()
        ->and($owner->can('delete', $pet))->toBeFalse();
});

it('stores photos privately, authorizes photo access, and removes replaced photos', function () {
    Storage::fake('local');
    $owner = User::factory()->create();
    $this->actingAs($owner);

    $this->post(route('pets.store'), validPetData([
        'photo' => UploadedFile::fake()->image('mimi.png'),
    ]))->assertRedirect();

    $pet = $owner->pets()->sole();
    $oldPhotoPath = $pet->photo_path;
    Storage::disk('local')->assertExists($oldPhotoPath);
    $this->get(route('pets.photo', $pet))->assertOk()->assertHeader('content-type', 'image/png');

    $this->actingAs(User::factory()->create());
    $this->get(route('pets.photo', $pet))->assertNotFound();

    $this->actingAs($owner);
    $this->put(route('pets.update', $pet), validPetData([
        'photo' => UploadedFile::fake()->image('mimi-new.png'),
    ]))->assertRedirect(route('pets.show', $pet));

    $newPhotoPath = $pet->fresh()->photo_path;
    expect($newPhotoPath)->not->toBe($oldPhotoPath);
    Storage::disk('local')->assertMissing($oldPhotoPath);
    Storage::disk('local')->assertExists($newPhotoPath);
});
