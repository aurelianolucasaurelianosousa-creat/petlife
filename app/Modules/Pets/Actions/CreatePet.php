<?php

namespace App\Modules\Pets\Actions;

use App\Models\Pet;
use App\Models\User;
use App\Modules\Pets\Inventory\Actions\InitializePetInventory;
use App\Modules\Pets\Needs\Actions\InitializePetNeeds;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

class CreatePet
{
    public function __construct(
        private InitializePetNeeds $initializePetNeeds,
        private InitializePetInventory $initializePetInventory,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function execute(User $owner, array $data): Pet
    {
        $photo = $data['photo'] ?? null;
        unset($data['photo']);

        $photoPath = $photo instanceof UploadedFile
            ? $photo->store('pets/'.$owner->getKey(), 'local')
            : null;

        if ($photo instanceof UploadedFile && ! is_string($photoPath)) {
            throw new RuntimeException('Não foi possível armazenar a foto do pet.');
        }

        try {
            return DB::transaction(function () use ($owner, $data, $photoPath): Pet {
                $pet = $owner->pets()->create([...$data, 'photo_path' => $photoPath]);
                $this->initializePetNeeds->execute($pet);
                $this->initializePetInventory->execute($pet);

                return $pet;
            });
        } catch (Throwable $exception) {
            $this->removeStoredPhoto($photoPath);

            throw $exception;
        }
    }

    private function removeStoredPhoto(?string $path): void
    {
        if ($path === null || ! Storage::disk('local')->exists($path)) {
            return;
        }

        try {
            if (! Storage::disk('local')->delete($path)) {
                throw new RuntimeException('A foto recém-enviada não pôde ser removida após falha ao criar o pet.');
            }
        } catch (Throwable $exception) {
            Log::error('Falha ao limpar arquivo após erro ao criar pet.', [
                'path' => $path,
                'exception' => $exception,
            ]);
        }
    }
}
