<?php

namespace Plugins\Modules\Affiliate\Http\Controllers\Client;

use App\Http\Controllers\Controller;
use App\Models\Plugin;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Plugins\Modules\Affiliate\Models\AffiliateMember;
use Plugins\Modules\Affiliate\Models\AffiliateWithdrawal;

class WithdrawalController extends Controller
{
    /**
     * Submit a withdrawal request.
     */
    public function store(Request $request)
    {
        $member = AffiliateMember::where('user_id', Auth::id())
            ->where('status', 'active')
            ->first();

        if (!$member) {
            return redirect()->back()->with('error', 'You are not an active affiliate member.');
        }

        // Get minimum withdrawal from plugin config
        $plugin = Plugin::where('type', 'module')
            ->where('provider', 'Affiliate')
            ->where('is_active', true)
            ->first();

        $minWithdrawal = (float) data_get($plugin?->config, 'min_withdrawal', 50000);

        $validated = $request->validate([
            'amount'  => ['required', 'numeric', 'gt:0', 'min:' . $minWithdrawal],
            'method'  => ['required', 'string', 'max:255'],
            'detail'  => ['nullable', 'string', 'max:2000'],
        ]);

        $error = DB::transaction(function () use ($member, $validated) {
            $lockedMember = AffiliateMember::whereKey($member->id)
                ->where('status', 'active')
                ->lockForUpdate()
                ->first();

            if (!$lockedMember) {
                return 'You are not an active affiliate member.';
            }

            if ((float) $validated['amount'] > (float) $lockedMember->balance) {
                return 'Withdrawal amount exceeds your available balance.';
            }

            if (AffiliateWithdrawal::where('affiliate_member_id', $lockedMember->id)->pending()->exists()) {
                return 'You already have a pending withdrawal request.';
            }

            AffiliateWithdrawal::create([
                'affiliate_member_id' => $lockedMember->id,
                'amount'              => $validated['amount'],
                'currency'            => \App\Models\Currency::where('is_default', true)->value('code'),
                'method'              => $validated['method'],
                'detail'              => $validated['detail'] ?? null,
            ]);

            return null;
        });

        if ($error !== null) {
            return redirect()->back()->with('error', $error);
        }

        return redirect()->back()->with('success', 'Withdrawal request submitted. Please wait for admin approval.');
    }
}
