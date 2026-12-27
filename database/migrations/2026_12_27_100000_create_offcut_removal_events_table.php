<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * An append-only log of offcuts leaving and re-entering inventory by hand.
     *
     * Restoring an offcut clears the removal columns on the row, so without this a theft that was
     * "put back" leaves no trace. No foreign keys: the log outlives the offcut, its batch and the user.
     */
    public function up(): void
    {
        Schema::create('offcut_removal_events', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('offcut_id')->index();
            $table->string('unique_mark')->nullable();
            $table->unsignedBigInteger('business_id')->nullable()->index();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('action');
            $table->string('reason')->nullable();
            $table->string('note')->nullable();
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('offcut_removal_events');
    }
};
