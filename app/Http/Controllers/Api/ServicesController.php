<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\ServiceResource;
use App\Models\Service;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ServicesController extends Controller
{
    /**
     * Display a paginated listing of services.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Resources\Json\AnonymousResourceCollection
     */
    public function index(Request $request)
    {
        $perPage = min(max((int) $request->input('per_page', 15), 1), 100);

        $services = Service::with(['user', 'package', 'scalings'])
            ->when($request->status, fn($q, $status) => $q->where('status', $status))
            ->when($request->user_id, fn($q, $userId) => $q->where('user_id', $userId))
            ->when($request->search, fn($q, $search) => $q->where(function ($sub) use ($search) {
                $sub->where('service_number', 'like', "%{$search}%")
                    ->orWhere('name', 'like', "%{$search}%");
            }))
            ->latest()
            ->paginate($perPage);

        return ServiceResource::collection($services);
    }

    /**
     * Display the specified service.
     *
     * @param  \App\Models\Service  $service
     * @return \App\Http\Resources\ServiceResource
     */
    public function show(Service $service)
    {
        $service->load(['user', 'package', 'scalings']);

        return new ServiceResource($service);
    }

    /**
     * Update the specified service.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \App\Models\Service  $service
     * @return \App\Http\Resources\ServiceResource
     */
    public function update(Request $request, Service $service)
    {
        $validated = $request->validate([
            'status' => ['sometimes', 'string', 'in:active,suspended,terminated,cancelled,pending'],
            'name' => ['sometimes', 'string', 'max:255'],
            'next_due_date' => ['sometimes', 'nullable', 'date'],
            'plugin_id' => ['sometimes', 'nullable', Rule::exists('plugins', 'id')->where(fn ($query) => $query->where('type', 'provisioning'))],
            'variant_selections' => ['sometimes', 'nullable', 'array'],
            'configuration' => ['sometimes', 'nullable', 'array'],
        ]);

        $effectiveStatus = $validated['status'] ?? $service->status;
        if (
            array_key_exists('next_due_date', $validated)
            && $validated['next_due_date'] === null
            && in_array($effectiveStatus, ['active', 'suspended'], true)
            && $service->billing_type === 'recurring'
        ) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'next_due_date' => [__('validation.required', ['attribute' => 'next due date'])],
            ]);
        }

        $service->update($validated);

        return new ServiceResource($service->fresh()->load(['user', 'package', 'scalings']));
    }

    /**
     * Remove the specified service.
     *
     * @param  \App\Models\Service  $service
     * @return \Illuminate\Http\JsonResponse
     */
    public function destroy(Service $service)
    {
        $service->delete();

        return response()->json(['message' => 'Service deleted successfully.'], 200);
    }
}
