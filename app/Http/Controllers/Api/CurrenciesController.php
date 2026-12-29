<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\CurrencyResource;
use App\Models\Currency;
use Illuminate\Http\Request;

class CurrenciesController extends Controller
{
    /**
     * Display a paginated listing of currencies.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Resources\Json\AnonymousResourceCollection
     */
    public function index(Request $request)
    {
        $perPage = min(max((int) $request->input('per_page', 15), 1), 100);

        $currencies = Currency::query()
            ->when($request->search, fn ($q, $search) => $q->where('code', 'like', "%{$search}%"))
            ->orderByDesc('is_default')
            ->orderBy('code')
            ->paginate($perPage);

        return CurrencyResource::collection($currencies);
    }

    /**
     * Display the specified currency.
     *
     * @param  \App\Models\Currency  $currency
     * @return \App\Http\Resources\CurrencyResource
     */
    public function show(Currency $currency)
    {
        return new CurrencyResource($currency);
    }
}
