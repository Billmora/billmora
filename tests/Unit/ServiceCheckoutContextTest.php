<?php

namespace Tests\Unit;

use App\Models\Catalog;
use App\Models\Currency;
use App\Models\Order;
use App\Models\Package;
use App\Models\PackagePrice;
use App\Models\Service;
use App\Models\User;
use App\Models\Variant;
use App\Models\VariantOption;
use App\Support\DomainCheckoutContext;
use App\Support\ServiceCheckoutContext;
use App\Models\Tld;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ServiceCheckoutContextTest extends TestCase
{
    use RefreshDatabase;

    public function test_config_merges_resolved_variants_over_package_provisioning_config(): void
    {
        $package = new Package();
        $package->provisioning_config = [
            'memory' => 1024,
            'disk' => 5000,
            'allowed_nest_ids' => '5',
        ];

        $context = new ServiceCheckoutContext(
            package: $package,
            variants: [
                'memory' => '2048',
                'location_id' => '3',
            ],
        );

        $this->assertSame([
            'memory' => '2048',
            'disk' => 5000,
            'allowed_nest_ids' => '5',
            'location_id' => '3',
        ], $context->config());

        $this->assertSame('3', $context->variant('location_id'));
        $this->assertSame('fallback', $context->variant('non_existent', 'fallback'));
    }

    public function test_resolve_variants_handles_scalar_multi_select_empty_and_invalid_values(): void
    {
        $locationVariant = Variant::create([
            'name' => 'Location',
            'type' => 'select',
            'code' => 'location_id',
            'status' => 'visible',
        ]);
        $locOption = VariantOption::create([
            'variant_id' => $locationVariant->id,
            'name' => 'Singapore',
            'value' => '2',
        ]);

        $addonVariant = Variant::create([
            'name' => 'Addons',
            'type' => 'checkbox',
            'code' => 'addons',
            'status' => 'visible',
        ]);
        $addonBackup = VariantOption::create([
            'variant_id' => $addonVariant->id,
            'name' => 'Daily Backup',
            'value' => 'backup',
        ]);
        $addonDdos = VariantOption::create([
            'variant_id' => $addonVariant->id,
            'name' => 'DDoS Protection',
            'value' => 'ddos',
        ]);

        $noCodeVariant = Variant::create([
            'name' => 'Label Only',
            'type' => 'select',
            'code' => '',
            'status' => 'visible',
        ]);
        $noCodeOption = VariantOption::create([
            'variant_id' => $noCodeVariant->id,
            'name' => 'Custom',
            'value' => 'ignored',
        ]);

        $resolved = ServiceCheckoutContext::resolveVariants([
            $locationVariant->id => [$locOption->id],
            $addonVariant->id => [$addonBackup->id, $addonDdos->id, '', null, 999999],
            $noCodeVariant->id => $noCodeOption->id,
        ]);

        $this->assertSame([
            'location_id' => '2',
            'addons' => ['backup', 'ddos'],
        ], $resolved);
    }

    public function test_from_falls_back_to_service_package_and_variant_selections(): void
    {
        Currency::create([
            'code' => 'USD',
            'prefix' => '$',
            'suffix' => '',
            'format' => '1,234.56',
            'base_rate' => 1.0,
            'is_default' => true,
        ]);

        $user = User::create([
            'first_name' => 'Test',
            'last_name' => 'User',
            'email' => 'test@example.com',
            'password' => 'secret123',
            'status' => 'active',
        ]);
        $catalog = Catalog::create([
            'name' => 'Games',
            'slug' => 'games',
            'description' => 'Game hosting',
            'status' => 'visible',
        ]);
        $package = Package::create([
            'catalog_id' => $catalog->id,
            'name' => 'Starter',
            'slug' => 'starter',
            'description' => 'Starter plan',
            'status' => 'visible',
            'provisioning_config' => ['location_id' => '1', 'memory' => 1024],
        ]);
        $price = PackagePrice::create([
            'package_id' => $package->id,
            'name' => 'Monthly',
            'type' => 'free',
            'rates' => [],
        ]);
        $variant = Variant::create([
            'name' => 'Location',
            'type' => 'select',
            'code' => 'location_id',
            'status' => 'visible',
        ]);
        $option = VariantOption::create([
            'variant_id' => $variant->id,
            'name' => 'Tokyo',
            'value' => '7',
        ]);

        $order = Order::create([
            'user_id' => $user->id,
            'currency' => 'USD',
            'subtotal' => 0,
            'discount' => 0,
            'setup_fee' => 0,
            'total' => 0,
            'status' => 'pending',
            'terms_accepted' => true,
        ]);

        $service = Service::create([
            'user_id' => $user->id,
            'order_id' => $order->id,
            'package_id' => $package->id,
            'package_price_id' => $price->id,
            'name' => 'My Server',
            'currency' => 'USD',
            'status' => 'pending',
            'billing_type' => 'free',
            'price' => 0,
            'setup_fee' => 0,
            'variant_selections' => [$variant->id => [$option->id]],
        ]);

        $context = ServiceCheckoutContext::from(service: $service);

        $this->assertSame($package->id, $context->package?->id);
        $this->assertSame($service->id, $context->service?->id);
        $this->assertSame('7', $context->variant('location_id'));
        $this->assertSame(1024, $context->config()['memory']);
    }

    public function test_with_input_preserves_resolved_variants_and_sets_submission_data(): void
    {
        $package = new Package();
        $package->provisioning_config = ['memory' => 512];

        $original = new ServiceCheckoutContext(
            package: $package,
            variantSelections: [1 => 10],
            variants: ['location_id' => '4'],
        );

        $updated = $original->withInput(
            configuration: ['game' => '5'],
            fields: ['hostname' => 'node-1'],
        );

        $this->assertNotSame($original, $updated);
        $this->assertSame([], $original->configuration);
        $this->assertSame(['game' => '5'], $updated->configuration);
        $this->assertSame(['hostname' => 'node-1'], $updated->fields);
        $this->assertSame([1 => 10], $updated->variantSelections);
        $this->assertSame(['location_id' => '4'], $updated->variants);
        $this->assertSame($package, $updated->package);
    }

    public function test_domain_checkout_context_holds_domain_payload(): void
    {
        $tld = new Tld(['tld' => '.com']);
        $context = new DomainCheckoutContext(
            tld: $tld,
            domain: 'example.com',
            type: 'transfer',
            eppCode: 'EPP-12345',
        );

        $this->assertSame($tld, $context->tld);
        $this->assertSame('example.com', $context->domain);
        $this->assertSame('transfer', $context->type);
        $this->assertSame('EPP-12345', $context->eppCode);
    }
}
