<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /*
     * A new business is in Australia until it says otherwise, so its deadlines step over national
     * public holidays from the first day. Region stays empty: national holidays only, until a state
     * is chosen on the profile page.
     *
     * Only the default changes. Businesses that already exist keep whatever they have, which for
     * most is nothing - weekends only - until somebody sets a country.
     */
    public function up(): void
    {
        Schema::table('businesses', function (Blueprint $table) {
            $table->string('country', 8)->nullable()->default('au')->change();
        });
    }

    public function down(): void
    {
        Schema::table('businesses', function (Blueprint $table) {
            $table->string('country', 8)->nullable()->default(null)->change();
        });
    }
};
