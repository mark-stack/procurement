<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Marking and recording a racked offcut is 3 minutes, not 6 - see App\Services\NestingCostModel.
     *
     * Only a business still sitting on the old default is moved: a figure anyone set for themselves is
     * left exactly as they set it.
     */
    public function up(): void
    {
        Schema::table('businesses', function (Blueprint $table) {
            $table->float('offcut_rack_base_minutes')->default(3.0)->change();
        });

        DB::table('businesses')->where('offcut_rack_base_minutes', 6.0)->update(['offcut_rack_base_minutes' => 3.0]);
    }

    public function down(): void
    {
        Schema::table('businesses', function (Blueprint $table) {
            $table->float('offcut_rack_base_minutes')->default(6.0)->change();
        });

        DB::table('businesses')->where('offcut_rack_base_minutes', 3.0)->update(['offcut_rack_base_minutes' => 6.0]);
    }
};
