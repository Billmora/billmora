<?php

namespace Tests\Feature;

use App\Contracts\Provisioning\ValidatesBeforeCart as ProvisioningValidatesBeforeCart;
use App\Contracts\ProvisioningInterface;
use App\Contracts\Registrar\ValidatesBeforeCart as RegistrarValidatesBeforeCart;
use App\Contracts\RegistrarInterface;
use App\Livewire\Client\Store\PackageCheckout;
use App\Models\Catalog;
use App\Models\Currency;
use App\Models\Package;
use App\Models\PackagePrice;
use App\Models\Plugin;
use App\Models\Registrant;
use App\Models\Service;
use App\Models\Tld;
use App\Models\Variant;
use App\Models\VariantOption;
use App\Models\VariantPrice;
use App\Services\PluginManager;
use App\Services\RegistrarService;
use App\Support\DomainCheckoutContext;
use App\Support\ServiceCheckoutContext;
use Billmora;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Mockery;
use Tests\TestCase;

class CheckoutContextIntegrationTest extends TestCase
{
    use RefreshDatabase;

    private function createPackageFixture(): array
    {
        Billmora::setGeneral([
            'ordering_max_quantity' => 10,
            'company_maintenance' => false,
        ]);

        Currency::create([
            'code' => 'USD',
            'prefix' => '$',
            'suffix' => '',
            'format' => '1,234.56',
            'base_rate' => 1.0,
            'is_default' => true,
        ]);

        $plugin = Plugin::create([
            'provider' => 'fake_prov',
            'name' => 'Fake Provisioning',
            'type' => 'provisioning',
            'is_active' => true,
            'config' => [],
        ]);

        $catalog = Catalog::create([
            'name' => 'Game Servers',
            'slug' => 'game-servers',
            'description' => 'Game server catalog',
            'status' => 'visible',
        ]);

        $package = Package::create([
            'catalog_id' => $catalog->id,
            'name' => 'Game Plan',
            'slug' => 'game-plan',
            'description' => 'Game hosting package',
            'status' => 'visible',
            'stock' => -1,
            'plugin_id' => $plugin->id,
            'provisioning_config' => [
                'allowed_nest_ids' => '5',
                'location_id' => '1',
            ],
        ]);

        $price = PackagePrice::create([
            'package_id' => $package->id,
            'name' => 'Monthly',
            'type' => 'recurring',
            'time_interval' => 1,
            'billing_period' => 'monthly',
            'rates' => [
                'USD' => ['price' => 10, 'setup_fee' => 0, 'enabled' => true],
            ],
        ]);

        $variant = Variant::create([
            'name' => 'Location',
            'type' => 'select',
            'code' => 'location_id',
            'status' => 'visible',
        ]);
        $package->variants()->attach($variant->id);

        $optionSg = VariantOption::create([
            'variant_id' => $variant->id,
            'name' => 'Singapore',
            'value' => '1',
        ]);
        $optionJp = VariantOption::create([
            'variant_id' => $variant->id,
            'name' => 'Tokyo',
            'value' => '2',
        ]);

        foreach ([$optionSg, $optionJp] as $option) {
            VariantPrice::create([
                'variant_option_id' => $option->id,
                'name' => 'Monthly',
                'type' => 'recurring',
                'time_interval' => 1,
                'billing_period' => 'monthly',
                'rates' => [
                    'USD' => ['price' => 0, 'setup_fee' => 0, 'enabled' => true],
                ],
            ]);
        }

        return compact('plugin', 'catalog', 'package', 'price', 'variant', 'optionSg', 'optionJp');
    }

