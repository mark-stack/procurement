<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('template_row_reviews', function (Blueprint $table) {
            $table->id();
            $table->foreignId('template_id')->constrained()->cascadeOnDelete();
            //Row number in the uploaded sheet, counted from one
            $table->unsignedInteger('sheet_row');
            $table->string('verdict', 16);
            //What the importer said at the time, so the incorrect list still reads after the code is fixed and the rows re-imported
            $table->text('description')->nullable();
            $table->string('matched_label')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['template_id', 'sheet_row']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('template_row_reviews');
    }
};
