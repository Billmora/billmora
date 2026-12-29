<?php

namespace App\Http\Controllers\Client\Registrants;

use App\Contracts\Registrar\ManagesForwarding;
use App\Http\Controllers\Controller;
use App\Models\Registrant;
use App\Services\RegistrarService;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;

class ForwardingController extends Controller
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

        $forwardings = [];
        $clientActions = [];
        $registrarCapabilities = ['nameservers' => false, 'dns' => false, 'forwarding' => false, 'child_nameservers' => false, 'default_nameservers' => false, 'whois' => false];

        try {
            [$plugin] = $registrarService->bootPluginFor($registrant);
            $registrarCapabilities = $registrarService->getCapabilities($plugin);

            if (!$plugin instanceof ManagesForwarding) {
                return redirect()->route('client.registrants.show', ['registrant' => $registrant->registrant_number])
                    ->with('error', __('client/registrants.action.unavailable'));
            }

            $forwardings = $plugin->getForwardings($registrant);
            if (method_exists($plugin, 'getClientAction')) {
                $clientActions = $plugin->getClientAction($registrant);
            }
        } catch (Exception $e) {
            Log::error('Client domain forwarding load failed.', [
                'registrant_id' => $registrant->id,
                'error' => $e->getMessage(),
            ]);
            session()->now('error', __('client/registrants.forwarding.failed'));
        }

        return view('client::registrants.workspaces.forwarding', compact(
            'registrant',
            'forwardings',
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
            'from' => ['required', 'string', 'max:253'],
            'to' => ['required', 'url', 'max:1000'],
        ]);

        if ($registrant->status !== 'active' || !$registrant->plugin_id) {
            return redirect()->back()->with('error', __('client/registrants.action.unavailable'));
        }

        try {
            [$plugin] = $registrarService->bootPluginFor($registrant);

            if (!$plugin instanceof ManagesForwarding) {
                return redirect()->route('client.registrants.show', ['registrant' => $registrant->registrant_number])
                    ->with('error', __('client/registrants.action.unavailable'));
            }

            $plugin->setForwarding($registrant, trim($validated['from']), trim($validated['to']));

            return redirect()->back()->with('success', __('client/registrants.forwarding.saved'));
        } catch (Exception $e) {
            Log::error('Client domain forwarding save failed.', [
                'registrant_id' => $registrant->id,
                'error' => $e->getMessage(),
            ]);

            return redirect()->back()->withInput()->with('error', __('client/registrants.forwarding.failed'));
        }
    }

    public function destroy(Registrant $registrant, string $id, RegistrarService $registrarService)
    {
        if ($registrant->user_id !== Auth::id()) {
            abort(404);
        }

        if ($registrant->status !== 'active' || !$registrant->plugin_id) {
            return redirect()->back()->with('error', __('client/registrants.action.unavailable'));
        }

        try {
            [$plugin] = $registrarService->bootPluginFor($registrant);

            if (!$plugin instanceof ManagesForwarding) {
                return redirect()->route('client.registrants.show', ['registrant' => $registrant->registrant_number])
                    ->with('error', __('client/registrants.action.unavailable'));
            }

            $plugin->deleteForwarding($registrant, $id);

            return redirect()->back()->with('success', __('client/registrants.forwarding.deleted'));
        } catch (Exception $e) {
            Log::error('Client domain forwarding delete failed.', [
                'registrant_id' => $registrant->id,
                'error' => $e->getMessage(),
            ]);

            return redirect()->back()->with('error', __('client/registrants.forwarding.failed'));
        }
    }
}
