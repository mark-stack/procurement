<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Where a running import has got to, so the page waiting on it can say so rather than spin.
     */
    public function up(): void
    {
        Schema::table('upload_imports', function (Blueprint $table) {
            //reading | learning | importing | finishing - see UploadImport::STAGES
            $table->string('stage', 20)->nullable()->after('status');
            //Which file, in words: "Importing bom.xlsx (2 of 3)"
            $table->string('detail')->nullable()->after('stage');
        });
    }

    public function down(): void
    {
        Schema::table('upload_imports', function (Blueprint $table) {
            $table->dropColumn(['stage', 'detail']);
        });
    }
};
