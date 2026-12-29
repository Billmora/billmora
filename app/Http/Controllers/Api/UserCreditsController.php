<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\UserCreditResource;
use App\Models\Currency;
use App\Models\User;
use App\Models\UserCredit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class UserCreditsController extends Controller
{
    /**
     * Display all credit wallets for the specified user.
     *
     * @param  \App\Models\User  $user
     * @return \Illuminate\Http\Resources\Json\AnonymousResourceCollection
     */
    public function index(User $user)
    {
        $credits = $user->credits()->orderBy('currency')->get();

        return UserCreditResource::collection($credits);
    }

    /**
     * Set the credit balance for the specified user and currency.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \App\Models\User  $user
     * @param  string  $currency
     * @return \App\Http\Resources\UserCreditResource|\Illuminate\Http\JsonResponse
     */
    public function update(Request $request, User $user, string $currency)
    {
        $currencyModel = Currency::where('code', strtoupper($currency))->first();

        if (!$currencyModel) {
            return response()->json(['message' => 'Currency not found.'], 404);
        }

        $validated = $request->validate([
            'balance' => ['required', 'numeric', 'min:0'],
        ]);

        $credit = DB::transaction(function () use ($user, $currencyModel, $validated) {
            $wallet = $user->credits()->firstOrCreate(['currency' => $currencyModel->code]);
            $lockedWallet = UserCredit::whereKey($wallet->id)->lockForUpdate()->first();
            $lockedWallet->balance = $validated['balance'];
            $lockedWallet->save();

            return $lockedWallet;
        });

        return new UserCreditResource($credit);
    }
}
