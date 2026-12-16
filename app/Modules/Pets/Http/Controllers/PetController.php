<?php

namespace App\Modules\Pets\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Pet;
use App\Models\User;
use App\Modules\Focus\Services\FocusStreakService;
use App\Modules\Pets\Actions\ArchivePet;
use App\Modules\Pets\Actions\CreatePet;
use App\Modules\Pets\Actions\PermanentlyDeletePet;
use App\Modules\Pets\Actions\RestorePet;
use App\Modules\Pets\Actions\UpdatePet;
use App\Modules\Pets\Enums\PetSex;
use App\Modules\Pets\Enums\PetSpecies;
use App\Modules\Pets\Http\Requests\StorePetRequest;
use App\Modules\Pets\Http\Requests\UpdatePetRequest;
use App\Modules\Pets\Inventory\Actions\ConsumePetItem;
use App\Modules\Pets\Needs\Services\PetNeedsReader;
use App\Modules\Progress\PetDevelopment\Models\PetMilestone;
use App\Modules\Progress\TaskProgress\Services\TaskProgressService;
use App\Modules\Tasks\Enums\TaskStatus;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PetController extends Controller
{
    public function index(Request $request): Response
    {
        $archived = $request->boolean('archived');
        $query = $request->user()->pets();

        if ($archived) {
            $query->onlyTrashed();
        }

        $pets = $query
            ->orderByDesc($archived ? 'deleted_at' : 'created_at')
            ->paginate(12)
            ->withQueryString()
            ->through(fn (Pet $pet): array => $this->petData($pet));

        return Inertia::render('Pets/Index', [
            'pets' => $pets,
            'archived' => $archived,
        ]);
    }

    public function create(): Response
    {
        Gate::authorize('create', Pet::class);

        return Inertia::render('Pets/Create', [
            'speciesOptions' => PetSpecies::options(),
            'sexOptions' => PetSex::options(),
        ]);
    }

    public function store(StorePetRequest $request, CreatePet $createPet): RedirectResponse
    {
        $owner = $request->user();
        abort_unless($owner instanceof User, 403);
        Gate::authorize('create', Pet::class);

        $pet = $createPet->execute($owner, $request->validated());

        return to_route('pets.show', $pet)->with('status', 'Pet cadastrado com sucesso.');
    }

    public function show(
        Request $request,
        string $pet,
        PetNeedsReader $petNeedsReader,
        TaskProgressService $taskProgressService,
        FocusStreakService $focusStreakService,
    ): Response {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        $pet = $user->pets()->withTrashed()->findOrFail($pet);
        Gate::authorize('view', $pet);

        $experiencePoints = $pet->tasks()
            ->where('status', TaskStatus::Completed->value)
            ->count() * 10;
        $today = CarbonImmutable::now((string) config('app.timezone', 'America/Sao_Paulo'));
        $progress = $taskProgressService->forUser($user, [
            'from' => $today->startOfMonth()->toDateString(),
            'to' => $today->endOfMonth()->toDateString(),
            'pet_id' => (int) $pet->getKey(),
        ]);
        $milestones = $pet->milestones()
            ->orderByDesc('occurred_at')
            ->orderByDesc('id')
            ->limit(6)
            ->get(['id', 'title', 'occurred_at'])
            ->map(static fn (PetMilestone $milestone): array => [
                'id' => $milestone->getKey(),
                'title' => $milestone->title,
                'occurred_at' => $milestone->occurred_at->toDateString(),
            ])
            ->all();

        return Inertia::render('Pets/Show', [
            'pet' => $this->petData($pet),
            'needs' => $petNeedsReader->currentValuesFor($pet),
            'inventory' => [
                'food_count' => $pet->inventory?->food_count ?? 0,
                'water_count' => $pet->inventory?->water_count ?? 0,
            ],
            'experience' => [
                'level' => intdiv($experiencePoints, 100) + 1,
                'xp' => $experiencePoints,
                'xp_progress' => $experiencePoints % 100,
            ],
            'progress' => $progress['metrics'],
            'milestones' => $milestones,
            'streak' => $focusStreakService->forUser($user),
        ]);
    }

    public function feed(Request $request, string $pet, ConsumePetItem $consumePetItem): RedirectResponse
    {
        $pet = $request->user()->pets()->withTrashed()->findOrFail($pet);
        Gate::authorize('update', $pet);
        $consumePetItem->consumeFood($pet);

        return to_route('pets.show', $pet)->with('status', 'Alimento consumido. Fome recuperada em até 20 pontos.');
    }

    public function giveWater(Request $request, string $pet, ConsumePetItem $consumePetItem): RedirectResponse
    {
        $pet = $request->user()->pets()->withTrashed()->findOrFail($pet);
        Gate::authorize('update', $pet);
        $consumePetItem->consumeWater($pet);

        return to_route('pets.show', $pet)->with('status', 'Água consumida. Sede recuperada em até 20 pontos.');
    }

    public function edit(Request $request, string $pet): Response
    {
        $pet = $request->user()->pets()->findOrFail($pet);
        Gate::authorize('update', $pet);

        return Inertia::render('Pets/Edit', [
            'pet' => $this->petData($pet),
            'speciesOptions' => PetSpecies::options(),
            'sexOptions' => PetSex::options(),
        ]);
    }

    public function update(
        UpdatePetRequest $request,
        string $pet,
        UpdatePet $updatePet,
    ): RedirectResponse {
        $pet = $request->user()->pets()->findOrFail($pet);
        Gate::authorize('update', $pet);
        $updatePet->execute($pet, $request->validated());

        return to_route('pets.show', $pet)->with('status', 'Informações do pet atualizadas.');
    }

    public function destroy(Request $request, string $pet, ArchivePet $archivePet): RedirectResponse
    {
        $pet = $request->user()->pets()->findOrFail($pet);
        Gate::authorize('delete', $pet);
        $archivePet->execute($pet);

        return to_route('pets.index')->with('status', 'Pet arquivado. Você pode restaurá-lo quando quiser.');
    }

    public function forceDestroy(
        Request $request,
        string $pet,
        PermanentlyDeletePet $permanentlyDeletePet,
    ): RedirectResponse {
        $pet = $request->user()->pets()->withTrashed()->findOrFail($pet);
        Gate::authorize('forceDelete', $pet);
        $permanentlyDeletePet->execute($pet);

        return to_route('pets.index')->with('status', 'Pet e dados associados excluídos permanentemente.');
    }

    public function restore(Request $request, string $pet, RestorePet $restorePet): RedirectResponse
    {
        $pet = $request->user()->pets()->onlyTrashed()->findOrFail($pet);
        Gate::authorize('restore', $pet);
        $restorePet->execute($pet);

        return to_route('pets.index')->with('status', 'Pet restaurado com sucesso.');
    }

    public function photo(Request $request, string $pet): StreamedResponse
    {
        $pet = $request->user()->pets()->withTrashed()->findOrFail($pet);
        Gate::authorize('view', $pet);
        abort_if($pet->photo_path === null, 404);
        abort_unless(Storage::disk('local')->exists($pet->photo_path), 404);

        return Storage::disk('local')->response($pet->photo_path, 'pet-photo');
    }

    /**
     * @return array<string, mixed>
     */
    private function petData(Pet $pet): array
    {
        return [
            'id' => $pet->getKey(),
            'name' => $pet->name,
            'species' => $pet->species,
            'species_label' => PetSpecies::from($pet->species)->label(),
            'breed' => $pet->breed,
            'birth_date' => $pet->birth_date?->toDateString(),
            'sex' => $pet->sex,
            'sex_label' => $pet->sex === null ? null : PetSex::from($pet->sex)->label(),
            'weight' => $pet->weight,
            'photo_url' => $pet->photo_path === null ? null : route('pets.photo', $pet),
            'notes' => $pet->notes,
            'deleted_at' => $pet->deleted_at?->toISOString(),
        ];
    }
}
