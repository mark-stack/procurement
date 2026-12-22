<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Who a job is for. Held per business rather than per project manager, so a client one manager has
 * typed is offered to every colleague - the same customer is not spelled four ways across a shop.
 * A project's client is optional: nobody is made to invent one for an old job.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('clients', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->string('name', 120);
            $table->timestamps();

            $table->unique(['business_id', 'name']);
        });

        Schema::table('projects', function (Blueprint $table) {
            //A client is never deleted out from under a job - the job simply loses the label
            $table->foreignId('client_id')->nullable()->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('projects', function (Blueprint $table) {
            $table->dropConstrainedForeignId('client_id');
        });

        Schema::dropIfExists('clients');
    }
};
