<?php

namespace App\Modules\Pets\Actions;

use App\Models\Pet;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class PermanentlyDeletePet
{
    public function execute(Pet $pet): void
    {
        $photoPath = DB::transaction(function () use ($pet): ?string {
            $pet = Pet::withTrashed()
                ->whereKey($pet->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $photoPath = $pet->photo_path;

            $pet->tasks()->delete();
            $pet->taskSeries()->delete();
            $pet->forceDelete();

            return $photoPath;
        });

        if ($photoPath !== null
            && Storage::disk('local')->exists($photoPath)
            && ! Storage::disk('local')->delete($photoPath)) {
            throw new RuntimeException('Os dados do pet foram excluídos, mas a foto não pôde ser removida.');
        }
    }
}
