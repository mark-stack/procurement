<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /*
     * What an admin needs to finish a customer's upload for them.
     *
     * A failed upload deletes the project it was creating, so that the name can be retried - and
     * with it the name, the dates and who the job was for. Those are kept here, as a snapshot, so
     * the project can be created later exactly as the customer asked for it.
     *
     * released_*: the upload has been completed by an admin, into which project, and by whom.
     * A released attempt is also resolved; these say how.
     */
    public function up(): void
    {
        Schema::table('template_learning_attempts', function (Blueprint $table) {
            $table->json('project_details')->nullable()->after('project_id');

            $table->timestamp('released_at')->nullable();
            $table->foreignId('released_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('released_project_id')->nullable()->constrained('projects')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('template_learning_attempts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('released_project_id');
            $table->dropConstrainedForeignId('released_by_user_id');
            $table->dropColumn(['released_at', 'project_details']);
        });
    }
};
