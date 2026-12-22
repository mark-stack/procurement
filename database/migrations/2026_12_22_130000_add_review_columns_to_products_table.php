<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Which catalogue rows a customer's upload added, and whether a person has looked at them yet.
     *
     * Two columns rather than one because "unreviewed" cannot be null: all of the 1,100-odd rows the
     * catalogue already holds have no review date and are not unreviewed, they were authored by hand.
     * So a row is awaiting review when it was proposed (proposed_at) and has not been signed off
     * (reviewed_at) - and everything that existed before this is neither.
     *
     * Deliberately not in ProductRules::EDITABLE: the form and the JSON import must not be able to
     * write them, which is also why a full export and import still round-trips unchanged.
     */
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->timestamp('proposed_at')->nullable()->after('deprecated');
            //The upload that first asked for it, kept when the project goes so the row still says why it exists
            $table->foreignId('proposed_from_project_id')->nullable()->after('proposed_at')
                ->constrained('projects')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable()->after('proposed_from_project_id');
            $table->foreignId('reviewed_by')->nullable()->after('reviewed_at')
                ->constrained('users')->nullOnDelete();

            $table->index(['proposed_at', 'reviewed_at']);
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropIndex(['proposed_at', 'reviewed_at']);
            $table->dropConstrainedForeignId('reviewed_by');
            $table->dropConstrainedForeignId('proposed_from_project_id');
            $table->dropColumn(['proposed_at', 'reviewed_at']);
        });
    }
};
