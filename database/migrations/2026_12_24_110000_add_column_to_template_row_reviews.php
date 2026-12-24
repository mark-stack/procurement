<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('template_row_reviews', function (Blueprint $table) {
            //-1 is a verdict on the whole row; zero upward is one column of the heading row
            if (! Schema::hasColumn('template_row_reviews', 'column_index')) {
                $table->smallInteger('column_index')->default(-1)->after('sheet_row');
            }
            //The new key goes in first: the template foreign key needs an index to stand on while the old one comes out
            $table->unique(['template_id', 'sheet_row', 'column_index']);
        });

        Schema::table('template_row_reviews', function (Blueprint $table) {
            $table->dropUnique(['template_id', 'sheet_row']);
        });
    }

    public function down(): void
    {
        Schema::table('template_row_reviews', function (Blueprint $table) {
            $table->unique(['template_id', 'sheet_row']);
        });

        Schema::table('template_row_reviews', function (Blueprint $table) {
            $table->dropUnique(['template_id', 'sheet_row', 'column_index']);
            $table->dropColumn('column_index');
        });
    }
};
