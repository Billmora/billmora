<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\CouponResource;
use App\Models\Coupon;
use App\Models\PackagePrice;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class CouponsController extends Controller
{
    /**
     * Display a paginated listing of coupons.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Resources\Json\AnonymousResourceCollection
     */
    public function index(Request $request)
    {
        $perPage = min(max((int) $request->input('per_page', 15), 1), 100);

        $coupons = Coupon::with(['packages', 'tlds'])
            ->when($request->type, fn ($q, $type) => $q->where('type', $type))
            ->when($request->search, fn ($q, $search) => $q->where('code', 'like', "%{$search}%"))
            ->latest()
            ->paginate($perPage);

        return CouponResource::collection($coupons);
    }

    /**
     * Display the specified coupon.
     *
     * @param  \App\Models\Coupon  $coupon
     * @return \App\Http\Resources\CouponResource
     */
    public function show(Coupon $coupon)
    {
        $coupon->load(['packages', 'tlds']);

        return new CouponResource($coupon);
    }

    /**
     * Store a newly created coupon.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function store(Request $request)
    {
        $availableBillingCycles = PackagePrice::select('name')
            ->distinct()
            ->pluck('name')
            ->toArray();

        $validated = $request->validate([
            'code' => ['required', 'string', 'max:255', 'regex:/^[A-Z0-9]+$/', Rule::unique('coupons', 'code')],
            'type' => ['required', Rule::in(['percentage', 'fixed_amount'])],
            'value' => ['required', 'numeric', 'min:0'],
            'billing_cycles' => ['nullable', 'array'],
            'billing_cycles.*' => ['string', Rule::in($availableBillingCycles)],
            'tld_cycles' => ['nullable', 'array'],
            'tld_cycles.*' => ['string', 'regex:/^[0-9]+ Year(s)?$/'],
            'max_uses' => ['nullable', 'integer', 'min:1'],
            'max_uses_per_user' => ['nullable', 'integer', 'min:1'],
            'client_restriction' => ['nullable', 'string', Rule::in(['new_client', 'existing_client'])],
            'start_at' => ['nullable', 'date'],
            'expires_at' => ['nullable', 'date', 'after_or_equal:start_at'],
            'package_ids' => ['nullable', 'array'],
            'package_ids.*' => [Rule::exists('packages', 'id')],
            'tld_ids' => ['nullable', 'array'],
            'tld_ids.*' => [Rule::exists('tlds', 'id')],
        ]);

        if ($validated['type'] === 'percentage' && (float) $validated['value'] > 100) {
            return response()->json(['message' => 'Percentage coupon value cannot exceed 100.'], 422);
        }

        $mergedCycles = array_merge($validated['billing_cycles'] ?? [], $validated['tld_cycles'] ?? []);

        $coupon = DB::transaction(function () use ($validated, $mergedCycles) {
            $coupon = Coupon::create([
                'code' => $validated['code'],
                'type' => $validated['type'],
                'value' => $validated['value'],
                'billing_cycles' => !empty($mergedCycles) ? $mergedCycles : null,
                'max_uses' => $validated['max_uses'] ?? null,
                'max_uses_per_user' => $validated['max_uses_per_user'] ?? null,
                'client_restriction' => $validated['client_restriction'] ?? null,
                'start_at' => $validated['start_at'] ?? null,
                'expires_at' => $validated['expires_at'] ?? null,
            ]);

            if (!empty($validated['package_ids'])) {
                $coupon->packages()->sync($validated['package_ids']);
            }

            if (!empty($validated['tld_ids'])) {
                $coupon->tlds()->sync($validated['tld_ids']);
            }

            return $coupon;
        });

        return (new CouponResource($coupon->load(['packages', 'tlds'])))
            ->response()
            ->setStatusCode(201);
    }

    /**
     * Update the specified coupon.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \App\Models\Coupon  $coupon
     * @return \App\Http\Resources\CouponResource|\Illuminate\Http\JsonResponse
     */
    public function update(Request $request, Coupon $coupon)
    {
        $availableBillingCycles = PackagePrice::select('name')
            ->distinct()
            ->pluck('name')
            ->toArray();

        $validated = $request->validate([
            'code' => ['sometimes', 'string', 'max:255', 'regex:/^[A-Z0-9]+$/', Rule::unique('coupons', 'code')->ignore($coupon->id)],
            'type' => ['sometimes', Rule::in(['percentage', 'fixed_amount'])],
            'value' => ['sometimes', 'numeric', 'min:0'],
            'billing_cycles' => ['sometimes', 'nullable', 'array'],
            'billing_cycles.*' => ['string', Rule::in($availableBillingCycles)],
            'tld_cycles' => ['sometimes', 'nullable', 'array'],
            'tld_cycles.*' => ['string', 'regex:/^[0-9]+ Year(s)?$/'],
            'max_uses' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'max_uses_per_user' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'client_restriction' => ['sometimes', 'nullable', 'string', Rule::in(['new_client', 'existing_client'])],
            'start_at' => ['sometimes', 'nullable', 'date'],
            'expires_at' => ['sometimes', 'nullable', 'date'],
            'package_ids' => ['sometimes', 'nullable', 'array'],
            'package_ids.*' => [Rule::exists('packages', 'id')],
            'tld_ids' => ['sometimes', 'nullable', 'array'],
            'tld_ids.*' => [Rule::exists('tlds', 'id')],
        ]);

        $effectiveType = $validated['type'] ?? $coupon->type;
        $effectiveValue = $validated['value'] ?? $coupon->value;

        if ($effectiveType === 'percentage' && (float) $effectiveValue > 100) {
            return response()->json(['message' => 'Percentage coupon value cannot exceed 100.'], 422);
        }

        $effectiveStart = $validated['start_at'] ?? $coupon->start_at;
        $effectiveExpires = $validated['expires_at'] ?? $coupon->expires_at;

        if ($effectiveStart && $effectiveExpires && strtotime((string) $effectiveExpires) < strtotime((string) $effectiveStart)) {
            return response()->json(['message' => 'The expires_at date must be after or equal to start_at.'], 422);
        }

        DB::transaction(function () use ($coupon, $validated) {
            $data = collect($validated)->only([
                'code', 'type', 'value', 'max_uses', 'max_uses_per_user',
                'client_restriction', 'start_at', 'expires_at',
            ])->toArray();

            if (array_key_exists('billing_cycles', $validated) || array_key_exists('tld_cycles', $validated)) {
                $merged = array_merge($validated['billing_cycles'] ?? [], $validated['tld_cycles'] ?? []);
                $data['billing_cycles'] = !empty($merged) ? $merged : null;
            }

            if (!empty($data)) {
                $coupon->update($data);
            }

            if (array_key_exists('package_ids', $validated)) {
                $coupon->packages()->sync($validated['package_ids'] ?? []);
            }

            if (array_key_exists('tld_ids', $validated)) {
                $coupon->tlds()->sync($validated['tld_ids'] ?? []);
            }
        });

        return new CouponResource($coupon->fresh()->load(['packages', 'tlds']));
    }

    /**
     * Remove the specified coupon.
     *
     * @param  \App\Models\Coupon  $coupon
     * @return \Illuminate\Http\JsonResponse
     */
    public function destroy(Coupon $coupon)
    {
        $coupon->delete();

        return response()->json(['message' => 'Coupon deleted successfully.'], 200);
    }
}
