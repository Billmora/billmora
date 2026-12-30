<?php

namespace App\Http\Controllers\Client;

use Billmora;
use App\Http\Controllers\Controller;
use App\Models\Service;
use App\Models\VariantOption;
use App\Services\PluginManager;
use App\Support\ServiceCheckoutContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class ServicesController extends Controller
{
    /**
     * Display a paginated list of user's services with search and filters.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\View\View
     */
    public function index(Request $request)
    {
        $search = $request->input('search');

        $filters = [
            'status' => $request->input('filter_status'),
            'billing_type' => $request->input('filter_billing_type'),
            'date_from' => $request->input('filter_date_from'),
            'date_to' => $request->input('filter_date_to'),
            'due_date_from' => $request->input('filter_due_date_from'),
            'due_date_to' => $request->input('filter_due_date_to'),
        ];

        $query = Service::where('user_id', Auth::id())
            ->with([
                'package.catalog',
            ]);

        if ($search) {
            $query->where(function ($q) use ($search) {
                $q->where('service_number', 'like', "%{$search}%")
                  ->orWhere('name', 'like', "%{$search}%")
                  ->orWhere('status', 'like', "%{$search}%")
                  ->orWhereHas('package', function ($packageQuery) use ($search) {
                      $packageQuery->where('name', 'like', "%{$search}%");
                  });
            });
        }

        $query->when($filters['status'], fn ($q, $status) => $q->where('status', $status))
              ->when($filters['billing_type'], fn ($q, $type) => $q->where('billing_type', $type))
              ->when($filters['date_from'], fn ($q, $date) => $q->whereDate('created_at', '>=', $date))
              ->when($filters['date_to'], fn ($q, $date) => $q->whereDate('created_at', '<=', $date))
              ->when($filters['due_date_from'], fn ($q, $date) => $q->whereDate('next_due_date', '>=', $date))
              ->when($filters['due_date_to'], fn ($q, $date) => $q->whereDate('next_due_date', '<=', $date));

        $services = $query->orderBy('id', 'desc')
            ->paginate(Billmora::getGeneral('misc_client_pagination'))
            ->withQueryString();

        return view('client::services.index', compact('services', 'search', 'filters'));
    }

    /**
     * Display the specified service details with variant options and available client actions.
     *
     * @param \App\Models\Service $service
     * @param \App\Services\PluginManager $manager
     * @return \Illuminate\Contracts\View\View
     *
     * @throws \Symfony\Component\HttpKernel\Exception\NotFoundHttpException
     */
    public function show(Service $service, PluginManager $manager)
    {
        if ($service->user_id !== Auth::id()) {
            abort(404);
        }

        $service->load([
            'package.catalog', 
            'packagePrice', 
            'provisioning',
            'order',
            'unpaidInvoice',
        ]);

        $variantOptions = collect();
        
        if (!empty($service->variant_selections)) {
            $optionIds = collect($service->variant_selections)->flatten()->filter();
            
            if ($optionIds->isNotEmpty()) {
                $variantOptions = VariantOption::with('variant')
                    ->whereIn('id', $optionIds)
                    ->get();
            }
        }

        $clientActions = [];
        $checkoutData = [];

        if ($service->provisioning) {
            $plugin = $manager->bootInstance($service->provisioning);
            
            if ($plugin) {
                if ($service->status === 'active' && method_exists($plugin, 'getClientAction')) {
                    $clientActions = $plugin->getClientAction($service);
                }

                if (method_exists($plugin, 'getCheckoutSchema')) {
                    $context = ServiceCheckoutContext::from(service: $service);
                    $schema = $plugin->getCheckoutSchema($context);
                    
                    $schemaFields = isset($schema['fields']) && is_array($schema['fields']) 
                        ? $schema['fields'] 
                        : $schema;
                        
                    $config = $service->configuration ?? [];

                    foreach ($schemaFields as $key => $field) {
                        if (array_key_exists($key, $config)) {
                            if (!empty($field['condition']) && !$service->meetsCondition($field['condition'])) {
                                continue;
                            }
                            
                            $checkoutData[] = [
                                'key' => $key,
                                'label' => $field['label'] ?? $key,
                                'value' => $config[$key],
                                'type' => $field['type'],
                                'options' => $field['options'] ?? [],
                            ];
                        }
                    }
                }
            }
        }

        return view('client::services.workspaces.overview', compact('service', 'variantOptions', 'clientActions', 'checkoutData'));
    }
}