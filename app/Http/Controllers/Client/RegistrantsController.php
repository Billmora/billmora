<?php

namespace App\Http\Controllers\Client;

use Billmora;
use App\Http\Controllers\Controller;
use App\Models\Registrant;
use App\Services\RegistrarService;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;

class RegistrantsController extends Controller
{
    /**
     * Display a listing of the user's registered domains with search and filters.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\View\View
     */
    public function index(Request $request)
    {
        $search = $request->input('search');

        $filters = [
            'status' => $request->input('filter_status'),
            'registration_type' => $request->input('filter_registration_type'),
            'date_from' => $request->input('filter_date_from'),
            'date_to' => $request->input('filter_date_to'),
            'expires_from' => $request->input('filter_expires_from'),
            'expires_to' => $request->input('filter_expires_to'),
        ];

        $query = Registrant::where('user_id', Auth::id())
            ->with(['tld']);

        if ($search) {
            $query->where(function ($q) use ($search) {
                $q->where('domain', 'like', "%{$search}%")
                  ->orWhere('registrant_number', 'like', "%{$search}%")
                  ->orWhere('status', 'like', "%{$search}%");
            });
        }

        $query->when($filters['status'], fn ($q, $status) => $q->where('status', $status))
              ->when($filters['registration_type'], fn ($q, $type) => $q->where('registration_type', $type))
              ->when($filters['date_from'], fn ($q, $date) => $q->whereDate('registered_at', '>=', $date))
              ->when($filters['date_to'], fn ($q, $date) => $q->whereDate('registered_at', '<=', $date))
              ->when($filters['expires_from'], fn ($q, $date) => $q->whereDate('expires_at', '>=', $date))
              ->when($filters['expires_to'], fn ($q, $date) => $q->whereDate('expires_at', '<=', $date));

        $registrants = $query->orderBy('created_at', 'desc')
            ->paginate(Billmora::getGeneral('misc_client_pagination'))
            ->withQueryString();

        return view('client::registrants.index', compact('registrants', 'search', 'filters'));
    }

    /**
     * Display the specified domain registrant details.
     *
     * @param  \App\Models\Registrant  $registrant
     * @param  \App\Services\RegistrarService  $registrarService
     * @return \Illuminate\View\View
     */
    public function show(Registrant $registrant, RegistrarService $registrarService)
    {

        if ($registrant->user_id !== Auth::id()) {
            abort(404);
        }

        $registrant->load(['tld', 'plugin']);
        $clientActions = [];
        $registrarCapabilities = ['nameservers' => false, 'dns' => false, 'forwarding' => false, 'child_nameservers' => false, 'default_nameservers' => false, 'whois' => false];

        if ($registrant->status === 'active' && $registrant->plugin_id) {
            try {
                [$plugin] = $registrarService->bootPluginFor($registrant);
                $registrarCapabilities = $registrarService->getCapabilities($plugin);

                if (method_exists($plugin, 'getClientAction')) {
                    $clientActions = $plugin->getClientAction($registrant);
                }
            } catch (Exception $e) {
                Log::error('Client domain overview action load failed.', [
                    'registrant_id' => $registrant->id,
                    'error' => $e->getMessage(),
                ]);

                session()->now('error', __('client/registrants.action.failed'));
            }
        }

        return view('client::registrants.workspaces.overview', compact('registrant', 'clientActions', 'registrarCapabilities'));
    }
}
