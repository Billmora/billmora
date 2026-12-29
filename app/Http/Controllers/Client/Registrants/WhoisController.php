<?php

namespace App\Http\Controllers\Client\Registrants;

use App\Contracts\Registrar\ViewsWhois;
use App\Http\Controllers\Controller;
use App\Models\Registrant;
use App\Services\RegistrarService;
use Exception;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;

class WhoisController extends Controller
{
    public function show(Registrant $registrant, RegistrarService $registrarService)
    {
        if ($registrant->user_id !== Auth::id()) {
            abort(404);
        }

        if ($registrant->status !== 'active' || !$registrant->plugin_id) {
            return redirect()->route('client.registrants.show', ['registrant' => $registrant->registrant_number])
                ->with('error', __('client/registrants.action.unavailable'));
        }

        $whois = [];
        $clientActions = [];
        $registrarCapabilities = [
            'nameservers' => false,
            'dns' => false,
            'forwarding' => false,
            'child_nameservers' => false,
            'default_nameservers' => false,
            'whois' => false,
        ];

        try {
            [$plugin] = $registrarService->bootPluginFor($registrant);
            $registrarCapabilities = $registrarService->getCapabilities($plugin);

            if (!$plugin instanceof ViewsWhois) {
                return redirect()->route('client.registrants.show', ['registrant' => $registrant->registrant_number])
                    ->with('error', __('client/registrants.action.unavailable'));
            }

            $whois = $plugin->getWhois($registrant);
            if (method_exists($plugin, 'getClientAction')) {
                $clientActions = $plugin->getClientAction($registrant);
            }
        } catch (Exception $e) {
            Log::error('Client domain WHOIS lookup failed.', [
                'registrant_id' => $registrant->id,
                'error' => $e->getMessage(),
            ]);
            session()->now('error', __('client/registrants.whois.failed'));
        }

        return view('client::registrants.workspaces.whois', compact(
            'registrant',
            'whois',
            'clientActions',
            'registrarCapabilities',
        ));
    }
}
