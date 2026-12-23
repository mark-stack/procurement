<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * An email domain decides which business an account joins, and the only thing checking that a
 * domain is a company rather than an obscure free mail service was a hand-kept denylist.
 *
 * So a domain now has to be approved by an admin before a SECOND person can join it:
 *
 *  - businesses.domain_approved_at / domain_rejected_at: the admin's decision about the domain.
 *  - users.membership_pending_since: set on someone who registered into a business whose domain is
 *    not yet approved. Null is the ordinary state - a founder, or anyone joining an approved domain -
 *    which is why this is a "pending" marker and not an "approved" one: every account that exists
 *    today, and every row a test or seeder writes, is already a member.
 *
 * Every existing business is grandfathered as approved; none of them joined under this rule.
 *
 * businesses.domain also becomes unique. It never was, so two people registering at the same moment
 * could each create "their" business for one company, and neither would see the other's work.
 * Duplicates that already exist are a decision about whose data survives, so the migration refuses
 * to guess and says which domains they are.
 */
return new class extends Migration
{
    public function up(): void
    {
        $duplicates = DB::table('businesses')
            ->select('domain', DB::raw('count(*) as total'))
            ->groupBy('domain')
            ->having('total', '>', 1)
            ->pluck('total', 'domain');

        if ($duplicates->isNotEmpty()) {
            throw new RuntimeException(
                'More than one business shares a domain, so the domain cannot be made unique: '
                .$duplicates->map(fn ($total, $domain) => "{$domain} ({$total})")->implode(', ')
                .'. Merge or rename them by hand, then run this migration again.'
            );
        }

        Schema::table('businesses', function (Blueprint $table) {
            $table->timestamp('domain_approved_at')->nullable()->after('domain');
            $table->timestamp('domain_rejected_at')->nullable()->after('domain_approved_at');
            $table->unique('domain');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('membership_pending_since')->nullable()->after('business_id');
        });

        DB::table('businesses')->update(['domain_approved_at' => now()]);
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('membership_pending_since');
        });

        Schema::table('businesses', function (Blueprint $table) {
            $table->dropUnique(['domain']);
            $table->dropColumn(['domain_approved_at', 'domain_rejected_at']);
        });
    }
};
