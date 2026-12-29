<?php

namespace Plugins\Modules\Affiliate\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Traits\AuditsSystem;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Plugins\Modules\Affiliate\Models\AffiliateCommission;
use Plugins\Modules\Affiliate\Models\AffiliateMember;

class CommissionController extends Controller
{
    use AuditsSystem;

    /**
     * Display a listing of all commissions.
     */
    public function index(Request $request)
    {
        $status = $request->query('status');

        $commissions = AffiliateCommission::with(['member.user', 'referral.referredUser', 'invoice'])
            ->when($status, fn($q) => $q->where('status', $status))
            ->orderByDesc('created_at')
            ->paginate(15)
            ->withQueryString();

        return view('module.affiliate::admin.commissions', compact('commissions'));
    }

    /**
     * Approve a pending commission.
     */
    public function approve(AffiliateCommission $commission)
    {
        $approved = DB::transaction(function () use ($commission) {
            $lockedCommission = AffiliateCommission::whereKey($commission->id)->lockForUpdate()->first();

            if (!$lockedCommission || $lockedCommission->status !== 'pending') {
                return false;
            }

            $member = AffiliateMember::whereKey($lockedCommission->affiliate_member_id)->lockForUpdate()->first();

            if (!$member) {
                return false;
            }

            $lockedCommission->update(['status' => 'approved']);

            $member->increment('balance', $lockedCommission->amount);
            $member->increment('total_earned', $lockedCommission->amount);

            $this->recordCreate('module.affiliate.commission.approved', $lockedCommission->toArray());

            return true;
        });

        if (!$approved) {
            return redirect()->back()->with('error', 'Commission is not pending.');
        }

        return redirect()->back()->with('success', 'Commission approved and balance updated.');
    }

    /**
     * Reject a pending commission.
     */
    public function reject(AffiliateCommission $commission)
    {
        $rejected = DB::transaction(function () use ($commission) {
            $lockedCommission = AffiliateCommission::whereKey($commission->id)->lockForUpdate()->first();

            if (!$lockedCommission || $lockedCommission->status !== 'pending') {
                return false;
            }

            $lockedCommission->update(['status' => 'rejected']);

            $this->recordCreate('module.affiliate.commission.rejected', $lockedCommission->toArray());

            return true;
        });

        if (!$rejected) {
            return redirect()->back()->with('error', 'Commission is not pending.');
        }

        return redirect()->back()->with('success', 'Commission has been rejected.');
    }
}
