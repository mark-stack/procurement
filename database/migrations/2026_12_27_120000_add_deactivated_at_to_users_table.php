<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * A way to take a person out of a business without deleting them.
 *
 * Membership is an email domain and there was no way back from it: a leaver whose mailbox still
 * exists kept the whole board and the billing portal, and could not delete their own account while it
 * owned a project. Their work has to stay - it is the business's record - so this is a flag the admin
 * sets, not a delete. Null means active, as with membership_pending_since.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('deactivated_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('deactivated_at');
        });
    }
};