    private function makeValidatingProvisioningStub(?\Closure $onValidate = null): object
    {
        return new class($onValidate) implements ProvisioningInterface, ProvisioningValidatesBeforeCart {
            public array $schemaContexts = [];
            public array $validationContexts = [];

            public function __construct(private ?\Closure $onValidate) {}

            public function getProvider(): string { return 'fake_prov'; }
            public function getConfigSchema(): array { return []; }
            public function getPermissions(): array { return []; }
            public function getNavigationAdmin(): array { return []; }
            public function getNavigationClient(): array { return []; }
            public function getNavigationPortal(): array { return []; }
            public function boot(): void {}
            public function getPackageSchema(): array { return []; }
            public function testConnection(array $config): bool { return true; }
            public function create(Service $service): void {}
            public function suspend(Service $service): void {}
            public function unsuspend(Service $service): void {}
            public function terminate(Service $service): void {}
            public function renew(Service $service): void {}
            public function scale(Service $service, array $newConfig): void {}
            public function getClientAction(Service $service): array { return []; }
            public function handleClientAction(Service $service, string $slug, array $data = []) {}

            public function getCheckoutSchema(ServiceCheckoutContext $context): array
            {
                $this->schemaContexts[] = $context;

                return [
                    'game' => [
                        'type' => 'select',
                        'label' => 'Game',
                        'options' => $context->variant('location_id') === '2'
                            ? ['5' => 'Minecraft JP', '6' => 'Valheim JP']
                            : ['5' => 'Minecraft SG'],
                        'rules' => 'required|string',
                    ],
                ];
            }

            public function validateBeforeCart(ServiceCheckoutContext $context): ?string
            {
                $this->validationContexts[] = $context;

                return $this->onValidate ? ($this->onValidate)($context) : null;
            }
        };
    }

    private function makeBasicProvisioningStub(): object
    {
        return new class implements ProvisioningInterface {
            public function getProvider(): string { return 'fake_prov'; }
            public function getConfigSchema(): array { return []; }
            public function getPermissions(): array { return []; }
            public function getNavigationAdmin(): array { return []; }
            public function getNavigationClient(): array { return []; }
            public function getNavigationPortal(): array { return []; }
            public function boot(): void {}
            public function getPackageSchema(): array { return []; }
            public function testConnection(array $config): bool { return true; }
            public function create(Service $service): void {}
            public function suspend(Service $service): void {}
            public function unsuspend(Service $service): void {}
            public function terminate(Service $service): void {}
            public function renew(Service $service): void {}
            public function scale(Service $service, array $newConfig): void {}
            public function getClientAction(Service $service): array { return []; }
            public function handleClientAction(Service $service, string $slug, array $data = []) {}

            public function getCheckoutSchema(ServiceCheckoutContext $context): array
            {
                return [
                    'server_name' => [
                        'type' => 'text',
                        'label' => 'Server Name',
                        'rules' => 'required|string',
                    ],
                ];
            }
        };
    }

    public function test_cart_add_boots_plugin_once_and_passes_resolved_context(): void
    {
        $fixture = $this->createPackageFixture();
        $stub = $this->makeValidatingProvisioningStub();

        $manager = Mockery::mock(PluginManager::class);
        $manager->shouldReceive('bootInstance')
            ->once()
            ->with(Mockery::on(fn ($p) => $p->id === $fixture['plugin']->id))
            ->andReturn($stub);
        $this->app->instance(PluginManager::class, $manager);

        $response = $this->withSession(['currency' => 'USD'])
            ->post(route('client.checkout.cart.add'), [
                'price_id' => $fixture['price']->id,
                'variants' => [$fixture['variant']->id => $fixture['optionJp']->id],
                'configuration' => ['game' => '5'],
                'quantity' => 1,
            ]);

        $response->assertRedirect(route('client.checkout.cart'));
        $response->assertSessionHas('success');

        $this->assertCount(1, $stub->schemaContexts);
        $schemaCtx = $stub->schemaContexts[0];
        $this->assertSame($fixture['package']->id, $schemaCtx->package?->id);
        $this->assertSame('2', $schemaCtx->variant('location_id'));
        $this->assertSame('2', $schemaCtx->config()['location_id']);
        $this->assertSame('5', $schemaCtx->config()['allowed_nest_ids']);
        $this->assertSame([], $schemaCtx->configuration);

        $this->assertCount(1, $stub->validationContexts);
        $validateCtx = $stub->validationContexts[0];
        $this->assertSame('2', $validateCtx->variant('location_id'));
        $this->assertSame(['game' => '5'], $validateCtx->configuration);
    }

