<?php

namespace App\Providers;

use App\Modules\Pets\Events\PetArchived;
use App\Modules\Tasks\Listeners\EndActiveTaskSeriesForArchivedPet;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Event::listen(PetArchived::class, EndActiveTaskSeriesForArchivedPet::class);
    }
}
