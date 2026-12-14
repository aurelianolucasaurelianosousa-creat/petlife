<?php

namespace App\Modules\Progress\TaskProgress\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Pet;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class TaskProgressPageController extends Controller
{
    public function __invoke(Request $request): Response
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        $timezone = (string) config('app.timezone', 'America/Sao_Paulo');
        $today = CarbonImmutable::now($timezone);

        return Inertia::render('TaskProgress/Index', [
            'pets' => $user->pets()
                ->withTrashed()
                ->orderBy('name')
                ->get()
                ->map(fn (Pet $pet): array => [
                    'id' => $pet->getKey(),
                    'name' => $pet->name,
                    'archived' => $pet->trashed(),
                ])
                ->values(),
            'filters' => [
                'from' => $today->startOfMonth()->toDateString(),
                'to' => $today->endOfMonth()->toDateString(),
                'pet_id' => '',
            ],
            'timezone' => $timezone,
        ]);
    }
}
