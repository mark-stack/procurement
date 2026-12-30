<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The mass term for putting a leftover on the rack, apart from every other move.
     *
     * move_minutes_per_tonne (15) is what a crane lift costs, and it is right for fetching a piece,
     * receiving a bar and taking one to the saw. Storing a remnant is different: a piece that is not
     * stored is scrapped, and scrapping a heavy piece still needs the crane, only with less care about
     * where it lands. So the weight only costs the ADDITIONAL effort of storing over scrapping it -
     * 5 minutes per tonne, a third of a full move.
     *
     * Existing businesses take the new default: the column is new, so nobody has set it for themselves.
     */
    public function up(): void
    {
        Schema::table('businesses', function (Blueprint $table) {
            $table->float('offcut_store_minutes_per_tonne')->default(5.0)->after('move_minutes_per_tonne');
        });
    }

    public function down(): void
    {
        Schema::table('businesses', function (Blueprint $table) {
            $table->dropColumn('offcut_store_minutes_per_tonne');
        });
    }
};
