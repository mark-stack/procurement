<?php

namespace App\Sandbox;

use App\Models\User;
use Illuminate\Support\Facades\Auth;

/**
 * Which set of data the current request is looking at: somebody's sandbox, or the live one.
 *
 * One answer, asked for in three places - the global scope that filters projects and batches, the
 * stamp put on new ones, and the banner. If they could disagree, a project created in test mode
 * would be filtered out of the very board it was created from.
 *
 * Read off the authenticated user, so anything running without one - the hourly notification
 * checks, the queue, artisan, a seeder - sees live data and only live data. That is deliberate:
 * nobody should be chased by email about a project they made up to see what the button did.
 */
class Sandbox
{
    private static bool $overridden = false;

    private static ?int $override = null;

    /**
     * The user whose test data is in scope, or null when the live data is.
     */
    public static function ownerId(): ?int
    {
        if (self::$overridden) {
            return self::$override;
        }

        $user = Auth::user();

        if (! $user instanceof User) {
            return null;
        }

        return $user->sandbox_mode ? $user->id : null;
    }

    /**
     * Run work as if this sandbox (or the live data, for null) were the one in scope.
     *
     * For the queue. A worker has no authenticated user, so it would see live rows only and a test
     * project's upload would be "not found" - and anything it wrote would be stamped live. A job
     * works out whose data it is about and runs inside this.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public static function runAs(?int $ownerId, callable $callback): mixed
    {
        [$was, $wasOverride] = [self::$overridden, self::$override];

        self::$overridden = true;
        self::$override = $ownerId;

        try {
            return $callback();
        } finally {
            [self::$overridden, self::$override] = [$was, $wasOverride];
        }
    }

    public static function isActive(): bool
    {
        return self::ownerId() !== null;
    }
}
