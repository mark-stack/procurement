<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /*
     * Where a business is, so its lead times can step over public holidays as well as weekends.
     *
     * country is the holidays package's code (mostly ISO, but 'gb-eng' and the like) and region a state or province code where the country has them
     * (see App\Support\WorkingCalendar). Both are nullable: no country means weekends only, which is
     * what every business had before these columns, so nothing changes until somebody sets one.
     */
    public function up(): void
    {
        Schema::table('businesses', function (Blueprint $table) {
            $table->string('country', 8)->nullable();
            $table->string('region', 10)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('businesses', function (Blueprint $table) {
            $table->dropColumn(['country', 'region']);
        });
    }
};
