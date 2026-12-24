<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A machine-written template is live as soon as it passes its test, but a customer may not close a
     * batch on rows it read until a person has reviewed the template, every failing row has been fixed
     * and a re-run has come back clean. released_at is the moment that became true.
     *
     * verified_at is the clean re-run (or a first review with nothing wrong); released_at is the
     * customer having been told and their lists re-read. They are separate so a verified template can
     * wait for its release without the gate lifting early.
     *
     * Every template that exists today is stamped released, as the provenance migration did for
     * reviewed_at: they are in use, so a gate that appeared overnight would stop customers mid-job.
     */
    public function up(): void
    {
        Schema::table('templates', function (Blueprint $table) {
            $table->timestamp('verified_at')->nullable()->after('reviewed_by_user_id');
            $table->timestamp('released_at')->nullable()->after('verified_at');
            $table->foreignId('released_by_user_id')->nullable()->after('released_at')
                ->constrained('users')->nullOnDelete();
        });

        DB::table('templates')->update(['verified_at' => now(), 'released_at' => now()]);
    }

    public function down(): void
    {
        Schema::table('templates', function (Blueprint $table) {
            $table->dropConstrainedForeignId('released_by_user_id');
            $table->dropColumn(['verified_at', 'released_at']);
        });
    }
};
