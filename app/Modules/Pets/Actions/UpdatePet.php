<?php

namespace App\Modules\Pets\Actions;

use App\Models\Pet;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

class UpdatePet
{
    /**
     * @param  array<string, mixed>  $data
     */
    public function execute(Pet $pet, array $data): Pet
    {
        $photo = $data['photo'] ?? null;
        $removePhoto = (bool) ($data['remove_photo'] ?? false);
        unset($data['photo'], $data['remove_photo']);

        $newPhotoPath = $photo instanceof UploadedFile
            ? $photo->store('pets/'.$pet->user_id, 'local')
            : null;

        if ($photo instanceof UploadedFile && ! is_string($newPhotoPath)) {
            throw new RuntimeException('Não foi possível armazenar a foto do pet.');
        }

        $oldPhotoPath = $pet->photo_path;

        try {
            $pet = DB::transaction(function () use ($pet, $data, $newPhotoPath, $removePhoto): Pet {
                $pet->fill($data);

                if ($newPhotoPath !== null) {
                    $pet->photo_path = $newPhotoPath;
                } elseif ($removePhoto) {
                    $pet->photo_path = null;
                }

                $pet->save();

                return $pet;
            });
        } catch (Throwable $exception) {
            $this->removeStoredPhoto($newPhotoPath);

            throw $exception;
        }

        if (($newPhotoPath !== null || $removePhoto) && $oldPhotoPath !== null) {
            $this->deleteOldPhoto($oldPhotoPath);
        }

        return $pet;
    }

    private function removeStoredPhoto(?string $path): void
    {
        if ($path === null || ! Storage::disk('local')->exists($path)) {
            return;
        }

        try {
            if (! Storage::disk('local')->delete($path)) {
                throw new RuntimeException('A foto recém-enviada não pôde ser removida após falha ao editar o pet.');
            }
        } catch (Throwable $exception) {
            Log::error('Falha ao limpar arquivo após erro ao editar pet.', [
                'path' => $path,
                'exception' => $exception,
            ]);
        }
    }

    private function deleteOldPhoto(string $path): void
    {
        if (Storage::disk('local')->exists($path) && ! Storage::disk('local')->delete($path)) {
            throw new RuntimeException('Os dados do pet foram atualizados, mas a foto anterior não pôde ser removida.');
        }
    }
}
