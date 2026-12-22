<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What the file said, so the same file is not imported into a project twice.
     *
     * Uploads are cumulative by design - a job's steel arrives over several files - which is
     * exactly why an upload pressed twice is not caught by anything: every row of the second copy
     * is a valid row, and the project quietly asks for twice the steel. Null for everything uploaded
     * before this, which is never compared against.
     */
    public function up(): void
    {
        Schema::table('material_list_files', function (Blueprint $table) {
            $table->string('content_hash', 64)->nullable()->after('size_bytes');
            $table->index(['project_id', 'content_hash']);
        });
    }

    public function down(): void
    {
        Schema::table('material_list_files', function (Blueprint $table) {
            $table->dropIndex(['project_id', 'content_hash']);
            $table->dropColumn('content_hash');
        });
    }
};
