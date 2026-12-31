<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('workshop_stocks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            //The section as the nest labels it - "150PFC", "200PFC SS316" - see WorkshopStock::normalise
            $table->string('section');
            $table->unsignedInteger('length_mm');
            $table->timestamps();

            $table->unique(['business_id', 'section', 'length_mm']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('workshop_stocks');
    }
};
