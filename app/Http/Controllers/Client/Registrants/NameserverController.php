<?php

namespace App\Http\Controllers\Client\Registrants;

use App\Contracts\Registrar\ManagesNameservers;
use App\Contracts\Registrar\UsesDefaultNameservers;
use App\Http\Controllers\Controller;
use App\Models\Registrant;
use App\Services\RegistrarService;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;

class NameserverController extends Controller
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

        $nameservers = [];
        $clientActions = [];
        $registrarCapabilities = ['nameservers' => false, 'dns' => false, 'forwarding' => false, 'child_nameservers' => false, 'default_nameservers' => false, 'whois' => false];

        try {
            [$plugin] = $registrarService->bootPluginFor($registrant);
            $registrarCapabilities = $registrarService->getCapabilities($plugin);

            if (!$plugin instanceof ManagesNameservers) {
                return redirect()->route('client.registrants.show', ['registrant' => $registrant->registrant_number])
                    ->with('error', __('client/registrants.action.unavailable'));
            }

            $nameservers = $plugin->getNameservers($registrant);
            if (method_exists($plugin, 'getClientAction')) {
                $clientActions = $plugin->getClientAction($registrant);
            }
        } catch (Exception $e) {
            Log::error('Client domain nameserver load failed.', [
                'registrant_id' => $registrant->id,
                'error' => $e->getMessage(),
            ]);
            session()->now('error', __('client/registrants.nameservers.failed'));
        }

        return view('client::registrants.workspaces.nameservers', compact('registrant', 'nameservers', 'clientActions', 'registrarCapabilities'));
    }

    public function update(Request $request, Registrant $registrant, RegistrarService $registrarService)
    {
        if ($registrant->user_id !== Auth::id()) {
            abort(404);
        }

        $validated = $request->validate([
            'nameservers' => 'required|array|max:5',
            'nameservers.0' => 'required|string|max:253',
            'nameservers.1' => 'required|string|max:253',
            'nameservers.2' => 'nullable|string|max:253',
            'nameservers.3' => 'nullable|string|max:253',
            'nameservers.4' => 'nullable|string|max:253',
        ]);

        $nameservers = array_filter(array_values($validated['nameservers']));

        if ($registrant->status !== 'active' || !$registrant->plugin_id) {
            return redirect()->back()->with('error', 'Domain must be active to update nameservers.');
        }

        try {
            [$plugin] = $registrarService->bootPluginFor($registrant);

            if (!$plugin instanceof ManagesNameservers) {
                return redirect()->route('client.registrants.show', ['registrant' => $registrant->registrant_number])
                    ->with('error', __('client/registrants.action.unavailable'));
            }

            $plugin->setNameservers($registrant, $nameservers);


            $registrant->update(['nameservers' => $nameservers]);

            return redirect()->back()->with('success', __('client/registrants.nameservers.updated'));
        } catch (Exception $e) {
            Log::error('Client domain nameserver update failed.', [
                'registrant_id' => $registrant->id,
                'error' => $e->getMessage(),
            ]);

            return redirect()->back()->with('error', __('client/registrants.nameservers.failed'));
        }
    }

    public function setDefault(Registrant $registrant, RegistrarService $registrarService)
    {
        if ($registrant->user_id !== Auth::id()) {
            abort(404);
        }

        if ($registrant->status !== 'active' || !$registrant->plugin_id) {
            return redirect()->back()->with('error', 'Domain must be active to update nameservers.');
        }

        try {
            [$plugin] = $registrarService->bootPluginFor($registrant);

            if (!$plugin instanceof UsesDefaultNameservers) {
                return redirect()->back()->with('error', __('client/registrants.action.unavailable'));
            }

            $defaults = $plugin->setDefaultNameservers($registrant);
            $registrant->update(['nameservers' => $defaults]);

            return redirect()->back()->with('success', __('client/registrants.nameservers.reset_default'));
        } catch (Exception $e) {
            Log::error('Client domain default nameserver reset failed.', [
                'registrant_id' => $registrant->id,
                'error' => $e->getMessage(),
            ]);

            return redirect()->back()->with('error', __('client/registrants.nameservers.failed'));
        }
    }
}
