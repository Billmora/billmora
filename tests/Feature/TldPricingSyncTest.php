<?php

namespace Tests\Feature;

use App\Contracts\Registrar\SyncsTldPricing;
use App\Models\Currency;
use App\Models\Plugin;
use App\Models\Tld;
use App\Models\TldPrice;
use App\Models\User;
use App\Services\PluginManager;
use App\Services\TldPricingSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Mockery;
use Plugins\Registrars\Namecheap\NamecheapRegistrar;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class TldPricingSyncTest extends TestCase
{
    use RefreshDatabase;

    private Currency $usd;
    private Currency $idr;
    private Plugin $plugin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->usd = Currency::create([
            'code' => 'USD',
            'prefix' => '$',
            'suffix' => '',
            'format' => '1,234.56',
            'base_rate' => 1.0,
            'is_default' => true,
        ]);

        $this->idr = Currency::create([
            'code' => 'IDR',
            'prefix' => 'Rp',
            'suffix' => '',
            'format' => '1,234',
            'base_rate' => 16000.0,
            'is_default' => false,
        ]);

        $this->plugin = Plugin::create([
            'provider' => 'Namecheap',
            'name' => 'Namecheap',
            'type' => 'registrar',
            'is_active' => true,
            'config' => [
                'api_user' => 'apiuser',
                'api_key' => 'apikey',
                'client_ip' => '203.0.113.10',
                'sandbox' => false,
            ],
        ]);
    }

    public function test_namecheap_get_tld_pricing_merges_register_transfer_and_renew_one_year_rates(): void
    {
        Http::fake([
            'https://api.namecheap.com/xml.response*' => function ($request) {
                $action = $request['ActionName'] ?? '';
                $prices = match ($action) {
                    'REGISTER' => '<Product Name="com"><Price Duration="1" DurationType="YEAR" YourPrice="10.28" RegularPrice="13.98" Currency="USD"/><Price Duration="2" DurationType="YEAR" YourPrice="20.56" RegularPrice="27.96" Currency="USD"/></Product><Product Name="net"><Price Duration="1" DurationType="YEAR" YourPrice="11.50" RegularPrice="14.98" Currency="USD"/></Product>',
                    'TRANSFER' => '<Product Name="com"><Price Duration="1" DurationType="YEAR" YourPrice="9.98" RegularPrice="10.98" Currency="USD"/></Product>',
                    'RENEW' => '<Product Name="com"><Price Duration="1" DurationType="YEAR" YourPrice="14.58" RegularPrice="15.98" Currency="USD"/><Price Duration="1" DurationType="MONTH" YourPrice="99.00" Currency="USD"/></Product><Product Name="net"><Price Duration="1" DurationType="YEAR" YourPrice="12.50" RegularPrice="15.00" Currency="USD"/></Product>',
                    default => '',
                };

                return Http::response(
                    '<?xml version="1.0" encoding="utf-8"?>
                    <ApiResponse Status="OK"><CommandResponse>
                        <UserGetPricingResult><ProductType Name="domain"><ProductCategory Name="' . strtolower($action) . '">' . $prices . '</ProductCategory></ProductType></UserGetPricingResult>
                    </CommandResponse></ApiResponse>'
                );
            },
        ]);

        $registrar = new NamecheapRegistrar($this->app);
        $registrar->setInstanceConfig($this->plugin->config);

        $pricing = $registrar->getTldPricing();

        $this->assertSame([
            'com' => [
                'currency' => 'USD',
                'register_price' => 10.28,
                'transfer_price' => 9.98,
                'renew_price' => 14.58,
            ],
            'net' => [
                'currency' => 'USD',
                'register_price' => 11.50,
                'transfer_price' => 0.0,
                'renew_price' => 12.50,
            ],
        ], $pricing);
    }

    public function test_sync_service_applies_markup_currency_conversion_and_rounding(): void
    {
        $service = new TldPricingSyncService();

        // Percent markup + dot_99 rounding in USD: 10.28 * 1.20 = 12.336 -> 12.99
        $this->assertSame(
            12.99,
            $service->calculateFinalPrice(10.28, 'percent', 20, 'dot_99', $this->usd, $this->usd)
        );

        // Conversion USD -> IDR + 10% markup + nearest_1000 rounding: 10 * 16000 * 1.10 = 176000
        $this->assertSame(
            176000.0,
            $service->calculateFinalPrice(10.0, 'percent', 10, 'nearest_1000', $this->usd, $this->idr)
        );

        // Fixed markup + ceil rounding
        $this->assertSame(
            14.0,
            $service->calculateFinalPrice(10.20, 'fixed', 3.0, 'ceil', $this->usd, $this->usd)
        );
    }

    public function test_sync_service_creates_new_tlds_and_updates_existing_prices_without_overwriting_registrar(): void
    {
        $otherPlugin = Plugin::create([
            'provider' => 'Handreg',
            'name' => 'Handreg',
            'type' => 'registrar',
            'is_active' => true,
            'config' => [],
        ]);

        $existingCom = Tld::create([
            'tld' => 'com',
            'plugin_id' => $otherPlugin->id,
            'status' => 'visible',
        ]);

        $remotePricing = [
            'com' => ['currency' => 'USD', 'register_price' => 10.0, 'transfer_price' => 9.0, 'renew_price' => 14.0],
            'dev' => ['currency' => 'USD', 'register_price' => 12.0, 'transfer_price' => 12.0, 'renew_price' => 15.0],
        ];

        $service = new TldPricingSyncService();
        $stats = $service->sync(
            plugin: $this->plugin,
            remotePricing: $remotePricing,
            selectedTlds: ['com', 'dev', 'missing'],
            targetCurrencies: collect([$this->usd, $this->idr]),
            options: [
                'markup_type' => 'percent',
                'markup_value' => 10,
                'rounding' => 'none',
                'default_status' => 'hidden',
                'assign_registrar' => false,
            ],
        );

        $this->assertSame(['created' => 1, 'updated' => 1, 'skipped' => 1], $stats);

        $existingCom->refresh();
        $this->assertSame($otherPlugin->id, $existingCom->plugin_id);
        $this->assertSame('visible', $existingCom->status);

        $dev = Tld::where('tld', 'dev')->firstOrFail();
        $this->assertSame($this->plugin->id, $dev->plugin_id);
        $this->assertSame('hidden', $dev->status);

        $comUsd = TldPrice::where('tld_id', $existingCom->id)->where('currency', 'USD')->firstOrFail();
        $this->assertEquals(11.00, (float) $comUsd->register_price);
        $this->assertEquals(9.90, (float) $comUsd->transfer_price);
        $this->assertEquals(15.40, (float) $comUsd->renew_price);

        $devIdr = TldPrice::where('tld_id', $dev->id)->where('currency', 'IDR')->firstOrFail();
        $this->assertEquals(211200.00, (float) $devIdr->register_price);
    }

    public function test_admin_sync_controller_previews_and_persists_selected_tlds(): void
    {
        Permission::firstOrCreate(['name' => 'tlds.update']);
        $admin = User::create([
            'first_name' => 'Admin',
            'last_name' => 'Root',
            'email' => 'admin@example.com',
            'password' => 'secret123',
            'status' => 'active',
            'is_root_admin' => true,
        ]);

        Cache::flush();

        $fakeRegistrar = new class implements SyncsTldPricing {
            public function getTldPricing(): array
            {
                return [
                    'com' => ['currency' => 'USD', 'register_price' => 10.0, 'transfer_price' => 10.0, 'renew_price' => 12.0],
                    'io' => ['currency' => 'USD', 'register_price' => 30.0, 'transfer_price' => 30.0, 'renew_price' => 35.0],
                ];
            }
        };

        $manager = Mockery::mock(PluginManager::class);
        $manager->shouldReceive('bootInstance')->andReturn($fakeRegistrar);
        $manager->shouldReceive('getNavigationAdmin')->andReturn([]);
        $this->app->instance(PluginManager::class, $manager);

        $previewResponse = $this->actingAs($admin)
            ->withSession(['2fa_passed' => true])
            ->get(route('admin.tlds.sync', [
                'registrar_id' => $this->plugin->id,
                'currencies' => ['USD'],
                'markup_type' => 'percent',
                'markup_value' => 20,
                'rounding' => 'dot_99',
                'default_status' => 'hidden',
                'search' => 'io',
            ]));

        $previewResponse->assertOk();
        $previewResponse->assertSee('io');
        $previewResponse->assertSee('36.99');

        // Comma-separated search matches exact TLD segments without substring false positives.
        $multiSearch = app(TldPricingSyncService::class)->buildPreview(
            plugin: $this->plugin,
            remotePricing: [
                'com' => ['currency' => 'USD', 'register_price' => 10.0, 'transfer_price' => 10.0, 'renew_price' => 12.0],
                'net' => ['currency' => 'USD', 'register_price' => 11.0, 'transfer_price' => 11.0, 'renew_price' => 13.0],
                'in.net' => ['currency' => 'USD', 'register_price' => 8.0, 'transfer_price' => 8.0, 'renew_price' => 10.0],
                'kinetic' => ['currency' => 'USD', 'register_price' => 22.0, 'transfer_price' => 22.0, 'renew_price' => 22.0],
                'io' => ['currency' => 'USD', 'register_price' => 30.0, 'transfer_price' => 30.0, 'renew_price' => 35.0],
            ],
            targetCurrencies: collect([$this->usd]),
            search: '.com, net, io',
        );
        $this->assertSame(['com', 'in.net', 'io', 'net'], array_column($multiSearch, 'tld'));

        $storeResponse = $this->actingAs($admin)
            ->withSession(['2fa_passed' => true])
            ->post(route('admin.tlds.sync.store'), [
                'registrar_id' => $this->plugin->id,
                'currencies' => ['USD'],
                'markup_type' => 'percent',
                'markup_value' => 20,
                'rounding' => 'dot_99',
                'default_status' => 'hidden',
                'selected_tlds' => ['io'],
            ]);

        $storeResponse->assertRedirect();
        $storeResponse->assertSessionHas('success');

        $tld = Tld::where('tld', 'io')->firstOrFail();
        $this->assertSame('hidden', $tld->status);
        $this->assertEquals(36.99, (float) $tld->prices()->where('currency', 'USD')->firstOrFail()->register_price);
        $this->assertDatabaseMissing('tlds', ['tld' => 'com']);
    }
}
