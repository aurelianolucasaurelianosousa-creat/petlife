<?php

use App\Models\User;
use App\Modules\Focus\Enums\FocusSessionStatus;
use App\Modules\Tasks\Enums\TaskStatus;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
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

    expect($pet->fresh()->name)->toBe('Mimi')
        ->and($pet->fresh()->trashed())->toBeFalse();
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
