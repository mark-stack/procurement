<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One row per re-run of a template's sample after a fix. The history is the evidence that "100%"
     * was reached by the code changing and not by somebody editing verdicts: the code version each
     * round ran against, and how many units it had to judge again.
     */
    public function up(): void
    {
        Schema::create('template_review_rounds', function (Blueprint $table) {
            $table->id();
            $table->foreignId('template_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('number');
            $table->unsignedInteger('units');
            $table->unsignedInteger('correct');
            $table->unsignedInteger('incorrect');
            //No verdict at the end of the round: the model was unavailable or the sheet needs a second press
            $table->unsignedInteger('unjudged');
            //Units whose reading changed, or that were incorrect, and so were judged again
            $table->unsignedInteger('rejudged');
            $table->string('code_ref', 64)->nullable();
            $table->text('error')->nullable();
            $table->foreignId('run_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['template_id', 'number']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('template_review_rounds');
    }
};
