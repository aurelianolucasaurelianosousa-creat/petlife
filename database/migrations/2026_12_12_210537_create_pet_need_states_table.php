<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pet_need_states', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pet_id')->constrained()->cascadeOnDelete();
            $table->enum('need_key', ['hunger', 'thirst', 'happiness']);
            $table->decimal('value', 5, 2);
            $table->dateTime('anchored_at');
            $table->timestamps();

            $table->unique(['pet_id', 'need_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pet_need_states');
    }
};
