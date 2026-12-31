<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /*
     * Null means nobody has said what the workshop holds. Left null for every existing business on
     * purpose: each is asked once, because until it answers its material order cannot leave out
     * steel it already has.
     */
    public function up(): void
    {
        Schema::table('businesses', function (Blueprint $table) {
            $table->timestamp('workshop_stock_answered_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('businesses', function (Blueprint $table) {
            $table->dropColumn('workshop_stock_answered_at');
        });
    }
};