    public function test_cart_add_blocks_when_validates_before_cart_returns_error(): void
    {
        $fixture = $this->createPackageFixture();
        $stub = $this->makeValidatingProvisioningStub(fn () => 'Location is at full capacity.');

        $manager = Mockery::mock(PluginManager::class);
        $manager->shouldReceive('bootInstance')->once()->andReturn($stub);
        $this->app->instance(PluginManager::class, $manager);

        $response = $this->withSession(['currency' => 'USD'])
            ->from('/store')
            ->post(route('client.checkout.cart.add'), [
                'price_id' => $fixture['price']->id,
                'variants' => [$fixture['variant']->id => $fixture['optionJp']->id],
                'configuration' => ['game' => '5'],
            ]);

        $response->assertRedirect('/store');
        $response->assertSessionHas('error', 'Location is at full capacity.');
        $this->assertEmpty(session('cart', []));
    }

    public function test_cart_add_handles_exception_in_validates_before_cart(): void
    {
        $fixture = $this->createPackageFixture();
        $stub = $this->makeValidatingProvisioningStub(function () {
            throw new \RuntimeException('Upstream API failed');
        });

        $manager = Mockery::mock(PluginManager::class);
        $manager->shouldReceive('bootInstance')->once()->andReturn($stub);
        $this->app->instance(PluginManager::class, $manager);

        $response = $this->withSession(['currency' => 'USD'])
            ->from('/store')
            ->post(route('client.checkout.cart.add'), [
                'price_id' => $fixture['price']->id,
                'variants' => [$fixture['variant']->id => $fixture['optionSg']->id],
                'configuration' => ['game' => '5'],
            ]);

        $response->assertRedirect('/store');
        $response->assertSessionHas('error', __('client/checkout.validation_unavailable'));
        $this->assertEmpty(session('cart', []));
    }

    public function test_cart_add_skips_validation_when_plugin_does_not_implement_capability(): void
    {
        $fixture = $this->createPackageFixture();
        $stub = $this->makeBasicProvisioningStub();

        $manager = Mockery::mock(PluginManager::class);
        $manager->shouldReceive('bootInstance')->once()->andReturn($stub);
        $this->app->instance(PluginManager::class, $manager);

        $response = $this->withSession(['currency' => 'USD'])
            ->post(route('client.checkout.cart.add'), [
                'price_id' => $fixture['price']->id,
                'variants' => [$fixture['variant']->id => $fixture['optionSg']->id],
                'configuration' => ['server_name' => 'Alpha'],
            ]);

        $response->assertRedirect(route('client.checkout.cart'));
        $response->assertSessionHas('success');
    }

    public function test_package_checkout_livewire_recomputes_schema_when_variant_changes(): void
    {
        $fixture = $this->createPackageFixture();
        $stub = $this->makeValidatingProvisioningStub();

        $manager = Mockery::mock(PluginManager::class);
        $manager->shouldReceive('bootInstance')->andReturn($stub);
        $this->app->instance(PluginManager::class, $manager);

        $this->withSession(['currency' => 'USD']);

        $component = Livewire::test(PackageCheckout::class, ['package' => $fixture['package']]);

        $this->assertSame(
            ['5' => 'Minecraft SG'],
            $component->get('checkoutSchema')['game']['options']
        );

        $component->set("variantSelections.{$fixture['variant']->id}", $fixture['optionJp']->id);

        $this->assertSame(
            ['5' => 'Minecraft JP', '6' => 'Valheim JP'],
            $component->get('checkoutSchema')['game']['options']
        );
    }

