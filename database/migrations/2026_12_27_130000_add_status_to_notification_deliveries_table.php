<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The log only ever said "sent". A send that threw in the queue worker left no row at all, so an
     * admin could not tell an email that was never attempted from one the mailer refused.
     */
    public function up(): void
    {
        Schema::table('notification_deliveries', function (Blueprint $table) {
            $table->string('status', 16)->default('sent')->after('channel');
            $table->text('failure')->nullable()->after('subject');
        });
    }

    public function down(): void
    {
        Schema::table('notification_deliveries', function (Blueprint $table) {
            $table->dropColumn(['status', 'failure']);
        });
    }
};
