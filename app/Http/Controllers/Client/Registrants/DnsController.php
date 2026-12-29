<?php

namespace App\Http\Controllers\Client\Registrants;

use App\Contracts\Registrar\ManagesDns;
use App\Http\Controllers\Controller;
use App\Models\Registrant;
use App\Services\RegistrarService;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;

class DnsController extends Controller
{
    private const SUPPORTED_TYPES = ['A', 'AAAA', 'CNAME', 'MX', 'TXT', 'NS', 'SRV', 'CAA'];

    public function show(Registrant $registrant, RegistrarService $registrarService)
    {
        if ($registrant->user_id !== Auth::id()) {
            abort(404);
        }

        if ($registrant->status !== 'active' || !$registrant->plugin_id) {
            return redirect()->route('client.registrants.show', ['registrant' => $registrant->registrant_number])
                ->with('error', __('client/registrants.action.unavailable'));
        }

        $records = [];
        $clientActions = [];
        $registrarCapabilities = ['nameservers' => false, 'dns' => false, 'forwarding' => false, 'child_nameservers' => false, 'default_nameservers' => false, 'whois' => false];
        $recordTypes = self::SUPPORTED_TYPES;

        try {
            [$plugin] = $registrarService->bootPluginFor($registrant);
            $registrarCapabilities = $registrarService->getCapabilities($plugin);

            if (!$plugin instanceof ManagesDns) {
                return redirect()->route('client.registrants.show', ['registrant' => $registrant->registrant_number])
                    ->with('error', __('client/registrants.action.unavailable'));
            }

            $records = $plugin->getDnsRecords($registrant);
            if (method_exists($plugin, 'getClientAction')) {
                $clientActions = $plugin->getClientAction($registrant);
            }
        } catch (Exception $e) {
            Log::error('Client domain DNS action failed.', [
                'registrant_id' => $registrant->id,
                'error' => $e->getMessage(),
            ]);
            session()->now('error', __('client/registrants.dns.failed'));
        }

        return view('client::registrants.workspaces.dns', compact(
            'registrant',
            'records',
            'recordTypes',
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
            'name' => ['required', 'string', 'max:253'],
            'type' => ['required', Rule::in(self::SUPPORTED_TYPES)],
            'content' => ['required', 'string', 'max:1000'],
            'ttl' => ['nullable', 'integer', 'min:60', 'max:86400'],
        ]);

        if ($registrant->status !== 'active' || !$registrant->plugin_id) {
            return redirect()->back()->with('error', __('client/registrants.action.unavailable'));
        }

        try {
            [$plugin] = $registrarService->bootPluginFor($registrant);

            if (!$plugin instanceof ManagesDns) {
                return redirect()->route('client.registrants.show', ['registrant' => $registrant->registrant_number])
                    ->with('error', __('client/registrants.action.unavailable'));
            }

            $plugin->addDnsRecord($registrant, [
                'name' => trim($validated['name']),
                'type' => strtoupper($validated['type']),
                'content' => trim($validated['content']),
                'ttl' => (int) ($validated['ttl'] ?? 3600),
            ]);

            return redirect()->back()->with('success', __('client/registrants.dns.added'));
        } catch (Exception $e) {
            Log::error('Client domain DNS create failed.', [
                'registrant_id' => $registrant->id,
                'error' => $e->getMessage(),
            ]);

            return redirect()->back()->withInput()->with('error', __('client/registrants.dns.failed'));
        }
    }

    public function update(Request $request, Registrant $registrant, RegistrarService $registrarService)
    {
        if ($registrant->user_id !== Auth::id()) {
            abort(404);
        }

        $validated = $request->validate([
            'id' => ['nullable', 'string', 'max:255'],
            'name' => ['required', 'string', 'max:253'],
            'type' => ['required', Rule::in(self::SUPPORTED_TYPES)],
            'content' => ['required', 'string', 'max:1000'],
            'ttl' => ['nullable', 'integer', 'min:60', 'max:86400'],
            'original_name' => ['nullable', 'string', 'max:253'],
            'original_type' => ['nullable', 'string', 'max:20'],
            'original_content' => ['nullable', 'string', 'max:1000'],
        ]);

        if ($registrant->status !== 'active' || !$registrant->plugin_id) {
            return redirect()->back()->with('error', __('client/registrants.action.unavailable'));
        }

        try {
            [$plugin] = $registrarService->bootPluginFor($registrant);

            if (!$plugin instanceof ManagesDns) {
                return redirect()->route('client.registrants.show', ['registrant' => $registrant->registrant_number])
                    ->with('error', __('client/registrants.action.unavailable'));
            }

            $plugin->updateDnsRecord($registrant, [
                'id' => $validated['id'] ?? null,
                'name' => trim($validated['name']),
                'type' => strtoupper($validated['type']),
                'content' => trim($validated['content']),
                'ttl' => (int) ($validated['ttl'] ?? 3600),
                'original_name' => isset($validated['original_name']) ? trim($validated['original_name']) : null,
                'original_type' => isset($validated['original_type']) ? strtoupper(trim($validated['original_type'])) : null,
                'original_content' => isset($validated['original_content']) ? trim($validated['original_content']) : null,
            ]);

            return redirect()->back()->with('success', __('client/registrants.dns.updated'));
        } catch (Exception $e) {
            Log::error('Client domain DNS update failed.', [
                'registrant_id' => $registrant->id,
                'error' => $e->getMessage(),
            ]);

            return redirect()->back()->withInput()->with('error', __('client/registrants.dns.failed'));
        }
    }

    public function destroy(Request $request, Registrant $registrant, RegistrarService $registrarService)
    {
        if ($registrant->user_id !== Auth::id()) {
            abort(404);
        }

        $validated = $request->validate([
            'id' => ['nullable', 'string', 'max:255'],
            'name' => ['required', 'string', 'max:253'],
            'type' => ['required', 'string', 'max:20'],
            'content' => ['required', 'string', 'max:1000'],
        ]);

        if ($registrant->status !== 'active' || !$registrant->plugin_id) {
            return redirect()->back()->with('error', __('client/registrants.action.unavailable'));
        }

        try {
            [$plugin] = $registrarService->bootPluginFor($registrant);

            if (!$plugin instanceof ManagesDns) {
                return redirect()->route('client.registrants.show', ['registrant' => $registrant->registrant_number])
                    ->with('error', __('client/registrants.action.unavailable'));
            }

            $plugin->deleteDnsRecord($registrant, [
                'id' => $validated['id'] ?? null,
                'name' => trim($validated['name']),
                'type' => strtoupper(trim($validated['type'])),
                'content' => trim($validated['content']),
            ]);

            return redirect()->back()->with('success', __('client/registrants.dns.deleted'));
        } catch (Exception $e) {
            Log::error('Client domain DNS delete failed.', [
                'registrant_id' => $registrant->id,
                'error' => $e->getMessage(),
            ]);

            return redirect()->back()->with('error', __('client/registrants.dns.failed'));
        }
    }
}
