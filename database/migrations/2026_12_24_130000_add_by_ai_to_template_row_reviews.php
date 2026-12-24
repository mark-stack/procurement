<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('template_row_reviews', function (Blueprint $table) {
            //A verdict the auto review gave, which a person has not yet confirmed or overruled
            $table->boolean('by_ai')->default(false)->after('comment');
        });
    }

    public function down(): void
    {
        Schema::table('template_row_reviews', function (Blueprint $table) {
            $table->dropColumn('by_ai');
        });
    }
};
