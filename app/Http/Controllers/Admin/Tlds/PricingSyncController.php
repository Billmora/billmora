<?php

namespace App\Http\Controllers\Admin\Tlds;

use App\Contracts\Registrar\SyncsTldPricing;
use App\Facades\Audit;
use App\Http\Controllers\Controller;
use App\Models\Currency;
use App\Models\Plugin;
use App\Services\PluginManager;
use App\Services\TldPricingSyncService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;

class PricingSyncController extends Controller
{
    public function __construct()
    {
        $this->middleware('permission:tlds.update');
    }

    /**
     * Show the TLD pricing sync configuration page and optional fetched preview.
     */
    public function index(Request $request, PluginManager $pluginManager, TldPricingSyncService $syncService)
    {
        $registrars = $this->getSyncableRegistrars($pluginManager);
        $currencies = Currency::orderByDesc('is_default')->orderBy('code')->get();

        $selectedRegistrarId = $request->input('registrar_id');
        $markupType = in_array($request->input('markup_type'), ['percent', 'fixed'], true)
            ? $request->input('markup_type')
            : 'percent';
        $markupValue = (float) $request->input('markup_value', 20);
        $rounding = in_array($request->input('rounding'), ['none', 'ceil', 'dot_99', 'nearest_1000'], true)
            ? $request->input('rounding')
            : 'none';
        $defaultStatus = in_array($request->input('default_status'), ['hidden', 'visible'], true)
            ? $request->input('default_status')
            : 'hidden';
        $assignRegistrar = $request->boolean('assign_registrar', false);
        $search = (string) $request->input('search', '');

        $selectedCurrencyCodes = $request->input('currencies');
        if (!is_array($selectedCurrencyCodes) || empty($selectedCurrencyCodes)) {
            $defaultCurrency = $currencies->firstWhere('is_default', true) ?? $currencies->first();
            $selectedCurrencyCodes = $defaultCurrency ? [$defaultCurrency->code] : [];
        }

        $targetCurrencies = $currencies
            ->whereIn('code', $selectedCurrencyCodes)
            ->values();

        $previewRows = [];
        $fetchError = null;
        $selectedPlugin = null;

        if ($selectedRegistrarId) {
            $selectedPlugin = $registrars->firstWhere('id', (int) $selectedRegistrarId);

            if ($selectedPlugin) {
                try {
                    $remotePricing = $this->fetchRemotePricing(
                        $selectedPlugin,
                        $pluginManager,
                        $request->boolean('refresh', false),
                    );

                    $previewRows = $syncService->buildPreview(
                        plugin: $selectedPlugin,
                        remotePricing: $remotePricing,
                        targetCurrencies: $targetCurrencies,
                        markupType: $markupType,
                        markupValue: $markupValue,
                        rounding: $rounding,
                        search: $search,
                    );
                } catch (\Throwable $e) {
                    $fetchError = $e->getMessage();
                }
            }
        }

        return view('admin::tlds.sync', compact(
            'registrars',
            'currencies',
            'selectedPlugin',
            'selectedRegistrarId',
            'selectedCurrencyCodes',
            'targetCurrencies',
            'markupType',
            'markupValue',
            'rounding',
            'defaultStatus',
            'assignRegistrar',
            'search',
            'previewRows',
            'fetchError',
        ));
    }

    /**
     * Persist selected TLDs and calculated prices from the registrar into Billmora.
     */
    public function store(Request $request, PluginManager $pluginManager, TldPricingSyncService $syncService): RedirectResponse
    {
        $validated = $request->validate([
            'registrar_id' => ['required', 'integer', Rule::exists('plugins', 'id')],
            'currencies' => ['required', 'array', 'min:1'],
            'currencies.*' => ['required', 'string', Rule::exists('currencies', 'code')],
            'markup_type' => ['required', Rule::in(['percent', 'fixed'])],
            'markup_value' => ['required', 'numeric'],
            'rounding' => ['required', Rule::in(['none', 'ceil', 'dot_99', 'nearest_1000'])],
            'default_status' => ['required', Rule::in(['hidden', 'visible'])],
            'assign_registrar' => ['nullable', 'boolean'],
            'selected_tlds' => ['required', 'array', 'min:1'],
            'selected_tlds.*' => ['required', 'string'],
        ]);

        $plugin = Plugin::where('type', 'registrar')
            ->where('is_active', true)
            ->findOrFail($validated['registrar_id']);

        $targetCurrencies = Currency::whereIn('code', $validated['currencies'])->get();

        try {
            $remotePricing = $this->fetchRemotePricing($plugin, $pluginManager, false);

            $stats = $syncService->sync(
                plugin: $plugin,
                remotePricing: $remotePricing,
                selectedTlds: $validated['selected_tlds'],
                targetCurrencies: $targetCurrencies,
                options: [
                    'markup_type' => $validated['markup_type'],
                    'markup_value' => (float) $validated['markup_value'],
                    'rounding' => $validated['rounding'],
                    'default_status' => $validated['default_status'],
                    'assign_registrar' => $request->boolean('assign_registrar', false),
                ],
            );

            Audit::system(Auth::id(), 'tld.pricing_sync', [
                'plugin_id' => $plugin->id,
                'provider' => $plugin->provider,
                'currencies' => $validated['currencies'],
                'markup_type' => $validated['markup_type'],
                'markup_value' => (float) $validated['markup_value'],
                'rounding' => $validated['rounding'],
                'stats' => $stats,
            ]);

            return redirect()
                ->route('admin.tlds.sync', [
                    'registrar_id' => $plugin->id,
                    'currencies' => $validated['currencies'],
                    'markup_type' => $validated['markup_type'],
                    'markup_value' => $validated['markup_value'],
                    'rounding' => $validated['rounding'],
                    'default_status' => $validated['default_status'],
                    'assign_registrar' => $request->boolean('assign_registrar', false) ? 1 : 0,
                ])
                ->with('success', __('admin/tlds.sync.success', $stats));
        } catch (\Throwable $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }
    }

    /**
     * Return all active registrar plugins that implement SyncsTldPricing.
     */
    private function getSyncableRegistrars(PluginManager $pluginManager)
    {
        return Plugin::where('type', 'registrar')
            ->where('is_active', true)
            ->orderBy('name')
            ->get()
            ->filter(function (Plugin $plugin) use ($pluginManager) {
                $instance = $pluginManager->bootInstance($plugin);
                return $instance instanceof SyncsTldPricing;
            })
            ->values();
    }

    /**
     * Fetch wholesale pricing from the registrar with a short cache to keep preview & apply consistent.
     *
     * @return array<string, array<string, mixed>>
     */
    private function fetchRemotePricing(Plugin $plugin, PluginManager $pluginManager, bool $refresh): array
    {
        $cacheKey = "tld_pricing_sync_{$plugin->id}";

        if ($refresh) {
            Cache::forget($cacheKey);
        }

        return Cache::remember($cacheKey, now()->addMinutes(10), function () use ($plugin, $pluginManager) {
            $instance = $pluginManager->bootInstance($plugin);
            if (!$instance instanceof SyncsTldPricing) {
                throw new \RuntimeException(__('admin/tlds.sync.unsupported'));
            }

            return $instance->getTldPricing();
        });
    }
}
