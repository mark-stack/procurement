<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One upload of material lists, from the moment it was accepted to the moment somebody can be told
     * what came of it.
     *
     * Importing used to happen inside the request, and a customer's first spreadsheet can mean two
     * calls to a model and a full extraction - minutes, against a web server that gives up in one.
     * The request now only accepts the files and says "importing"; this row is what the page asks
     * about until there is an answer.
     */
    public function up(): void
    {
        Schema::create('upload_imports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            //Null once a new project that imported nothing has been discarded, which is the point of it
            $table->foreignId('project_id')->nullable()->constrained()->nullOnDelete();

            //new_project: create the job from these lists; add_materials: put them on an existing one
            $table->string('kind', 20);
            //queued -> running -> finished
            $table->string('status', 20)->default('queued')->index();
            //For a finished one: did something import, and what to say if the answer is not "yes"
            $table->boolean('succeeded')->nullable();
            $table->text('message')->nullable();

            //Where the lists were kept for the worker: [{path, name, mime}]
            $table->json('files');
            //The finished job whose name this one took, to be retired when this one has earned it
            $table->unsignedBigInteger('retires_project_id')->nullable();

            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('upload_imports');
    }
};
