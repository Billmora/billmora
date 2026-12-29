<?php

namespace Tests\Feature;

use App\Exceptions\RegistrarException;
use App\Models\Plugin;
use App\Models\Registrant;
use App\Models\Tld;
use App\Models\User;
use App\Models\UserBilling;
use App\Support\DomainCheckoutContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Plugins\Registrars\Rdash\RdashRegistrar;
use Tests\TestCase;

class RdashRegistrarTest extends TestCase
{
    use RefreshDatabase;

    private RdashRegistrar $registrar;
    private Plugin $plugin;
    private User $user;
    private Tld $tldCoId;

    protected function setUp(): void
    {
        parent::setUp();

        Event::fake([
            \App\Events\Order\Created::class,
            \App\Events\Registrant\Created::class,
        ]);

        $this->plugin = Plugin::create([
            'provider' => 'Rdash',
            'name' => 'RDASH (RNA.id)',
            'type' => 'registrar',
            'is_active' => true,
            'config' => [
                'reseller_id' => '1234',
                'api_key' => 'super_secret_rdash_key',
                'sandbox' => false,
                'enable_whois_privacy' => false,
            ],
        ]);

        $this->registrar = new RdashRegistrar($this->app);
        $this->registrar->setInstanceConfig($this->plugin->config);
        $this->registrar->setPluginModel($this->plugin);

        $this->user = User::create([
            'first_name' => 'Budi',
            'last_name' => 'Santoso',
            'email' => 'budi@example.com',
            'password' => 'secret123',
            'status' => 'active',
        ]);

        $this->tldCoId = Tld::create([
            'tld' => 'co.id',
            'plugin_id' => $this->plugin->id,
            'min_years' => 1,
            'max_years' => 10,
            'status' => 'visible',
        ]);
    }

    private function createBilling(array $overrides = []): UserBilling
    {
        return UserBilling::create(array_merge([
            'user_id' => $this->user->id,
            'phone_number' => '081234567890',
            'company_name' => 'PT Contoh',
            'street_address_1' => 'Jl. Malioboro 1',
            'city' => 'Yogyakarta',
            'state' => 'DI Yogyakarta',
            'postcode' => '55213',
            'country' => 'ID',
        ], $overrides));
    }

    private function createRegistrant(array $overrides = []): Registrant
    {
        return Registrant::create(array_merge([
            'user_id' => $this->user->id,
            'tld_id' => $this->tldCoId->id,
            'plugin_id' => $this->plugin->id,
            'domain' => 'contoh.co.id',
            'registration_type' => 'register',
            'years' => 2,
            'currency' => 'IDR',
            'price' => 200000,
            'status' => 'pending',
            'nameservers' => ['ns1.example.id', 'ns2.example.id'],
            'configuration' => [],
        ], $overrides));
    }

    public function test_test_connection_uses_http_basic_auth_on_account_profile(): void
    {
        Http::fake([
            'https://api.rdash.id/v1/account/profile' => Http::response([
                'success' => true,
                'data' => ['id' => 1, 'name' => 'PT Reseller'],
            ]),
            'https://api.sandbox-rdash.id/v1/account/profile' => Http::response([
                'success' => true,
                'data' => ['id' => 2, 'name' => 'PT Sandbox'],
            ]),
        ]);

        $this->assertTrue($this->registrar->testConnection($this->plugin->config));
        $this->assertTrue($this->registrar->testConnection(array_merge($this->plugin->config, ['sandbox' => true])));

        Http::assertSent(function ($request) {
            return $request->method() === 'GET'
                && $request->url() === 'https://api.rdash.id/v1/account/profile'
                && $request->hasHeader('Authorization', 'Basic ' . base64_encode('1234:super_secret_rdash_key'));
        });

        Http::assertSent(function ($request) {
            return $request->method() === 'GET'
                && $request->url() === 'https://api.sandbox-rdash.id/v1/account/profile'
                && $request->hasHeader('Authorization', 'Basic ' . base64_encode('1234:super_secret_rdash_key'));
        });
    }

    public function test_non_json_response_includes_status_and_content_type_details(): void
    {
        Log::spy();

        Http::fake([
            'https://api.sandbox-rdash.id/v1/account/profile' => Http::response(
                '<html><title>Login</title><body>Please sign in</body></html>',
                200,
                ['Content-Type' => 'text/html; charset=UTF-8'],
            ),
        ]);

        try {
            $this->registrar->testConnection(array_merge($this->plugin->config, ['sandbox' => true]));
            $this->fail('Expected RegistrarException for non-JSON response.');
        } catch (RegistrarException $e) {
            $this->assertStringContainsString('HTTP 200', $e->getMessage());
            $this->assertStringContainsString('text/html', $e->getMessage());
            $this->assertStringContainsString('https://api.sandbox-rdash.id/v1/account/profile', $e->getMessage());
            $this->assertStringNotContainsString('super_secret_rdash_key', $e->getMessage());
        }

        Log::shouldHaveReceived('error')->once();
    }

