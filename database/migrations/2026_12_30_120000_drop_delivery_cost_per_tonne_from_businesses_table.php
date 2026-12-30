<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Freight is a flat fee per delivery (delivery_cost_per_order), not a rate per tonne.
     *
     * A truck costs what it costs whatever is on it, so a per-tonne rate only ever approximated the fee by
     * guessing a load, and the two settings together double-counted delivery. A merchant's cost_overrides
     * may still carry a delivery_cost_per_tonne key; SupplierGroupCosts::normalise() ignores keys it does
     * not know, so none has to be scrubbed.
     */
    public function up(): void
    {
        Schema::table('businesses', function (Blueprint $table) {
            $table->dropColumn('delivery_cost_per_tonne');
        });
    }

    public function down(): void
    {
        Schema::table('businesses', function (Blueprint $table) {
            $table->decimal('delivery_cost_per_tonne', 10, 2)->default(0.00)->after('material_cost_per_tonne');
        });
    }
};
