<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What a crowded rack costs, and what age does to a remnant's worth - see App\Services\NestingCostModel.
     *
     * Every racked piece was charged the same flat labour however many were already there, so a yard
     * holding 500 remnants of one section priced banking number 501 exactly as it priced number 1, and
     * nothing in the model ever pushed the rack back down. Finding a piece among 500 is not the same job
     * as finding it among 20.
     *
     *  - offcut_rack_comfortable_count: how many remnants of ONE section the yard can hold without
     *    searching. Rack labour and the labour of fetching a piece are multiplied by 1 + count / this,
     *    so the cost of keeping one more climbs as the rack fills. Zero turns the effect off.
     *  - offcut_age_half_life_days: a remnant that has sat for this long is carried at half its value,
     *    so old stock stops counting as an asset the nest is reluctant to spend. Zero turns it off.
     */
    public function up(): void
    {
        Schema::table('businesses', function (Blueprint $table) {
            $table->unsignedInteger('offcut_rack_comfortable_count')->default(40)->after('offcut_rack_base_minutes');
            $table->unsignedInteger('offcut_age_half_life_days')->default(365)->after('offcut_retention_cap');
        });
    }

    public function down(): void
    {
        Schema::table('businesses', function (Blueprint $table) {
            $table->dropColumn(['offcut_rack_comfortable_count', 'offcut_age_half_life_days']);
        });
    }
};
