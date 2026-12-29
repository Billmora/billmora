<?php

namespace Plugins\Modules\Affiliate\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Traits\AuditsSystem;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Plugins\Modules\Affiliate\Models\AffiliateMember;
use Plugins\Modules\Affiliate\Models\AffiliateWithdrawal;

class WithdrawalController extends Controller
{
    use AuditsSystem;

    /**
     * Display a listing of withdrawal requests.
     */
    public function index(Request $request)
    {
        $status = $request->query('status');

        $withdrawals = AffiliateWithdrawal::with('member.user')
            ->when($status, fn($q) => $q->where('status', $status))
            ->orderByDesc('created_at')
            ->paginate(15)
            ->withQueryString();

        return view('module.affiliate::admin.withdrawals', compact('withdrawals'));
    }

    /**
     * Approve a withdrawal request and deduct balance.
     */
    public function approve(AffiliateWithdrawal $withdrawal)
    {
        $error = DB::transaction(function () use ($withdrawal) {
            $lockedWithdrawal = AffiliateWithdrawal::whereKey($withdrawal->id)->lockForUpdate()->first();

            if (!$lockedWithdrawal || $lockedWithdrawal->status !== 'pending') {
                return 'Withdrawal is not pending.';
            }

            $member = AffiliateMember::whereKey($lockedWithdrawal->affiliate_member_id)->lockForUpdate()->first();

            if (!$member || (float) $member->balance < (float) $lockedWithdrawal->amount) {
                return 'Insufficient affiliate balance.';
            }

            $member->decrement('balance', $lockedWithdrawal->amount);

            $lockedWithdrawal->update([
                'status'       => 'approved',
                'processed_at' => now(),
            ]);

            $this->recordCreate('module.affiliate.withdrawal.approved', $lockedWithdrawal->toArray());

            return null;
        });

        if ($error !== null) {
            return redirect()->back()->with('error', $error);
        }

        return redirect()->back()->with('success', 'Withdrawal approved and balance deducted.');
    }

    /**
     * Reject a withdrawal request.
     */
    public function reject(Request $request, AffiliateWithdrawal $withdrawal)
    {
        $validated = $request->validate([
            'note' => ['nullable', 'string', 'max:1000'],
        ]);

        $rejected = DB::transaction(function () use ($withdrawal, $validated) {
            $lockedWithdrawal = AffiliateWithdrawal::whereKey($withdrawal->id)->lockForUpdate()->first();

            if (!$lockedWithdrawal || $lockedWithdrawal->status !== 'pending') {
                return false;
            }

            $lockedWithdrawal->update([
                'status'       => 'rejected',
                'note'         => $validated['note'] ?? null,
                'processed_at' => now(),
            ]);

            $this->recordCreate('module.affiliate.withdrawal.rejected', $lockedWithdrawal->toArray());

            return true;
        });

        if (!$rejected) {
            return redirect()->back()->with('error', 'Withdrawal is not pending.');
        }

        return redirect()->back()->with('success', 'Withdrawal has been rejected.');
    }
}
