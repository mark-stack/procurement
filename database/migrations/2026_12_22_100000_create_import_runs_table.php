<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What one table of one upload did: rows read, rows kept, and where every other row went.
     *
     * Until now the answer to "how much of that file imported?" was only recoverable by counting a
     * project's rows by hand, and the answer to "has this template started reading less than it
     * used to?" was not recoverable at all. One row per detected table, so a sheet with three bands
     * is three runs and a template's history is its own.
     */
    public function up(): void
    {
        Schema::create('import_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->foreignId('material_list_file_id')->nullable()->constrained()->nullOnDelete();

            //Not a foreign key: a deleted template does not take the evidence of what it read with it
            $table->unsignedBigInteger('template_id')->nullable()->index();

            $table->unsignedInteger('rows_seen')->default(0);
            $table->unsignedInteger('rows_imported')->default(0);
            $table->unsignedInteger('rows_unclassified')->default(0);
            $table->unsignedInteger('rows_not_found')->default(0);
            $table->unsignedInteger('rows_other_plan')->default(0);
            $table->unsignedInteger('rows_could_not_be_read')->default(0);
            //Lines below the table that look like steel, and lines inside it with a length and no description
            $table->unsignedInteger('rows_possibly_missed')->default(0);
            $table->unsignedInteger('rows_no_description')->default(0);

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('import_runs');
    }
};