    public function test_validation_errors_and_communication_errors_are_wrapped_and_redacted(): void
    {
        Log::spy();

        Http::fake([
            'https://api.rdash.id/v1/domains' => Http::response([
                'message' => 'The given data was invalid.',
                'errors' => [
                    'voice' => ['The voice must be at least 9 characters.'],
                ],
            ], 422),
        ]);

        try {
            $registrant = $this->createRegistrant(['configuration' => ['rdash_customer_id' => 77]]);
            $this->registrar->create($registrant);
            $this->fail('Expected RegistrarException was not thrown.');
        } catch (RegistrarException $e) {
            $this->assertStringContainsString('The given data was invalid.', $e->getMessage());
            $this->assertStringContainsString('voice: The voice must be at least 9 characters.', $e->getMessage());
            $this->assertSame(['endpoint' => '/domains', 'status' => 422], $e->getProperties());
        }

        Log::shouldHaveReceived('error')->once();
    }

    public function test_get_tld_pricing_paginates_and_normalizes_active_extensions(): void
    {
        Http::fake(function ($request) {
            $page = (int) ($request['page'] ?? 1);

            if ($page === 1) {
                return Http::response([
                    'data' => [
                        [
                            'domain_extension' => ['extension' => '.co.id', 'status' => 1],
                            'currency' => 'IDR',
                            'registration' => ['1' => 100000, '2' => 200000],
                            'renewal' => ['1' => '110000'],
                            'transfer' => '100000.00',
                        ],
                        [
                            'domain_extension' => ['extension' => '.dead.id', 'status' => 0],
                            'currency' => 'IDR',
                            'registration' => ['1' => 50000],
                            'renewal' => ['1' => '50000'],
                            'transfer' => '50000.00',
                        ],
                    ],
                    'meta' => ['current_page' => 1, 'last_page' => 2],
                ]);
            }

            return Http::response([
                'data' => [
                    [
                        'domain_extension' => ['extension' => '.my.id', 'status' => 1],
                        'currency' => 'IDR',
                        'registration' => ['1' => 25000],
                        'renewal' => ['1' => 25000],
                        'transfer' => '25000.00',
                    ],
                ],
                'meta' => ['current_page' => 2, 'last_page' => 2],
            ]);
        });

        $pricing = $this->registrar->getTldPricing();

        $this->assertSame([
            'co.id' => [
                'currency' => 'IDR',
                'register_price' => 100000.0,
                'transfer_price' => 100000.0,
                'renew_price' => 110000.0,
            ],
            'my.id' => [
                'currency' => 'IDR',
                'register_price' => 25000.0,
                'transfer_price' => 25000.0,
                'renew_price' => 25000.0,
            ],
        ], $pricing);
    }

    public function test_check_availability_and_validate_before_cart_support_object_and_array_payloads(): void
    {
        Http::fakeSequence()
            ->push(['success' => true, 'data' => ['name' => 'free.co.id', 'available' => 1, 'is_premium_name' => false]])
            ->push(['success' => true, 'data' => [['name' => 'taken.co.id', 'available' => 0, 'is_premium_name' => false]]])
            ->push(['success' => true, 'data' => ['name' => 'cmd.id', 'available' => 1, 'is_premium_name' => true, 'premium_registration_price' => 14510000]])
            ->push(['success' => true, 'data' => ['name' => 'xfer.co.id', 'available' => 0, 'is_premium_name' => false]]);

        $this->assertNull($this->registrar->validateBeforeCart(new DomainCheckoutContext($this->tldCoId, 'free.co.id', 'register')));
        $this->assertStringContainsString('already registered', (string) $this->registrar->validateBeforeCart(new DomainCheckoutContext($this->tldCoId, 'taken.co.id', 'register')));
        $this->assertStringContainsString('premium', (string) $this->registrar->validateBeforeCart(new DomainCheckoutContext($this->tldCoId, 'cmd.id', 'register')));
        $this->assertStringContainsString('EPP', (string) $this->registrar->validateBeforeCart(new DomainCheckoutContext($this->tldCoId, 'xfer.co.id', 'transfer', '')));
        $this->assertNull($this->registrar->validateBeforeCart(new DomainCheckoutContext($this->tldCoId, 'xfer.co.id', 'transfer', 'AUTH12345')));
    }

