<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Whose test mode made these.
     *
     * Projects and batches already carry it. Three more tables hold things a test-mode action writes
     * that the cleaner could not otherwise tell from live work: the upload that was accepted (its row
     * outlives the project, project_id is nullOnDelete), the template-learning attempt a failed test
     * upload leaves behind, and the change log.
     *
     * The change log is stamped, never scoped or deleted: it is append-only, and an auditor is entitled
     * to see everything that was ever written. Stamping lets them tell a test project from a real one.
     */
    public function up(): void
    {
        foreach (['upload_imports', 'template_learning_attempts', 'record_changes'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->foreignId('sandbox_user_id')->nullable()->constrained('users');
            });
        }
    }

    public function down(): void
    {
        foreach (['upload_imports', 'template_learning_attempts', 'record_changes'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropForeign(['sandbox_user_id']);
                $table->dropColumn('sandbox_user_id');
            });
        }
    }
};
