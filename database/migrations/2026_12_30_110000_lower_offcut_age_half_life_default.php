<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A remnant halves in value every 180 days, not 365 - see App\Services\NestingCostModel.
     *
     * Only a business still on the old default is moved; a figure set deliberately is left alone.
     */
    public function up(): void
    {
        Schema::table('businesses', function (Blueprint $table) {
            $table->unsignedInteger('offcut_age_half_life_days')->default(180)->change();
        });

        DB::table('businesses')->where('offcut_age_half_life_days', 365)->update(['offcut_age_half_life_days' => 180]);
    }

    public function down(): void
    {
        Schema::table('businesses', function (Blueprint $table) {
            $table->unsignedInteger('offcut_age_half_life_days')->default(365)->change();
        });

        DB::table('businesses')->where('offcut_age_half_life_days', 180)->update(['offcut_age_half_life_days' => 365]);
    }
};
