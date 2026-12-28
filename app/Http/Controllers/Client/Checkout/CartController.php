<?php

namespace App\Http\Controllers\Client\Checkout;

use App\Contracts\Provisioning\ValidatesBeforeCart;
use App\Http\Controllers\Controller;
use App\Models\PackagePrice;
use App\Models\VariantOption;
use App\Services\Checkout\CartService;
use App\Services\Package\PricingService;
use App\Services\Package\OrderValidationService;
use App\Services\PluginManager;
use App\Support\ServiceCheckoutContext;
use Billmora;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class CartController extends Controller
{

    public function __construct(protected CartService $cartService)
    {

    }

    /**
     * Display the cart page with items, totals, and applied coupon.
     *
     * @param  \App\Services\Package\OrderValidationService  $validationService
     * @param  \App\Services\Package\PricingService  $pricingService
     * @return \Illuminate\View\View
     */
    public function index(OrderValidationService $validationService, PricingService $pricingService) 
    {
        $cartItems = $this->cartService->getItems();
        $currencyCode = Session::get('currency');

        $removedForCurrency = false;
        $removedForStock = false;
        $pricesUpdated = false;

        foreach ($cartItems as $key => $item) {
            $itemType = $item['type'] ?? null;
            $isDomain = $itemType === \App\OrderItemType::Domain->value;

            if ($isDomain) {

                $tld = \App\Models\Tld::find($item['tld_id'] ?? null);
                if (!$tld || $tld->status !== 'visible') {
                    $this->cartService->removeItem($key);
                    $removedForCurrency = true;
                    continue;
                }

                $tldPrice = \App\Models\TldPrice::where('tld_id', $tld->id)
                    ->where('currency', $currencyCode)
                    ->first();

                if (!$tldPrice) {
                    $this->cartService->removeItem($key);
                    $removedForCurrency = true;
                    continue;
                }

                $years = $item['config_options']['years'] ?? 1;
                $registrationType = $item['config_options']['type'] ?? 'register';
                
                $basePrice = $registrationType === 'register' ? $tldPrice->register_price : $tldPrice->transfer_price;
                $expectedPrice = $basePrice * $years;

                if ($item['unit_price'] != $expectedPrice) {
                    $this->cartService->updateItemPrices($key, $expectedPrice, 0);
                    $pricesUpdated = true;
                }

                continue;
            }

            // Service item validation — skip if type is not explicitly 'service'
            if ($itemType !== \App\OrderItemType::Service->value) {
                continue;
            }

            $packagePrice = PackagePrice::with('package')->find($item['package_price_id']);
            $isValid = true;

            if (!$packagePrice || !$packagePrice->package) {
                $isValid = false;
                $removedForCurrency = true;
            } else {
                $package = $packagePrice->package;
                if ($package->stock !== -1 && $package->stock < ($item['quantity'] ?? 1)) {
                    $isValid = false;
                    $removedForStock = true;
                } elseif (!$validationService->isPriceAvailableForCurrency($packagePrice, $currencyCode)) {
                    $isValid = false;
                    $removedForCurrency = true;
                } elseif (!empty($item['variant_selections'])) {
                    $variantValidation = $validationService->validateVariantPrices($item['variant_selections'], $currencyCode, $packagePrice->name);
                    if (!$variantValidation['valid']) {
                        $isValid = false;
                        $removedForCurrency = true;
                    }
                }
            }

            if (!$isValid) {
                $this->cartService->removeItem($key);
            } else {
                $pricing = $pricingService->calculatePricing(
                    $packagePrice,
                    $item['variant_selections'] ?? [],
                    null,
                    $currencyCode
                );

                if ($item['unit_price'] != $pricing['recurring_total'] || $item['setup_fee'] != $pricing['setup_fee_total']) {
                    $this->cartService->updateItemPrices($key, $pricing['recurring_total'], $pricing['setup_fee_total']);
                    $pricesUpdated = true;
                }
            }
        }

        if ($removedForStock) {
            return redirect()->route('client.checkout.cart')
                ->with('error', __('client/checkout.cart.items_removed_out_of_stock'));
        }

        if ($removedForCurrency) {
            return redirect()->route('client.checkout.cart')
                ->with('error', __('client/checkout.cart.items_removed_currency_mismatch'));
        }

        if ($pricesUpdated) {
            $cartItems = $this->cartService->getItems();
        }

        $country = Auth::check() ? Auth::user()->billing?->country : null;
        $totals = $this->cartService->getTotals($country);
        $appliedCoupon = Session::get('applied_coupon');

        foreach ($cartItems as &$item) {
            $item['variant_details'] = $this->loadVariantsDetails($item['variant_selections'] ?? []);
        }
        unset($item);

        return view('client::checkout.cart', compact('cartItems', 'totals', 'currencyCode', 'appliedCoupon'));
    }

    /**
     * Validate, calculate pricing, and add a package item into the cart session.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \App\Services\Package\OrderValidationService  $validationService
     * @param  \App\Services\Package\PricingService  $pricingService
     * @param  \App\Services\PluginManager  $pluginManager
     * @return \Illuminate\Http\RedirectResponse
     */
    public function add(Request $request, OrderValidationService $validationService, PricingService $pricingService, PluginManager $pluginManager)
    {
        $validated = $request->validate([
            'price_id' => ['required', Rule::exists('package_prices', 'id')],
            'variants' => ['nullable', 'array'],
            'variants.*' => ['nullable', Rule::exists('variant_options', 'id')],
            'variants_multi' => ['nullable', 'array'],
            'variants_multi.*' => ['array'],
            'variants_multi.*.*' => [Rule::exists('variant_options', 'id')],
            'quantity' => ['nullable', 'integer', 'min:1', 'max:' . Billmora::getGeneral('ordering_max_quantity')],
        ]);

        $currencyCode = Session::get('currency');
        $packagePrice = PackagePrice::with('package.plugin')->findOrFail($validated['price_id']);
        $package = $packagePrice->package;
        $quantity = $validated['quantity'] ?? 1;

        if ($package->stock !== -1) {
            $existingQty = 0;
            foreach ($this->cartService->getItems() as $cartItem) {
                if (($cartItem['type'] ?? '') === \App\OrderItemType::Service->value && ($cartItem['package_id'] ?? null) === $package->id) {
                    $existingQty += (int) ($cartItem['quantity'] ?? 1);
                }
            }

            if ($package->stock <= 0 || ($existingQty + $quantity) > $package->stock) {
                return redirect()->back()->with('error', __('client/store.stock_unavailable', ['item' => $package->name]));
            }
        }

        $variantSelections = $validationService->buildVariantSelections(
            ($validated['variants'] ?? []) + ($validated['variants_multi'] ?? [])
        );

        $validation = $validationService->validateConfiguration(
            $package,
            $packagePrice,
            $variantSelections,
            $currencyCode,
            $quantity
        );

        if (!$validation['valid']) {
            return redirect()->back()->with('error', $validation['message']);
        }

        $configuration = [];
        $pluginInstance = null;
        $checkoutContext = ServiceCheckoutContext::from(
            package: $packagePrice->package,
            variantSelections: $variantSelections,
        );

        if ($packagePrice->package->plugin) {
            $pluginInstance = $pluginManager->bootInstance($packagePrice->package->plugin);
            if ($pluginInstance && method_exists($pluginInstance, 'getCheckoutSchema')) {
                $schema = $pluginInstance->getCheckoutSchema($checkoutContext);
                if (!empty($schema)) {
                    $configRules = [];
                    $configAttributes = [];

                    foreach ($schema as $key => $field) {
                        $rules = explode('|', $field['rules'] ?? 'nullable');
                        
                        if (!empty($field['condition'])) {
                            $cond = $field['condition'];
                            $targetData = ($cond['target'] ?? '') === 'configuration' ? $request->input('configuration', []) : $request->input('fields', []);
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

                    $configValidated = $request->validate($configRules, [], $configAttributes);
                    $configuration = $configValidated['configuration'] ?? [];
                }
            }
        }

        $pricing = $pricingService->calculatePricing(
            $packagePrice,
            $variantSelections,
            null,
            $currencyCode
        );

        $quantity = $validated['quantity'] ?? 1;

        $fields = [];
        if ($packagePrice->package->fields->isNotEmpty()) {
            $fieldRules = [];
            $fieldAttributes = [];

            foreach ($packagePrice->package->fields as $field) {
                if (!$field->visible_on_order) {
                    continue;
                }

                $rules = [];
                $isRequired = $field->required;

                if ($field->condition) {
                    $cond = $field->condition;
                    $targetData = ($cond['target'] ?? '') === 'configuration' ? $request->input('configuration', []) : $request->input('fields', []);
                    $val = $targetData[$cond['field']] ?? null;
                    
                    $condMet = match ($cond['operator'] ?? '=') {
                        '=' => $val == $cond['value'],
                        '!=' => $val != $cond['value'],
                        'in' => is_array($cond['value']) && in_array($val, $cond['value']),
                        'not_in' => is_array($cond['value']) && !in_array($val, $cond['value']),
                        'truthy' => !!$val,
                        default => true,
                    };
                    if (!$condMet) $isRequired = false;
                }

                if ($isRequired) {
                    $rules[] = 'required';
                } else {
                    $rules[] = 'nullable';
                }

                if (in_array($field->type, ['text', 'textarea', 'password'])) {
                    $rules[] = 'string';
                } elseif ($field->type === 'email') {
                    $rules[] = 'email';
                } elseif ($field->type === 'url') {
                    $rules[] = 'url';
                } elseif ($field->type === 'number') {
                    $rules[] = 'numeric';
                } elseif ($field->type === 'toggle') {
                    $rules[] = 'boolean';
                } elseif (in_array($field->type, ['select', 'radio'])) {
                    $rules[] = Rule::in(array_keys($field->options ?? []));
                }

                $fieldRules["fields.{$field->name}"] = $rules;
                $fieldAttributes["fields.{$field->name}"] = $field->label;
            }

            $fieldsValidated = $request->validate($fieldRules, [], $fieldAttributes);
            $fields = $fieldsValidated['fields'] ?? [];
        }

        // Run optional plugin pre-cart validation hook
        if ($pluginInstance instanceof ValidatesBeforeCart) {
            try {
                $error = $pluginInstance->validateBeforeCart(
                    $checkoutContext->withInput($configuration, $fields)
                );
                if ($error !== null) {
                    return redirect()->back()->with('error', $error);
                }
            } catch (\Exception $e) {
                return redirect()->back()->with('error', __('client/checkout.validation_unavailable'));
            }
        }

        $this->cartService->addService(
            $packagePrice->package,
            $packagePrice,
            $pricing['recurring_total'],
            $pricing['setup_fee_total'],
            $configuration,
            $variantSelections,
            $quantity,
            $fields
        );

        return redirect()->route('client.checkout.cart')->with('success', __('client/checkout.cart.item_added'));
    }

    /**
     * Validate and update the quantity of a specific cart item by its cart item ID.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  string  $id
     * @return \Illuminate\Http\RedirectResponse
     */
    public function update(Request $request, $id)
    {
        $validator = Validator::make($request->all(), [
            'quantity' => ['required', 'integer', 'min:1', 'max:' . Billmora::getGeneral('ordering_max_quantity')],
        ]);

        if ($validator->fails()) {
            return redirect()
                ->route('client.checkout.cart')
                ->with('error', $validator->errors()->first('quantity'));
        }

        $cartItems = $this->cartService->getItems();
        $targetItem = $cartItems[$id] ?? null;
        if ($targetItem && ($targetItem['type'] ?? '') === \App\OrderItemType::Service->value && !empty($targetItem['package_id'])) {
            $package = \App\Models\Package::find($targetItem['package_id']);
            if ($package && $package->stock !== -1 && (int) $request->quantity > $package->stock) {
                return redirect()
                    ->route('client.checkout.cart')
                    ->with('error', __('client/store.stock_unavailable', ['item' => $package->name]));
            }
        }

        $success = $this->cartService->updateQuantity($id, $request->quantity);

        if (!$success) {
            return redirect()
                ->route('client.checkout.cart')
                ->with('error', __('client/checkout.cart.item_not_found'));
        }

        return redirect()->route('client.checkout.cart');
    }

    /**
     * Remove a specific item from the cart session.
     *
     * @param  string  $id
     * @return \Illuminate\Http\RedirectResponse
     */
    public function remove($id)
    {
        $this->cartService->removeItem($id);
        return redirect()->route('client.checkout.cart')->with('success', __('client/checkout.cart.item_removed'));
    }

    /**
     * Load and format variant option details for the given variant selections.
     *
     * @param  array  $variantSelections
     * @return array
     */
    private function loadVariantsDetails(array $variantSelections): array
    {
        if (empty($variantSelections)) return [];

        $options = VariantOption::with('variant')
            ->whereIn('id', collect($variantSelections)->flatten())
            ->get()
            ->groupBy('variant_id');

        return collect($variantSelections)->map(function ($optionIds, $variantId) use ($options) {
            $variantOptions = $options->get($variantId);
            return $variantOptions?->isNotEmpty() ? [
                'id' => $variantOptions->first()->variant->id,
                'name' => $variantOptions->first()->variant->name,
                'type' => $variantOptions->first()->variant->type,
                'options' => $variantOptions->whereIn('id', $optionIds)->map(fn($opt) => [
                    'id' => $opt->id, 'name' => $opt->name, 'value' => $opt->value
                ])->values()->toArray()
            ] : null;
        })->filter()->values()->toArray();
    }
}