    public function test_create_creates_customer_when_missing_and_registers_domain(): void
    {
        $this->createBilling();
        $registrant = $this->createRegistrant(['years' => 2]);

        Http::fake([
            'https://api.rdash.id/v1/customers*' => function ($request) {
                if ($request->method() === 'GET') {
                    return Http::response(['data' => []]);
                }

                return Http::response([
                    'success' => true,
                    'data' => ['id' => 88],
                ]);
            },
            'https://api.rdash.id/v1/domains' => Http::response([
                'success' => true,
                'data' => [
                    'id' => 269,
                    'whois_protection' => 0,
                    'is_locked' => 1,
                ],
            ]),
        ]);

        $this->registrar->create($registrant);

        Http::assertSent(function ($request) {
            return $request->method() === 'POST'
                && $request->url() === 'https://api.rdash.id/v1/customers'
                && $request['email'] === 'budi@example.com'
                && $request['organization'] === 'PT Contoh'
                && $request['country_code'] === 'ID';
        });

        Http::assertSent(function ($request) {
            return $request->method() === 'POST'
                && $request->url() === 'https://api.rdash.id/v1/domains'
                && $request['name'] === 'contoh.co.id'
                && (int) $request['period'] === 2
                && (int) $request['customer_id'] === 88
                && $request['nameserver[0]'] === 'ns1.example.id'
                && $request['nameserver[1]'] === 'ns2.example.id';
        });

        $registrant->refresh();
        $this->assertSame(88, $registrant->configuration['rdash_customer_id']);
        $this->assertSame(269, $registrant->configuration['rdash_domain_id']);
        $this->assertTrue($registrant->configuration['registrar_lock']);
    }

    public function test_create_fails_fast_when_billing_profile_is_missing(): void
    {
        Http::fake([
            'https://api.rdash.id/v1/customers*' => Http::response(['data' => []]),
        ]);

        $registrant = $this->createRegistrant();

        $this->expectException(RegistrarException::class);
        $this->expectExceptionMessage('billing profile is incomplete');

        $this->registrar->create($registrant);
    }

    public function test_transfer_renew_suspend_unsuspend_nameservers_sync_and_client_actions(): void
    {
        $registrant = $this->createRegistrant([
            'status' => 'active',
            'expires_at' => '2027-04-13 00:00:00',
            'configuration' => [
                'rdash_customer_id' => 88,
                'rdash_domain_id' => 269,
                'registrar_lock' => true,
                'whois_privacy' => false,
                'whois_privacy_purchased' => true,
            ],
        ]);

        Http::fake([
            'https://api.rdash.id/v1/domains/transfer' => Http::response(['success' => true, 'data' => ['id' => 300]]),
            'https://api.rdash.id/v1/domains/269/renew' => Http::response(['success' => true, 'data' => ['id' => 269]]),
            'https://api.rdash.id/v1/domains/269/suspended' => Http::response(['success' => true, 'data' => 'Success']),
            'https://api.rdash.id/v1/domains/269/ns' => Http::response(['success' => true, 'data' => ['id' => 269]]),
            'https://api.rdash.id/v1/domains/269/locked' => Http::response(['success' => true, 'data' => 'Success']),
            'https://api.rdash.id/v1/domains/269/whois-protection' => Http::response(['success' => true, 'data' => 'Success']),
            'https://api.rdash.id/v1/domains/269/auth_code' => Http::response(['success' => true, 'data' => '4oyxcvMDgXp']),
            'https://api.rdash.id/v1/domains/269' => Http::response([
                'success' => true,
                'data' => [
                    'id' => 269,
                    'status' => 1,
                    'status_label' => 'Active',
                    'expired_at' => '2028-04-13',
                    'nameserver_1' => 'ns1.rdash.id',
                    'nameserver_2' => 'ns2.rdash.id',
                    'is_locked' => 0,
                    'whois_protection' => 1,
                    'whois_protection_purchased' => 1,
                ],
            ]),
        ]);

        $this->registrar->transfer($registrant, 'EPP-12345');
        $registrant->update(['configuration' => array_merge($registrant->configuration, ['rdash_domain_id' => 269])]);

        $this->registrar->renew($registrant, 2);
        $this->registrar->suspend($registrant);
        $this->registrar->unsuspend($registrant);
        $this->assertSame(['ns1.rdash.id', 'ns2.rdash.id'], $this->registrar->getNameservers($registrant));
        $this->registrar->setNameservers($registrant, ['ns1.brand.id', 'ns2.brand.id']);

        $sync = $this->registrar->syncStatus($registrant);
        $this->assertSame('active', $sync['status']);
        $this->assertSame('2028-04-13 00:00:00', $sync['expires_at']);

        $this->assertSame('EPP Code: 4oyxcvMDgXp', $this->registrar->handleClientAction($registrant, 'epp_code'));
        $this->assertSame('Domain lock has been enabled.', $this->registrar->handleClientAction($registrant, 'registrar_lock'));
        $this->assertSame('WHOIS Privacy has been disabled.', $this->registrar->handleClientAction($registrant, 'whois_privacy'));

        Http::assertSent(function ($request) {
            return $request->method() === 'POST'
                && $request->url() === 'https://api.rdash.id/v1/domains/269/renew'
                && $request['current_date'] === '2027-04-13'
                && (int) $request['period'] === 2;
        });
    }
}
