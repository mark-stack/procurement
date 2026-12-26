<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A cut is written when the nest is saved, so it records the plan. When the saw does something
     * else - the part came off a different bar, off an offcut instead of new steel - the row has to
     * be corrected, and the plan has to stay readable.
     *
     * planned_* keep what the nest said the first time a cut is moved. The log is append-only and has
     * no foreign keys, like offcut_removal_events: it must outlive the cut, the batch and the user.
     */
    public function up(): void
    {
        Schema::table('cuts', function (Blueprint $table) {
            $table->unsignedBigInteger('planned_bar_id')->nullable()->after('offcut_id');
            $table->unsignedBigInteger('planned_offcut_id')->nullable()->after('planned_bar_id');
            $table->string('deviation_reason')->nullable()->after('planned_offcut_id');
            $table->unsignedBigInteger('deviated_by_user_id')->nullable()->after('deviation_reason');
            $table->timestamp('deviated_at')->nullable()->after('deviated_by_user_id');
        });

        Schema::create('cut_deviation_events', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('cut_id')->index();
            $table->unsignedBigInteger('piece_id')->nullable()->index();
            $table->unsignedBigInteger('batch_id')->nullable()->index();
            $table->unsignedBigInteger('from_bar_id')->nullable();
            $table->unsignedBigInteger('from_offcut_id')->nullable();
            $table->unsignedBigInteger('to_bar_id')->nullable();
            $table->unsignedBigInteger('to_offcut_id')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('reason');
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cut_deviation_events');

        Schema::table('cuts', function (Blueprint $table) {
            $table->dropColumn(['planned_bar_id', 'planned_offcut_id', 'deviation_reason', 'deviated_by_user_id', 'deviated_at']);
        });
    }
};
