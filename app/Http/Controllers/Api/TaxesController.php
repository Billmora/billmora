<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\TaxResource;
use App\Models\Tax;
use Illuminate\Http\Request;

class TaxesController extends Controller
{
    /**
     * Display a paginated listing of tax rules.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Resources\Json\AnonymousResourceCollection
     */
    public function index(Request $request)
    {
        $perPage = min(max((int) $request->input('per_page', 15), 1), 100);

        $taxes = Tax::query()
            ->when($request->country, fn ($q, $country) => $q->where('country', $country))
            ->when($request->search, fn ($q, $search) => $q->where('name', 'like', "%{$search}%"))
            ->orderBy('name')
            ->paginate($perPage);

        return TaxResource::collection($taxes);
    }

    /**
     * Display the specified tax rule.
     *
     * @param  \App\Models\Tax  $tax
     * @return \App\Http\Resources\TaxResource
     */
    public function show(Tax $tax)
    {
        return new TaxResource($tax);
    }
}
