<?php

namespace App\Http\Controllers;

use App\Http\Requests\UpdateNestingSettingsRequest;
use App\Models\Business;
use App\Models\RecordChange;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\RedirectResponse;

/**
 * Write one business's nesting figures.
 *
 * Saved from /profile, where the form moved from the admin nesting-algorithm page - which still
 * explains what each of these buys, and now only reads them. Any member of the business may save
 * them, as with BusinessPreferencesController. See UpdateNestingSettingsRequest for why writing
 * them is safe at any time, and for the one constraint between two of them that is refused rather
 * than reported.
 */
class NestingSettingsController extends Controller
{
    public function __invoke(UpdateNestingSettingsRequest $request): RedirectResponse
    {
        /*
         * The signed-in user's own business, and no id from the request anywhere - so there is no
         * other business's figures this route can be pointed at.
         */
        $own = $request->user()->business;

        abort_if(! $own instanceof Business, 403);

        $business = $own;

        /*
         * Under a row lock, so the version check and the write are one step: two saves arriving
         * together cannot both pass the check and the second one overwrite the first.
         */
        return DB::transaction(function () use ($request, $business): RedirectResponse {
            $business = Business::query()->lockForUpdate()->findOrFail($business->getKey());

            if (! hash_equals(UpdateNestingSettingsRequest::versionOf($business), (string) $request->input('settings_version'))) {
                return back()->withErrors([
                    'settings_version' => 'Somebody else changed these figures after you opened this page. Nothing was saved - reload to see theirs, then make your change again.',
                ]);
            }

            $business->fill($request->settings());

            if (! $business->isDirty()) {
                return back()->with('nesting', [
                    'ok' => true,
                    'message' => 'Nothing changed.',
                ]);
            }

            /*
             * Named in the message rather than counted. These settings are edited one or two at a time
             * in response to a question somebody has asked about the nest - "why is it binning these" -
             * and knowing which two moved is most of the answer when the next person asks.
             */
            $changed = array_keys($business->getDirty());

            //Before the save, while the originals are still the old figures
            $changes = [];
            foreach ($changed as $column) {
                $changes[$column] = [$business->getRawOriginal($column), $business->getAttributes()[$column] ?? null];
            }

            $business->save();

            /*
             * Written down: a setting decides the next nest's plan, and "who set freight to nothing,
             * and when" has to have an answer. Written here rather than by RecordsChanges on Business,
             * which would also log every billing save on the same row.
             */
            RecordChange::create([
                'record_type' => $business->getMorphClass(),
                'record_id' => $business->getKey(),
                'event' => RecordChange::UPDATED,
                'changes' => $changes,
                'user_id' => Auth::id(),
                'impersonator_user_id' => $request->hasSession() && is_numeric($request->session()->get('impersonator_id'))
                    ? (int) $request->session()->get('impersonator_id') : null,
                'business_id' => $business->getKey(),
                'created_at' => now(),
                'sandbox_user_id' => \App\Sandbox\Sandbox::ownerId(),
            ]);

            return back()->with('nesting', [
                'ok' => true,
                'message' => sprintf(
                    'Saved %s. Nests from here on use the new figures; everything already nested keeps the figures it was run on.',
                    implode(', ', array_map(fn (string $column): string => str_replace('_', ' ', $column), $changed)),
                ),
            ]);
        });
    }
}
