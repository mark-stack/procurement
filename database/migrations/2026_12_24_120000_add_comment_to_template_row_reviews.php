<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('template_row_reviews', function (Blueprint $table) {
            //Why an incorrect verdict was given, for whoever fixes the code
            $table->text('comment')->nullable()->after('matched_label');
        });
    }

    public function down(): void
    {
        Schema::table('template_row_reviews', function (Blueprint $table) {
            $table->dropColumn('comment');
        });
    }
};
