<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * The same bytes cannot be uploaded to one project twice - the importer says so before it reads
 * anything - but that check and the write that records the file are two steps, and two uploads in
 * flight at once could both pass the first. The index makes the second one fail instead.
 *
 * Rows already in breach (older than the check) are left alone, and the index is not added over
 * them: a migration must not fail a deploy, and it must not delete a customer's record to succeed.
 * Null hashes are unaffected - a unique index allows any number of them.
 */
return new class extends Migration
{
    public function up(): void
    {
        $clashes = DB::table('material_list_files')
            ->select('project_id', 'content_hash')
            ->whereNotNull('content_hash')
            ->groupBy('project_id', 'content_hash')
            ->havingRaw('count(*) > 1')
            ->exists();

        if ($clashes) {
            logger()->warning('material_list_files has repeated hashes within a project; the unique index was not added.');

            return;
        }

        Schema::table('material_list_files', function (Blueprint $table) {
            $table->unique(['project_id', 'content_hash'], 'material_list_files_project_hash_unique');
        });
    }

    public function down(): void
    {
        if (Schema::hasIndex('material_list_files', 'material_list_files_project_hash_unique')) {
            Schema::table('material_list_files', function (Blueprint $table) {
                $table->dropUnique('material_list_files_project_hash_unique');
            });
        }
    }
};
