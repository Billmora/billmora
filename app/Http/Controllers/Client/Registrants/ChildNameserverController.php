<?php

namespace App\Http\Controllers\Client\Registrants;

use App\Contracts\Registrar\ManagesChildNameservers;
use App\Http\Controllers\Controller;
use App\Models\Registrant;
use App\Services\RegistrarService;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;

class ChildNameserverController extends Controller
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

        $childNameservers = [];
        $clientActions = [];
        $registrarCapabilities = ['nameservers' => false, 'dns' => false, 'forwarding' => false, 'child_nameservers' => false, 'default_nameservers' => false, 'whois' => false];

        try {
            [$plugin] = $registrarService->bootPluginFor($registrant);
            $registrarCapabilities = $registrarService->getCapabilities($plugin);

            if (!$plugin instanceof ManagesChildNameservers) {
                return redirect()->route('client.registrants.show', ['registrant' => $registrant->registrant_number])
                    ->with('error', __('client/registrants.action.unavailable'));
            }

            $childNameservers = $plugin->getChildNameservers($registrant);
            if (method_exists($plugin, 'getClientAction')) {
                $clientActions = $plugin->getClientAction($registrant);
            }
        } catch (Exception $e) {
            Log::error('Client domain child nameserver load failed.', [
                'registrant_id' => $registrant->id,
                'error' => $e->getMessage(),
            ]);
            session()->now('error', __('client/registrants.child_nameservers.failed'));
        }

        return view('client::registrants.workspaces.child-nameservers', compact(
            'registrant',
            'childNameservers',
            'clientActions',
            'registrarCapabilities',
        ));
    }

    public function store(Request $request, Registrant $registrant, RegistrarService $registrarService)
    {
        if ($registrant->user_id !== Auth::id()) {
            abort(404);
        }

        $validated = $request->validate([
            'hostname' => ['required', 'string', 'max:100', 'regex:/^[a-zA-Z0-9-]+$/'],
            'ip_address' => ['required', 'ip'],
        ]);

        if ($registrant->status !== 'active' || !$registrant->plugin_id) {
            return redirect()->back()->with('error', __('client/registrants.action.unavailable'));
        }

        try {
            [$plugin] = $registrarService->bootPluginFor($registrant);

            if (!$plugin instanceof ManagesChildNameservers) {
                return redirect()->route('client.registrants.show', ['registrant' => $registrant->registrant_number])
                    ->with('error', __('client/registrants.action.unavailable'));
            }

            $plugin->addChildNameserver($registrant, strtolower(trim($validated['hostname'])), trim($validated['ip_address']));

            return redirect()->back()->with('success', __('client/registrants.child_nameservers.added'));
        } catch (Exception $e) {
            Log::error('Client domain child nameserver create failed.', [
                'registrant_id' => $registrant->id,
                'error' => $e->getMessage(),
            ]);

            return redirect()->back()->withInput()->with('error', __('client/registrants.child_nameservers.failed'));
        }
    }

    public function update(Request $request, Registrant $registrant, string $host, RegistrarService $registrarService)
    {
        if ($registrant->user_id !== Auth::id()) {
            abort(404);
        }

        $validated = $request->validate([
            'hostname' => ['required', 'string', 'max:100', 'regex:/^[a-zA-Z0-9-]+$/'],
            'ip_address' => ['required', 'ip'],
        ]);

        if ($registrant->status !== 'active' || !$registrant->plugin_id) {
            return redirect()->back()->with('error', __('client/registrants.action.unavailable'));
        }

        try {
            [$plugin] = $registrarService->bootPluginFor($registrant);

            if (!$plugin instanceof ManagesChildNameservers) {
                return redirect()->route('client.registrants.show', ['registrant' => $registrant->registrant_number])
                    ->with('error', __('client/registrants.action.unavailable'));
            }

            $plugin->updateChildNameserver(
                $registrant,
                $host,
                strtolower(trim($validated['hostname'])),
                trim($validated['ip_address']),
            );

            return redirect()->back()->with('success', __('client/registrants.child_nameservers.updated'));
        } catch (Exception $e) {
            Log::error('Client domain child nameserver update failed.', [
                'registrant_id' => $registrant->id,
                'error' => $e->getMessage(),
            ]);

            return redirect()->back()->withInput()->with('error', __('client/registrants.child_nameservers.failed'));
        }
    }

    public function destroy(Request $request, Registrant $registrant, string $host, RegistrarService $registrarService)
    {
        if ($registrant->user_id !== Auth::id()) {
            abort(404);
        }

        $hostname = strtolower(trim((string) $request->input('hostname', $host)));

        if ($registrant->status !== 'active' || !$registrant->plugin_id) {
            return redirect()->back()->with('error', __('client/registrants.action.unavailable'));
        }

        try {
            [$plugin] = $registrarService->bootPluginFor($registrant);

            if (!$plugin instanceof ManagesChildNameservers) {
                return redirect()->route('client.registrants.show', ['registrant' => $registrant->registrant_number])
                    ->with('error', __('client/registrants.action.unavailable'));
            }

            $plugin->deleteChildNameserver($registrant, $host, $hostname);

            return redirect()->back()->with('success', __('client/registrants.child_nameservers.deleted'));
        } catch (Exception $e) {
            Log::error('Client domain child nameserver delete failed.', [
                'registrant_id' => $registrant->id,
                'error' => $e->getMessage(),
            ]);

            return redirect()->back()->with('error', __('client/registrants.child_nameservers.failed'));
        }
    }
}
