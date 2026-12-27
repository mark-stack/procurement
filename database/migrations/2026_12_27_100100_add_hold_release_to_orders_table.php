<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Who released a nonconforming delivery's offcuts into inventory, and when.
     *
     * The receipt itself is a record and is never edited; this is the separate, attributable decision
     * that the steel is usable after all (replacement arrived, or the fault was accepted).
     */
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->timestamp('receipt_hold_released_at')->nullable();
            $table->unsignedBigInteger('receipt_hold_released_by_user_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn(['receipt_hold_released_at', 'receipt_hold_released_by_user_id']);
        });
    }
};
