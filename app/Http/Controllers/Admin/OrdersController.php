<?php

namespace App\Http\Controllers\Admin;

use Billmora;
use App\Http\Controllers\Controller;
use App\Models\Coupon;
use App\Models\Currency;
use App\Models\Order;
use App\Models\Package;
use App\Models\Tld;
use App\Models\User;
use App\Services\Package\PricingService;
use App\Services\Package\Admin\OrderService;
use App\Services\Package\OrderValidationService;
use App\Services\PluginManager;
use App\Support\ServiceCheckoutContext;
use App\Traits\AuditsSystem;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class OrdersController extends Controller
{
    use AuditsSystem;

    /**
     * Applies permission-based middleware for accessing orders management.
     * 
     * @return void
     */
    public function __construct()
    {
        $this->middleware('permission:orders.view')->only(['index']);
        $this->middleware('permission:orders.create')->only(['create', 'store']);
        $this->middleware('permission:orders.update')->only(['edit', 'update']);
        $this->middleware('permission:orders.delete')->only(['destroy']);
    }

    /**
     * Display a paginated list of all orders with search functionality.
     *
     * @param \Illuminate\Http\Request $request
     * @return \Illuminate\View\View
     */
    public function index(Request $request)
    {
        $query = Order::with([
            'user:id,email,first_name,last_name', 
            'coupon:id,code,type,value'
        ]);

        $search = $request->input('search');

        $filters = [
            'status' => $request->input('filter_status'),
            'currency' => $request->input('filter_currency'),
            'total_min' => $request->input('filter_total_min'),
            'total_max' => $request->input('filter_total_max'),
            'date_from' => $request->input('filter_date_from'),
            'date_to' => $request->input('filter_date_to'),
            'updated_at_from' => $request->input('filter_updated_at_from'),
            'updated_at_to' => $request->input('filter_updated_at_to'),
        ];

        if ($search) {
            $query->where(function ($q) use ($search) {
                $q->where('order_number', 'like', "%{$search}%")
                ->orWhere('status', 'like', "%{$search}%")
                ->orWhereHas('user', function ($userQuery) use ($search) {
                    $userQuery->where('email', 'like', "%{$search}%")
                              ->orWhere('first_name', 'like', "%{$search}%")
                              ->orWhere('last_name', 'like', "%{$search}%");
                });
            });
        }

        $orders = $this->filterOrder($query, $filters)
            ->latest()
            ->paginate(Billmora::getGeneral('misc_admin_pagination'))
            ->withQueryString();

        return view('admin::orders.index', compact('orders', 'search', 'filters'));
    }

    /**
     * Apply advanced filters to the order query.
     *
     * @param \Illuminate\Database\Eloquent\Builder $query
     * @param array $filters
     *
     * @return \Illuminate\Database\Eloquent\Builder
     */
    protected function filterOrder(\Illuminate\Database\Eloquent\Builder $query, array $filters)
    {
        $query->when($filters['status'], function ($q, $status) {
            $q->where('status', $status);
        });

        $query->when($filters['currency'], function ($q, $currency) {
            $q->where('currency', $currency);
        });

        $query->when($filters['date_from'], function ($q, $dateFrom) {
            $q->whereDate('created_at', '>=', $dateFrom);
        });

        $query->when($filters['date_to'], function ($q, $dateTo) {
            $q->whereDate('created_at', '<=', $dateTo);
        });

        $query->when($filters['updated_at_from'], function ($q, $dateFrom) {
            $q->whereDate('updated_at', '>=', $dateFrom);
        });

        $query->when($filters['updated_at_to'], function ($q, $dateTo) {
            $q->whereDate('updated_at', '<=', $dateTo);
        });

        $query->when($filters['total_min'], function ($q, $min) {
            $q->where('total', '>=', $min);
        });

        $query->when($filters['total_max'], function ($q, $max) {
            $q->where('total', '<=', $max);
        });

        return $query;
    }

    /**
     * Show the form for creating a new order. Logic for fetching reactive options is delegated to the Livewire component.
     *
     * @return \Illuminate\Contracts\View\View
     */
    public function create()
    {
        return view('admin::orders.create');
    }

    /**
     * Store a newly created order with multi-item validation, pricing, configuration, and auditing.
     *
     * @param \Illuminate\Http\Request $request
     * @param \App\Services\Package\Admin\OrderService $orderService
     * @param \App\Services\Package\OrderValidationService $validationService
     * @param \App\Services\PluginManager $pluginManager
     * @return \Illuminate\Http\RedirectResponse
     */
    public function store(Request $request, OrderService $orderService, OrderValidationService $validationService, PluginManager $pluginManager)
    {
        $validated = $request->validate([
            'order_user'     => ['required', Rule::exists('users', 'id')],
            'order_currency' => ['required', Rule::exists('currencies', 'code')],
            'order_coupon'   => ['nullable', Rule::exists('coupons', 'code')],
            'order_status'   => ['required', Rule::in(['pending', 'processing', 'completed', 'cancelled', 'failed'])],

            // Package items (0..N)
            'package_items'                     => ['nullable', 'array'],
            'package_items.*.package_id'        => ['required', Rule::exists('packages', 'id')],
            'package_items.*.billing_id'        => ['required', Rule::exists('package_prices', 'id')],
            'package_items.*.quantity'          => ['nullable', 'integer', 'min:1'],
            'package_items.*.variant_options'   => ['nullable', 'array'],
            'package_items.*.configuration'     => ['nullable', 'array'],
            'package_items.*.fields'            => ['nullable', 'array'],

            // Domain items (0..N)
            'domain_items'              => ['nullable', 'array'],
            'domain_items.*.type'       => ['required', Rule::in(['register', 'transfer'])],
            'domain_items.*.domain'     => ['required', 'string', 'max:255'],
            'domain_items.*.tld_id'     => ['required', Rule::exists('tlds', 'id')],
            'domain_items.*.years'      => ['required', 'integer', 'min:1'],
            'domain_items.*.epp_code'   => ['nullable', 'string'],
        ]);

        // At least 1 item required
        if (empty($validated['package_items']) && empty($validated['domain_items'])) {
            return back()->withInput()->with('error', __('admin/orders.at_least_one_item'));
        }

        try {
            $coupon = $validated['order_coupon']
                ? Coupon::where('code', $validated['order_coupon'])->first()
                : null;

            // Build resolved package items
            $packageItems = [];
            foreach ($validated['package_items'] ?? [] as $rawPkg) {
                $package = Package::with(['prices', 'variants.options.prices', 'catalog', 'plugin'])->findOrFail($rawPkg['package_id']);
                $packagePrice = $package->prices->firstWhere('id', $rawPkg['billing_id']);

                if (!$packagePrice) {
                    return back()->withInput()->with('error', __('client/store.order.cycle_mismatch'));
                }

                $variantSelections = $validationService->buildVariantSelections($rawPkg['variant_options'] ?? []);
                $quantity = $rawPkg['quantity'] ?? 1;
                $validation = $validationService->validateConfiguration($package, $packagePrice, $variantSelections, $validated['order_currency'], $quantity);
                if (!$validation['valid']) {
                    return back()->withInput()->with('error', $validation['message']);
                }

                $configuration = [];
                if ($package->plugin) {
                    $instance = $pluginManager->bootInstance($package->plugin);
                    if ($instance && method_exists($instance, 'getCheckoutSchema')) {
                        $context = ServiceCheckoutContext::from(
                            package: $package,
                            variantSelections: $variantSelections,
                        );
                        $schema = $instance->getCheckoutSchema($context);
                        if (!empty($schema)) {
                            $configRules = [];
                            $configAttributes = [];
                            foreach ($schema as $key => $field) {
                                $rules = is_array($field['rules'] ?? null) ? $field['rules'] : explode('|', $field['rules'] ?? 'nullable');
                                
                                // Apply condition logic
                                if (!empty($field['condition'])) {
                                    $cond = $field['condition'];
                                    $targetData = ($cond['target'] ?? '') === 'configuration' ? ($rawPkg['configuration'] ?? []) : ($rawPkg['fields'] ?? []);
                                    $val = $targetData[$cond['field']] ?? null;
                                    
                                    $condMet = match ($cond['operator'] ?? '=') {
                                        '=' => $val == $cond['value'],
                                        '!=' => $val != $cond['value'],
                                        'in' => is_array($cond['value']) && in_array($val, $cond['value']),
                                        'not_in' => is_array($cond['value']) && !in_array($val, $cond['value']),
                                        'truthy' => !!$val,
                                        default => true,
                                    };
                                    if (!$condMet) {
                                        $rules = array_diff($rules, ['required']);
                                        $rules[] = 'nullable';
                                    }
                                }

                                $configRules["configuration.{$key}"] = $rules;
                                $configAttributes["configuration.{$key}"] = $field['label'] ?? $key;
                            }
                            $validator = \Illuminate\Support\Facades\Validator::make($rawPkg, $configRules, [], $configAttributes);
                            if ($validator->fails()) {
                                return back()->withInput()->with('error', $validator->errors()->first());
                            }
                            $configValidated = $validator->validated();
                            $configuration = $configValidated['configuration'] ?? [];
                        }
                    }
                }

                $fieldsData = [];
                $packageFields = $package->fields()->get();
                if ($packageFields->isNotEmpty()) {
                    $fieldRules = [];
                    $fieldAttributes = [];
                    foreach ($packageFields as $field) {
                        $isFieldRequired = $field->required;
                        // Apply condition logic
                        if ($field->condition) {
                            $cond = $field->condition;
                            $targetData = ($cond['target'] ?? '') === 'configuration' ? ($rawPkg['configuration'] ?? []) : ($rawPkg['fields'] ?? []);
                            $val = $targetData[$cond['field']] ?? null;
                            
                            $condMet = match ($cond['operator'] ?? '=') {
                                '=' => $val == $cond['value'],
                                '!=' => $val != $cond['value'],
                                'in' => is_array($cond['value']) && in_array($val, $cond['value']),
                                'not_in' => is_array($cond['value']) && !in_array($val, $cond['value']),
                                'truthy' => !!$val,
                                default => true,
                            };
                            if (!$condMet) $isFieldRequired = false;
                        }

                        if ($isFieldRequired) {
                            $fieldRules["fields.{$field->name}"] = 'required';
                        } else {
                            $fieldRules["fields.{$field->name}"] = 'nullable';
                        }
                        $fieldAttributes["fields.{$field->name}"] = $field->label;
                    }
                    $validator = \Illuminate\Support\Facades\Validator::make($rawPkg, $fieldRules, [], $fieldAttributes);
                    if ($validator->fails()) {
                        return back()->withInput()->with('error', $validator->errors()->first());
                    }
                    $fieldsValidated = $validator->validated();
                    $fieldsData = $fieldsValidated['fields'] ?? [];
                }

                $packageItems[] = [
                    'package' => $package,
                    'price' => $packagePrice,
                    'variants' => $variantSelections,
                    'config' => $configuration,
                    'fields' => $fieldsData,
                    'quantity' => $rawPkg['quantity'] ?? 1,
                ];
            }

            // Build resolved domain items
            $domainItems = [];
            foreach ($validated['domain_items'] ?? [] as $rawDom) {
                $tld = Tld::with('prices')->findOrFail($rawDom['tld_id']);

                $domainItems[] = [
                    'tld' => $tld,
                    'type' => $rawDom['type'],
                    'domain' => $rawDom['domain'],
                    'years' => $rawDom['years'],
                    'epp_code' => $rawDom['epp_code'] ?? null,
                ];
            }

            $result = $orderService->createOrder(
                $validated['order_user'],
                $packageItems,
                $domainItems,
                $coupon,
                $validated['order_currency'],
                $validated['order_status']
            );

            $this->recordCreate('order.create', $result['order']->toArray());

            return redirect()->route('admin.orders')->with('success', __('common.create_success', ['attribute' => $result['order']->order_number]));
        } catch (\Exception $e) {
            return back()->withInput()->with('error', __('common.create_failed', ['attribute' => $e->getMessage()]));
        }
    }

    /**
     * Show the form for editing the specified order.
     *
     * @param \App\Models\Order $order
     * @return \Illuminate\View\View
     */
    public function edit(Order $order)
    {
        $order->load(['user', 'items', 'services', 'registrants']);

        return view('admin::orders.edit', compact('order'));
    }

    /**
     * Update the specified order status with timestamp handling.
     *
     * @param \Illuminate\Http\Request $request
     * @param \App\Models\Order $order
     * @return \Illuminate\Http\RedirectResponse
     */
    public function update(Request $request, Order $order, OrderService $orderService)
    {
        $validated = $request->validate([
            'order_status' => ['required', Rule::in(['pending', 'processing', 'completed', 'cancelled', 'failed'])],
        ]);

        $oldOrder = $order->getOriginal();

        try {
            $updatedOrder = $orderService->updateOrderStatus($order, $validated['order_status']);

            $this->recordUpdate('order.update', $oldOrder, $updatedOrder->getChanges());
            
            return redirect()
                    ->route('admin.orders')
                    ->with('success', __('common.update_success', ['attribute' => $order->order_number]));

        } catch (\Exception $e) {
            return back()
                ->withInput()
                ->with('error', __('common.update_failed', ['attribute' => $e->getMessage()]));
        }
    }

    /**
     * Remove the specified order from database.
     *
     * @param \App\Models\Order $order
     * @return \Illuminate\Http\RedirectResponse
     */
    public function destroy(Order $order)
    {
        $tempOrder = $order;

        $order->delete();

        $this->recordDelete('order.delete', $order->toArray());

        return redirect()->route('admin.orders')->with('success', __('common.delete_success', ['attribute' => $tempOrder->order_number]));
    }
}
