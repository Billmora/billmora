<?php

namespace App\Http\Controllers\Api;

use App\Contracts\Registrar\ManagesNameservers;
use App\Contracts\Registrar\ViewsWhois;
use App\Http\Controllers\Controller;
use App\Http\Resources\RegistrantResource;
use App\Models\Registrant;
use App\Services\RegistrarService;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class RegistrantsController extends Controller
{
    /**
     * Display a paginated listing of registrants.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function index(Request $request)
    {
        $perPage = min(max((int) $request->input('per_page', 15), 1), 100);

        $registrants = Registrant::with(['user', 'tld'])
            ->when($request->status, fn($q, $status) => $q->where('status', $status))
            ->when($request->user_id, fn($q, $userId) => $q->where('user_id', $userId))
            ->when($request->search, fn($q, $search) => $q->where(function ($sub) use ($search) {
                $sub->where('registrant_number', 'like', "%{$search}%")
                    ->orWhere('domain', 'like', "%{$search}%");
            }))
            ->latest()
            ->paginate($perPage);

        return RegistrantResource::collection($registrants);
    }

    /**
     * Display the specified registrant.
     *
     * @param  \App\Models\Registrant  $registrant
     * @return \App\Http\Resources\RegistrantResource
     */
    public function show(Registrant $registrant)
    {
        $registrant->load(['user', 'tld']);

        return new RegistrantResource($registrant);
    }

    /**
     * Update the specified registrant (nameservers, status).
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \App\Models\Registrant  $registrant
     * @param  \App\Services\RegistrarService  $registrarService
     * @return \App\Http\Resources\RegistrantResource|\Illuminate\Http\JsonResponse
     */
    public function update(Request $request, Registrant $registrant, RegistrarService $registrarService)
    {
        $validated = $request->validate([
            'status'      => ['sometimes', 'string', 'in:pending,active,expired,suspended,pending_transfer,transferred_away,cancelled,redemption,terminated'],
            'nameservers' => ['sometimes', 'array', 'min:1', 'max:5'],
            'nameservers.*' => ['nullable', 'string', 'max:255'],
        ]);

        if (isset($validated['nameservers'])) {
            $cleanNs = array_values(array_filter(array_map('trim', $validated['nameservers']), fn ($ns) => $ns !== ''));
            $validated['nameservers'] = $cleanNs;

            try {
                [$plugin] = $registrarService->bootPluginFor($registrant);
                if ($plugin instanceof ManagesNameservers && !empty($cleanNs)) {
                    $plugin->setNameservers($registrant, $cleanNs);
                }
            } catch (Exception $e) {
                Log::error('API registrant nameserver sync failed', [
                    'registrant_id' => $registrant->id,
                    'error' => $e->getMessage(),
                ]);

                return response()->json(['message' => 'Failed to synchronize nameservers with the registrar.'], 422);
            }
        }

        $registrant->update($validated);

        return new RegistrantResource($registrant->fresh()->load(['user', 'tld']));
    }

    /**
     * Synchronize the specified registrant status with its registrar plugin.
     *
     * @param  \App\Models\Registrant  $registrant
     * @param  \App\Services\RegistrarService  $registrarService
     * @return \App\Http\Resources\RegistrantResource|\Illuminate\Http\JsonResponse
     */
    public function syncStatus(Registrant $registrant, RegistrarService $registrarService)
    {
        try {
            [$plugin] = $registrarService->bootPluginFor($registrant);
            $status = $plugin->syncStatus($registrant);

            if (is_array($status)) {
                $updates = [];
                if (!empty($status['status'])) {
                    $updates['status'] = $status['status'];
                }
                if (!empty($status['expires_at'])) {
                    $updates['expires_at'] = $status['expires_at'];
                }
                if (!empty($updates)) {
                    $registrant->update($updates);
                }
            }

            return new RegistrantResource($registrant->fresh()->load(['user', 'tld']));
        } catch (Exception $e) {
            Log::error('API registrant status sync failed', [
                'registrant_id' => $registrant->id,
                'error' => $e->getMessage(),
            ]);

            return response()->json(['message' => 'Failed to synchronize registrant status.'], 422);
        }
    }

    /**
     * Fetch WHOIS information for the specified registrant if supported by its registrar.
     *
     * @param  \App\Models\Registrant  $registrant
     * @param  \App\Services\RegistrarService  $registrarService
     * @return \Illuminate\Http\JsonResponse
     */
    public function whois(Registrant $registrant, RegistrarService $registrarService)
    {
        try {
            [$plugin] = $registrarService->bootPluginFor($registrant);
            if (!$plugin instanceof ViewsWhois) {
                return response()->json(['message' => 'WHOIS lookup is not supported by this registrar.'], 422);
            }

            return response()->json([
                'data' => $plugin->getWhois($registrant),
            ]);
        } catch (Exception $e) {
            Log::error('API registrant WHOIS lookup failed', [
                'registrant_id' => $registrant->id,
                'error' => $e->getMessage(),
            ]);

            return response()->json(['message' => 'Failed to retrieve WHOIS information.'], 422);
        }
    }

    /**
     * Remove the specified registrant.
     *
     * @param  \App\Models\Registrant  $registrant
     * @return \Illuminate\Http\JsonResponse
     */
    public function destroy(Registrant $registrant)
    {
        $registrant->delete();

        return response()->json(['message' => 'Registrant deleted successfully.'], 200);
    }
}