<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Take a person out of their business, or put them back.
 *
 * Deactivating signs them out everywhere, refuses their next login and removes them from the
 * colleague pickers. Their projects stay exactly where they are - those are the business's record - so
 * a project they managed keeps them as its manager until an admin reactivates them or it is finished.
 */
class AdminUserActivationController extends Controller
{
    public function deactivate(Request $request, User $user): RedirectResponse
    {
        if ($user->isAdmin() || $user->is($request->user())) {
            return back()->with('warning', 'An admin account cannot be deactivated here.');
        }

        $user->forceFill(['deactivated_at' => now(), 'remember_token' => null])->save();

        //Every session they hold, not only the next request's
        if (config('session.driver') === 'database') {
            DB::table(config('session.table', 'sessions'))->where('user_id', $user->id)->delete();
        }

        Log::info('User deactivated', ['admin_id' => $request->user()->id, 'user_id' => $user->id]);

        return back();
    }

    public function reactivate(Request $request, User $user): RedirectResponse
    {
        $user->forceFill(['deactivated_at' => null])->save();

        Log::info('User reactivated', ['admin_id' => $request->user()->id, 'user_id' => $user->id]);

        return back();
    }
}
