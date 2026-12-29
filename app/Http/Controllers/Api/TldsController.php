<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\TldPriceResource;
use App\Http\Resources\TldResource;
use App\Models\Tld;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class TldsController extends Controller
{
    /**
     * Display a paginated listing of TLDs.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function index(Request $request)
    {
        $perPage = min(max((int) $request->input('per_page', 15), 1), 100);

        $tlds = Tld::with(['plugin'])
            ->when($request->status, fn($q, $status) => $q->where('status', $status))
            ->when($request->search, fn($q, $search) => $q->where('tld', 'like', "%{$search}%"))
            ->latest()
            ->paginate($perPage);

        return TldResource::collection($tlds);
    }

    /**
     * Display the specified TLD.
     *
     * @param  \App\Models\Tld  $tld
     * @return \App\Http\Resources\TldResource
     */
    public function show(Tld $tld)
    {
        $tld->load(['plugin', 'prices']);

        return new TldResource($tld);
    }

    /**
     * Store a newly created TLD.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \App\Http\Resources\TldResource
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'tld'        => ['required', 'string', 'max:20', 'unique:tlds,tld'],
            'status'     => ['required', 'string', 'in:visible,hidden'],
            'plugin_id'  => ['nullable', 'integer', Rule::exists('plugins', 'id')->where(fn ($query) => $query->where('type', 'registrar'))],
            'min_years'  => ['required', 'integer', 'min:1'],
            'max_years'  => ['required', 'integer', 'min:1', 'gte:min_years'],
            'sort_order' => ['nullable', 'integer'],
        ]);

        $tld = Tld::create($validated);

        return (new TldResource($tld))
            ->response()
            ->setStatusCode(201);
    }

    /**
     * Update the specified TLD.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \App\Models\Tld  $tld
     * @return \App\Http\Resources\TldResource
     */
    public function update(Request $request, Tld $tld)
    {
        $minYears = $request->input('min_years', $tld->min_years);

        $validated = $request->validate([
            'tld'        => ['sometimes', 'string', 'max:20', 'unique:tlds,tld,' . $tld->id],
            'status'     => ['sometimes', 'string', 'in:visible,hidden'],
            'plugin_id'  => ['nullable', 'integer', Rule::exists('plugins', 'id')->where(fn ($query) => $query->where('type', 'registrar'))],
            'min_years'  => ['sometimes', 'integer', 'min:1'],
            'max_years'  => ['sometimes', 'integer', 'min:' . max(1, (int) $minYears)],
            'sort_order' => ['nullable', 'integer'],
        ]);

        $tld->update($validated);

        return new TldResource($tld->fresh()->load(['plugin', 'prices']));
    }

    /**
     * Create or update pricing for a specific currency on the specified TLD.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \App\Models\Tld  $tld
     * @return \App\Http\Resources\TldPriceResource
     */
    public function upsertPrice(Request $request, Tld $tld)
    {
        $validated = $request->validate([
            'currency'       => ['required', 'string', Rule::exists('currencies', 'code')],
            'register_price' => ['required', 'numeric', 'min:0'],
            'transfer_price' => ['required', 'numeric', 'min:0'],
            'renew_price'    => ['required', 'numeric', 'min:0'],
        ]);

        $price = $tld->prices()->updateOrCreate(
            ['currency' => $validated['currency']],
            [
                'register_price' => $validated['register_price'],
                'transfer_price' => $validated['transfer_price'],
                'renew_price'    => $validated['renew_price'],
            ]
        );

        return new TldPriceResource($price);
    }

    /**
     * Remove the specified TLD.
     *
     * @param  \App\Models\Tld  $tld
     * @return \Illuminate\Http\JsonResponse
     */
    public function destroy(Tld $tld)
    {
        $tld->delete();

        return response()->json(['message' => 'TLD deleted successfully.'], 200);
    }
}