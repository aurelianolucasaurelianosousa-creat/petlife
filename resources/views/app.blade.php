<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <title inertia>{{ config('app.name', 'PetLife') }}</title>
        @vite(['resources/css/app.css', 'resources/js/app.js'])
        <x-inertia::head />
    </head>
    <body>
        <x-inertia::app />
        <button
            type="button"
            data-theme-toggle
            aria-label="Ativar tema escuro"
            aria-pressed="false"
            class="fixed bottom-4 right-4 z-50 flex h-12 w-12 items-center justify-center rounded-full border border-stone-300 bg-white text-xl shadow-lg transition hover:bg-stone-50 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-emerald-700"
        >
            <span data-theme-icon aria-hidden="true">🌙</span>
        </button>
    </body>
</html>
