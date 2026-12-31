<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What batching several projects together saved against nesting each alone, written down.
     *
     * Services\BatchingSaving works the figure out; these columns keep it, at the Steel price of the
     * day, so a year-to-date total is a sum of what was true when each batch was nested and does not
     * move when the price does. batching_measured_at is what tells "measured, saved nothing" (zeros)
     * from "never measured" (null) - a single-project batch is never measured at all.
     */
    public function up(): void
    {
        Schema::table('batch_measurements', function (Blueprint $table) {
            $table->timestamp('batching_measured_at')->nullable();
            $table->unsignedSmallInteger('batching_projects')->nullable();
            $table->decimal('batching_separate_yield', 5, 1)->nullable();
            $table->bigInteger('batching_saved_mm')->nullable();
            $table->integer('batching_saved_kg')->nullable();
            $table->decimal('batching_saved_cost', 12, 2)->nullable();
            $table->decimal('batching_price_per_tonne', 10, 2)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('batch_measurements', function (Blueprint $table) {
            $table->dropColumn([
                'batching_measured_at', 'batching_projects', 'batching_separate_yield',
                'batching_saved_mm', 'batching_saved_kg', 'batching_saved_cost', 'batching_price_per_tonne',
            ]);
        });
    }
};
