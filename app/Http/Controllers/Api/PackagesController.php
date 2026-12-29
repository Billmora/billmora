<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\PackageResource;
use App\Models\Package;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class PackagesController extends Controller
{
    /**
     * Display a paginated listing of packages.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Resources\Json\AnonymousResourceCollection
     */
    public function index(Request $request)
    {
        $perPage = min(max((int) $request->input('per_page', 15), 1), 100);

        $packages = Package::with('catalog')
            ->when($request->status, fn($q, $status) => $q->where('status', $status))
            ->when($request->search, fn($q, $search) => $q->where('name', 'like', "%{$search}%"))
            ->latest()
            ->paginate($perPage);

        return PackageResource::collection($packages);
    }

    /**
     * Display the specified package.
     *
     * @param  \App\Models\Package  $package
     * @return \App\Http\Resources\PackageResource
     */
    public function show(Package $package)
    {
        $package->load(['catalog', 'prices', 'variants.options.prices']);

        return new PackageResource($package);
    }

    /**
     * Store a newly created package.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \App\Http\Resources\PackageResource
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'slug' => ['required', 'string', 'max:255', Rule::unique('packages', 'slug')->where(fn ($query) => $query->where('catalog_id', $request->input('catalog_id')))],
            'description' => ['required', 'string'],
            'catalog_id' => ['required', 'exists:catalogs,id'],
            'status' => ['nullable', 'string', 'in:visible,hidden'],
            'icon' => ['nullable', 'string', 'max:255'],
            'stock' => ['nullable', 'integer', 'min:-1'],
            'per_user_limit' => ['nullable', 'integer', 'min:-1'],
            'allow_cancellation' => ['nullable', 'boolean'],
            'allow_quantity' => ['nullable', 'string', 'in:single,multiple'],
            'prorata_day' => ['nullable', 'integer', 'min:0', 'max:31'],
            'prorata_next_month_day' => ['nullable', 'integer', 'min:0', 'max:31'],
            'auto_provision' => ['nullable', 'boolean'],
            'sort_order' => ['nullable', 'integer'],
            'plugin_id' => ['nullable', Rule::exists('plugins', 'id')->where(fn ($query) => $query->where('type', 'provisioning'))],
            'provisioning_config' => ['nullable', 'array'],
        ]);

        $package = Package::create($validated);

        return (new PackageResource($package->load('catalog')))
            ->response()
            ->setStatusCode(201);
    }

    /**
     * Update the specified package.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \App\Models\Package  $package
     * @return \App\Http\Resources\PackageResource
     */
    public function update(Request $request, Package $package)
    {
        $catalogId = $request->input('catalog_id', $package->catalog_id);

        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'slug' => ['sometimes', 'string', 'max:255', Rule::unique('packages', 'slug')->where(fn ($query) => $query->where('catalog_id', $catalogId))->ignore($package->id)],
            'description' => ['sometimes', 'string'],
            'catalog_id' => ['sometimes', 'exists:catalogs,id'],
            'status' => ['sometimes', 'string', 'in:visible,hidden'],
            'icon' => ['sometimes', 'nullable', 'string', 'max:255'],
            'stock' => ['sometimes', 'nullable', 'integer', 'min:-1'],
            'per_user_limit' => ['sometimes', 'nullable', 'integer', 'min:-1'],
            'allow_cancellation' => ['sometimes', 'nullable', 'boolean'],
            'allow_quantity' => ['sometimes', 'nullable', 'string', 'in:single,multiple'],
            'prorata_day' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:31'],
            'prorata_next_month_day' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:31'],
            'auto_provision' => ['sometimes', 'nullable', 'boolean'],
            'sort_order' => ['sometimes', 'nullable', 'integer'],
            'plugin_id' => ['sometimes', 'nullable', Rule::exists('plugins', 'id')->where(fn ($query) => $query->where('type', 'provisioning'))],
            'provisioning_config' => ['sometimes', 'nullable', 'array'],
        ]);

        $package->update($validated);

        return new PackageResource($package->fresh()->load('catalog'));
    }

    /**
     * Remove the specified package.
     *
     * @param  \App\Models\Package  $package
     * @return \Illuminate\Http\JsonResponse
     */
    public function destroy(Package $package)
    {
        if ($package->services()->exists()) {
            return response()->json(['message' => 'Cannot delete package that has associated services.'], 422);
        }

        $package->delete();

        return response()->json(['message' => 'Package deleted successfully.'], 200);
    }
}
