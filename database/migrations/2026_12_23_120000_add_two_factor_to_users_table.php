<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Two-factor sign-in, required of the platform admin.
     *
     * The secret and the recovery codes are stored encrypted (see the casts on User) and never leave
     * the server after setup. two_factor_confirmed_at is what says it is switched on: a secret that
     * was generated but never proved with a code does not protect anything and must not lock anyone
     * out. last_step is the 30-second window the last accepted code came from, so a code that has
     * been used - or that somebody watched being typed - cannot be used a second time.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->text('two_factor_secret')->nullable();
            $table->text('two_factor_recovery_codes')->nullable();
            $table->timestamp('two_factor_confirmed_at')->nullable();
            $table->unsignedBigInteger('two_factor_last_step')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['two_factor_secret', 'two_factor_recovery_codes', 'two_factor_confirmed_at', 'two_factor_last_step']);
        });
    }
};
