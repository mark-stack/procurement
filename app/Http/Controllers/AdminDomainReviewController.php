<?php

namespace App\Http\Controllers;

use App\Models\Business;
use App\Services\DomainApproval;
use Illuminate\Http\RedirectResponse;

class AdminDomainReviewController extends Controller
{
    public function approve(Business $business, DomainApproval $approval): RedirectResponse
    {
        $released = $approval->approve($business);

        return back()->with('success', $business->domain.' approved'.(
            $released > 0 ? ' - '.$released.' held '.($released === 1 ? 'account is' : 'accounts are').' now in.' : '.'
        ));
    }

    public function reject(Business $business, DomainApproval $approval): RedirectResponse
    {
        $approval->reject($business);

        return back()->with('success', $business->domain.' rejected. Nobody else can register on it; anyone already held stays held.');
    }
}
