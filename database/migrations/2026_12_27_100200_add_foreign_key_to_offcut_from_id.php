<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make offcuts.offcut_from_id a real reference to offcuts.id.
     *
     * It was a signed integer with nothing behind it, so a deleted source offcut left its children
     * pointing at nothing and the certificate walk (Offcut::loadAncestry) just stopped there.
     *
     * nullOnDelete rather than restrict: the application's own bulk deletes (unwinding a batch, the
     * sandbox cleaner) remove whole sets of offcuts in one statement, parent and child together, and
     * a restricting self-reference makes that order-dependent. Whether a parent may be deleted at all
     * is already decided by the unwind gate, which refuses while a produced offcut has been consumed.
     *
     * Existing orphans are cut loose first (and logged), or the constraint could not be added.
     */
    public function up(): void
    {
        $orphans = DB::table('offcuts')
            ->whereNotNull('offcut_from_id')
            ->whereNotIn('offcut_from_id', DB::table('offcuts')->select('id'))
            ->pluck('id');

        if ($orphans->isNotEmpty()) {
            Log::warning('Offcuts pointing at a source offcut that no longer exists were detached', [
                'offcut_ids' => $orphans->all(),
            ]);

            DB::table('offcuts')->whereIn('id', $orphans->all())->update(['offcut_from_id' => null]);
        }

        Schema::table('offcuts', function (Blueprint $table) {
            $table->unsignedBigInteger('offcut_from_id')->nullable()->change();
        });

        Schema::table('offcuts', function (Blueprint $table) {
            $table->foreign('offcut_from_id')->references('id')->on('offcuts')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('offcuts', function (Blueprint $table) {
            $table->dropForeign(['offcut_from_id']);
        });
    }
};