    public function test_registrar_service_uses_domain_checkout_context_and_capability_interface(): void
    {
        $plugin = Plugin::create([
            'provider' => 'fake_reg',
            'name' => 'Fake Registrar',
            'type' => 'registrar',
            'is_active' => true,
            'config' => [],
        ]);

        $tld = Tld::create([
            'tld' => '.com',
            'plugin_id' => $plugin->id,
            'status' => 'visible',
        ]);

        $validatingRegistrar = new class implements RegistrarInterface, RegistrarValidatesBeforeCart {
            public ?DomainCheckoutContext $captured = null;

            public function getProvider(): string { return 'fake_reg'; }
            public function getConfigSchema(): array { return []; }
            public function getPermissions(): array { return []; }
            public function getNavigationAdmin(): array { return []; }
            public function getNavigationClient(): array { return []; }
            public function getNavigationPortal(): array { return []; }
            public function boot(): void {}
            public function testConnection(array $config): bool { return true; }
            public function checkAvailability(string $domain): array { return ['available' => true, 'premium' => false, 'price' => null]; }
            public function create(Registrant $registrant): void {}
            public function transfer(Registrant $registrant, string $eppCode): void {}
            public function renew(Registrant $registrant, int $years = 1): void {}
            public function getNameservers(Registrant $registrant): array { return []; }
            public function setNameservers(Registrant $registrant, array $nameservers): void {}
            public function syncStatus(Registrant $registrant): array { return ['status' => 'active', 'expires_at' => null]; }

            public function validateBeforeCart(DomainCheckoutContext $context): ?string
            {
                $this->captured = $context;
                return 'Domain blocked by policy.';
            }
        };

        $basicRegistrar = new class implements RegistrarInterface {
            public function getProvider(): string { return 'fake_reg'; }
            public function getConfigSchema(): array { return []; }
            public function getPermissions(): array { return []; }
            public function getNavigationAdmin(): array { return []; }
            public function getNavigationClient(): array { return []; }
            public function getNavigationPortal(): array { return []; }
            public function boot(): void {}
            public function testConnection(array $config): bool { return true; }
            public function checkAvailability(string $domain): array { return ['available' => true, 'premium' => false, 'price' => null]; }
            public function create(Registrant $registrant): void {}
            public function transfer(Registrant $registrant, string $eppCode): void {}
            public function renew(Registrant $registrant, int $years = 1): void {}
            public function getNameservers(Registrant $registrant): array { return []; }
            public function setNameservers(Registrant $registrant, array $nameservers): void {}
            public function syncStatus(Registrant $registrant): array { return ['status' => 'active', 'expires_at' => null]; }
        };

        $manager = Mockery::mock(PluginManager::class);
        $manager->shouldReceive('bootInstance')->once()->andReturn($validatingRegistrar);
        $service = new RegistrarService($manager);

        $error = $service->validateBeforeCart($tld, 'blocked.com', 'transfer', 'EPP-999');

        $this->assertSame('Domain blocked by policy.', $error);
        $this->assertInstanceOf(DomainCheckoutContext::class, $validatingRegistrar->captured);
        $this->assertSame($tld->id, $validatingRegistrar->captured->tld->id);
        $this->assertSame('blocked.com', $validatingRegistrar->captured->domain);
        $this->assertSame('transfer', $validatingRegistrar->captured->type);
        $this->assertSame('EPP-999', $validatingRegistrar->captured->eppCode);

        $managerBasic = Mockery::mock(PluginManager::class);
        $managerBasic->shouldReceive('bootInstance')->once()->andReturn($basicRegistrar);
        $serviceBasic = new RegistrarService($managerBasic);

        $this->assertNull($serviceBasic->validateBeforeCart($tld, 'ok.com', 'register', null));
    }
}
