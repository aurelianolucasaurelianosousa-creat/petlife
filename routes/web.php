<?php

use App\Modules\Focus\Http\Controllers\FocusSessionController;
use App\Modules\Identity\Http\Controllers\ProfileController;
use App\Modules\Pets\Http\Controllers\PetController;
use App\Modules\Progress\PetDevelopment\Http\Controllers\PetDevelopmentPageController;
use App\Modules\Progress\PetDevelopment\Http\Controllers\PetDevelopmentRecordController;
use App\Modules\Progress\PetDevelopment\Http\Controllers\PetMilestoneController;
use App\Modules\Progress\TaskProgress\Http\Controllers\TaskProgressController;
use App\Modules\Progress\TaskProgress\Http\Controllers\TaskProgressPageController;
use App\Modules\Tasks\Http\Controllers\TaskController;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

Route::get('/', function () {
    return Inertia::render('Welcome');
});

Route::middleware('auth')->group(function () {
    Route::get('/dashboard', function () {
        return Inertia::render('Dashboard');
    })->name('dashboard');

    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::put('/profile', [ProfileController::class, 'update'])->name('profile.update');

    Route::get('/pets', [PetController::class, 'index'])->name('pets.index');
    Route::get('/pets/create', [PetController::class, 'create'])->name('pets.create');
    Route::post('/pets', [PetController::class, 'store'])->name('pets.store');
    Route::get('/pets/{pet}/photo', [PetController::class, 'photo'])->name('pets.photo');
    Route::patch('/pets/{pet}/restore', [PetController::class, 'restore'])->name('pets.restore');
    Route::delete('/pets/{pet}/permanent', [PetController::class, 'forceDestroy'])->name('pets.force-destroy');
    Route::post('/pets/{pet}/feed', [PetController::class, 'feed'])->name('pets.feed');
    Route::post('/pets/{pet}/water', [PetController::class, 'giveWater'])->name('pets.water');
    Route::get('/pets/{pet}/development', [PetDevelopmentPageController::class, 'show'])->name('pets.development.index');
    Route::get('/pets/{pet}/edit', [PetController::class, 'edit'])->name('pets.edit');
    Route::put('/pets/{pet}', [PetController::class, 'update'])->name('pets.update');
    Route::delete('/pets/{pet}', [PetController::class, 'destroy'])->name('pets.destroy');
    Route::get('/pets/{pet}', [PetController::class, 'show'])->name('pets.show');

    Route::get('/tasks', [TaskController::class, 'index'])->name('tasks.index');
    Route::get('/tasks/create', [TaskController::class, 'create'])->name('tasks.create');
    Route::post('/tasks', [TaskController::class, 'store'])->name('tasks.store');
    Route::get('/tasks/{task}/edit', [TaskController::class, 'edit'])->name('tasks.edit');
    Route::put('/tasks/{task}', [TaskController::class, 'update'])->name('tasks.update');
    Route::patch('/tasks/{task}/complete', [TaskController::class, 'complete'])->name('tasks.complete');
    Route::patch('/tasks/{task}/cancel', [TaskController::class, 'cancel'])->name('tasks.cancel');
    Route::get('/tasks/{task}', [TaskController::class, 'show'])->name('tasks.show');
    Route::patch('/task-series/{taskSeries}/end', [TaskController::class, 'endSeries'])->name('task-series.end');

    Route::get('/task-progress', TaskProgressPageController::class)->name('task-progress.index');
    Route::get('/api/task-progress', TaskProgressController::class)->name('api.task-progress.index');

    Route::prefix('api/pets/{pet}')->name('api.pets.')->group(function () {
        Route::get('/milestones', [PetMilestoneController::class, 'index'])->name('milestones.index');
        Route::post('/milestones', [PetMilestoneController::class, 'store'])->name('milestones.store');
        Route::get('/milestones/{record}', [PetMilestoneController::class, 'show'])->name('milestones.show');
        Route::put('/milestones/{record}', [PetMilestoneController::class, 'update'])->name('milestones.update');
        Route::delete('/milestones/{record}', [PetMilestoneController::class, 'destroy'])->name('milestones.destroy');

        Route::get('/development-records', [PetDevelopmentRecordController::class, 'index'])->name('development-records.index');
        Route::post('/development-records', [PetDevelopmentRecordController::class, 'store'])->name('development-records.store');
        Route::get('/development-records/{record}', [PetDevelopmentRecordController::class, 'show'])->name('development-records.show');
        Route::put('/development-records/{record}', [PetDevelopmentRecordController::class, 'update'])->name('development-records.update');
        Route::delete('/development-records/{record}', [PetDevelopmentRecordController::class, 'destroy'])->name('development-records.destroy');
    });

    Route::prefix('api/focus-sessions')->name('api.focus-sessions.')->group(function () {
        Route::get('/', [FocusSessionController::class, 'index'])->name('index');
        Route::post('/', [FocusSessionController::class, 'store'])->name('store');
        Route::get('/{focusSession}', [FocusSessionController::class, 'show'])->name('show');
        Route::patch('/{focusSession}/complete', [FocusSessionController::class, 'complete'])->name('complete');
        Route::patch('/{focusSession}/cancel', [FocusSessionController::class, 'cancel'])->name('cancel');
    });
});
