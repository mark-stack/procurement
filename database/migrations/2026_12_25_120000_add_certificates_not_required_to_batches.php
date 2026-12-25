<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The supplier groups on a batch whose order list goes out without the "material certificates
     * required" line. Names, like ordered_supplier_groups, because a supplier group is computed
     * rather than stored. Null is the default: the line is on.
     */
    public function up(): void
    {
        Schema::table('batches', function (Blueprint $table) {
            $table->json('certificates_waived_groups')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('batches', function (Blueprint $table) {
            $table->dropColumn('certificates_waived_groups');
        });
    }
};
