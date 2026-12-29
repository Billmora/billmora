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
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Plugins\Registrars\ResellerClub\ResellerClubRegistrar;
use Tests\TestCase;

class ResellerClubRegistrarTest extends TestCase
{
    use RefreshDatabase;

    private ResellerClubRegistrar $registrar;
    private Plugin $plugin;
    private User $user;
    private Tld $tldCom;

    protected function setUp(): void
    {
        parent::setUp();

        Event::fake([
            \App\Events\Order\Created::class,
            \App\Events\Registrant\Created::class,
        ]);

        $this->plugin = Plugin::create([
            'provider' => 'ResellerClub',
            'name' => 'ResellerClub',
            'type' => 'registrar',
            'is_active' => true,
            'config' => [
                'reseller_id' => '998877',
                'api_key' => 'super_secret_rc_key',
                'sandbox' => true,
            ],
        ]);

        $this->registrar = new ResellerClubRegistrar($this->app);
        $this->registrar->setInstanceConfig($this->plugin->config);
        $this->registrar->setPluginModel($this->plugin);

        $this->user = User::create([
            'first_name' => 'Siti',
            'last_name' => 'Aminah',
            'email' => 'siti@example.com',
            'password' => 'secret123',
            'status' => 'active',
        ]);

        $this->tldCom = Tld::create([
            'tld' => 'com',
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
            'phone_number' => '0812-3456-7890',
            'company_name' => 'CV Nusantara',
            'street_address_1' => 'Jl. Asia Afrika No. 10',
            'city' => 'Bandung',
            'state' => 'Jawa Barat',
            'postcode' => '40111',
            'country' => 'ID',
        ], $overrides));
    }

    private function createRegistrant(array $overrides = []): Registrant
    {
        return Registrant::create(array_merge([
            'user_id' => $this->user->id,
            'tld_id' => $this->tldCom->id,
            'plugin_id' => $this->plugin->id,
            'domain' => 'example.com',
            'registration_type' => 'register',
            'years' => 2,
            'currency' => 'USD',
            'price' => 20,
            'status' => 'pending',
            'nameservers' => ['ns1.example.net', 'ns2.example.net'],
            'configuration' => [],
        ], $overrides));
    }

    public function test_test_connection_uses_sandbox_endpoint(): void
    {
        Http::fake([
            'https://test.httpapi.com/api/resellers/details.json*' => Http::response([
                'resellerid' => '998877',
                'sellingcurrencysymbol' => 'USD',
            ]),
        ]);

        $this->assertTrue($this->registrar->testConnection($this->plugin->config));

        Http::assertSent(fn ($req) => str_starts_with($req->url(), 'https://test.httpapi.com/api/resellers/details.json')
            && str_contains($req->url(), 'auth-userid=998877'));
    }

    public function test_cloudflare_403_and_communication_errors_are_clear_and_redacted(): void
    {
        Log::spy();

        Http::fakeSequence()
            ->push('<html><title>Attention Required! | Cloudflare</title></html>', 403)
            ->push(['status' => 'Failed', 'msg' => 'Minimum allowed TTL is 7200'], 200)
            ->whenEmpty(function () {
                throw new ConnectionException(
                    'cURL error 28 for https://test.httpapi.com/api/resellers/details.json?auth-userid=998877&api-key=super_secret_rc_key'
                );
            });

        try {
            $this->registrar->testConnection($this->plugin->config);
            $this->fail('Expected RegistrarException for Cloudflare 403.');
        } catch (RegistrarException $e) {
            $this->assertStringContainsString('Cloudflare WAF', $e->getMessage());
        }

        try {
            $this->registrar->testConnection($this->plugin->config);
            $this->fail('Expected RegistrarException for Failed status payload.');
        } catch (RegistrarException $e) {
            $this->assertStringContainsString('Minimum allowed TTL is 7200', $e->getMessage());
        }

        try {
            $this->registrar->testConnection($this->plugin->config);
            $this->fail('Expected RegistrarException for connection failure.');
        } catch (RegistrarException $e) {
            $this->assertStringNotContainsString('super_secret_rc_key', $e->getMessage());
            $this->assertStringContainsString('api-key=[REDACTED]', $e->getMessage());
            $this->assertSame(['endpoint' => '/resellers/details.json'], $e->getProperties());
            $this->assertNull($e->getPrevious());
        }

        Log::shouldHaveReceived('error')->times(3);
    }

    public function test_get_tld_pricing_maps_category_keys_to_normalized_tlds(): void
    {
        Http::fake([
            'https://test.httpapi.com/api/resellers/details.json*' => Http::response([
                'sellingcurrencysymbol' => 'USD',
            ]),
            'https://test.httpapi.com/api/products/category-keys-mapping.json*' => Http::response([
                'hosting' => ['linuxhosting'],
                'domorder' => [
                    ['domcno' => ['com']],
                    ['dotnet' => ['net']],
                    ['dotorg' => ['org']],
                    ['sunrisedonutsgroup1' => []],
                    ['thirdleveldotname' => ['*.name']],
                    ['personalizeddemo' => ['ec1', 'personalizeddemo']],
                    ['demodoteap' => ['eaptest1']],
                ],
            ]),
            'https://test.httpapi.com/api/products/reseller-cost-price.json*' => Http::response([
                'domcno' => [
                    '0' => [
                        'pricing' => [
                            'addnewdomain' => ['1' => '10.99'],
                            'addtransferdomain' => ['1' => '10.49'],
                            'renewdomain' => ['1' => '11.99'],
                        ],
                    ],
                ],
                'dotnet' => [
                    'addnewdomain' => ['1' => '10.99'],
                    'addtransferdomain' => ['1' => '10.49'],
                    'renewdomain' => ['1' => '11.99'],
                ],
                'dotorg' => [
                    'addnewdomain' => ['1' => '12.50'],
                    'transferdomain' => ['1' => '12.00'],
                    'renewdomain' => ['1' => '13.50'],
                ],
                'thirdleveldotname' => [
                    'addnewdomain' => ['1' => '9.00'],
                    'addtransferdomain' => ['1' => '9.00'],
                    'renewdomain' => ['1' => '9.00'],
                ],
                'personalizeddemo' => [
                    'addnewdomain' => ['1' => '0.99'],
                    'renewdomain' => ['1' => '0.99'],
                ],
                'demodoteap' => [
                    'addnewdomain' => ['1' => '55.00'],
                    'addtransferdomain' => ['1' => '55.00'],
                    'renewdomain' => ['1' => '55.00'],
                ],
            ]),
        ]);

        $pricing = $this->registrar->getTldPricing();

        $this->assertSame([
            'com' => ['currency' => 'USD', 'register_price' => 10.99, 'transfer_price' => 10.49, 'renew_price' => 11.99],
            'net' => ['currency' => 'USD', 'register_price' => 10.99, 'transfer_price' => 10.49, 'renew_price' => 11.99],
            'org' => ['currency' => 'USD', 'register_price' => 12.50, 'transfer_price' => 12.00, 'renew_price' => 13.50],
        ], $pricing);
    }

    public function test_validate_before_cart_handles_register_and_transfer(): void
    {
        Http::fakeSequence()
            ->push(['free.com' => ['status' => 'available', 'classkey' => 'domcno']])
            ->push(['taken.com' => ['status' => 'regthroughothers', 'classkey' => 'domcno']])
            ->push(['notreg.com' => ['status' => 'available', 'classkey' => 'domcno']])
            ->push(['xfer.com' => ['status' => 'regthroughothers', 'classkey' => 'domcno']]);

        $this->assertNull($this->registrar->validateBeforeCart(new DomainCheckoutContext($this->tldCom, 'free.com', 'register')));
        $this->assertStringContainsString('already registered', (string) $this->registrar->validateBeforeCart(new DomainCheckoutContext($this->tldCom, 'taken.com', 'register')));
        $this->assertStringContainsString('EPP', (string) $this->registrar->validateBeforeCart(new DomainCheckoutContext($this->tldCom, 'xfer.com', 'transfer', '')));
        $this->assertStringContainsString('does not appear to be registered', (string) $this->registrar->validateBeforeCart(new DomainCheckoutContext($this->tldCom, 'notreg.com', 'transfer', 'AUTH9876')));
        $this->assertNull($this->registrar->validateBeforeCart(new DomainCheckoutContext($this->tldCom, 'xfer.com', 'transfer', 'AUTH9876')));
    }

    public function test_create_signs_up_customer_creates_contact_and_registers_with_repeated_ns(): void
    {
        $this->createBilling();
        $registrant = $this->createRegistrant(['years' => 2]);

        Http::fake([
            'https://test.httpapi.com/api/customers/details.json*' => Http::response(['status' => 'ERROR', 'message' => 'Customer not found']),
            'https://test.httpapi.com/api/customers/signup.json*' => Http::response('556677'),
            'https://test.httpapi.com/api/contacts/default.json*' => Http::response(['Contact' => []]),
            'https://test.httpapi.com/api/contacts/add.json*' => Http::response('889900'),
            'https://test.httpapi.com/api/domains/register.json*' => Http::response([
                'entityid' => 12345678,
                'actionstatus' => 'Success',
            ]),
        ]);

        $this->registrar->create($registrant);

        Http::assertSent(function ($req) {
            return $req->method() === 'POST'
                && $req->url() === 'https://test.httpapi.com/api/domains/register.json'
                && str_contains($req->body(), 'ns=ns1.example.net&ns=ns2.example.net')
                && str_contains($req->body(), 'years=2')
                && str_contains($req->body(), 'invoice-option=NoInvoice');
        });

        $registrant->refresh();
        $this->assertSame(12345678, $registrant->configuration['rc_order_id']);
        $this->assertSame(556677, $registrant->configuration['rc_customer_id']);
        $this->assertSame(889900, $registrant->configuration['rc_contact_id']);
    }

    public function test_create_fails_fast_when_billing_profile_is_missing(): void
    {
        Http::fake([
            'https://test.httpapi.com/api/customers/details.json*' => Http::response(['status' => 'ERROR', 'message' => 'Not found']),
        ]);

        $registrant = $this->createRegistrant();

        $this->expectException(RegistrarException::class);
        $this->expectExceptionMessage('billing profile is incomplete');

        $this->registrar->create($registrant);
    }

    public function test_renew_suspend_unsuspend_nameservers_sync_and_client_actions(): void
    {
        $expTs = strtotime('2028-06-15 00:00:00 UTC');
        $registrant = $this->createRegistrant([
            'status' => 'active',
            'expires_at' => '2027-06-15 00:00:00',
            'configuration' => [
                'rc_order_id' => 12345678,
                'rc_customer_id' => 556677,
                'rc_contact_id' => 889900,
                'registrar_lock' => true,
                'whois_privacy' => false,
            ],
        ]);

        Http::fake([
            'https://test.httpapi.com/api/domains/renew.json*' => Http::response(['actionstatus' => 'Success']),
            'https://test.httpapi.com/api/orders/suspend.json*' => Http::response(['actionstatus' => 'Success']),
            'https://test.httpapi.com/api/orders/unsuspend.json*' => Http::response(['actionstatus' => 'Success']),
            'https://test.httpapi.com/api/domains/modify-ns.json*' => Http::response(['actionstatus' => 'Success']),
            'https://test.httpapi.com/api/domains/disable-theft-protection.json*' => Http::response(['actionstatus' => 'Success']),
            'https://test.httpapi.com/api/domains/modify-privacy-protection.json*' => Http::response(['actionstatus' => 'Success']),
            'https://test.httpapi.com/api/domains/details.json*' => Http::response([
                'currentstatus' => 'Active',
                'endtime' => $expTs,
                'orderstatus' => ['transferlock'],
                'isprivacyprotected' => 'true',
                'domsecret' => 'RC-EPP-SECRET',
                'ns1' => 'ns1.brand.net',
                'ns2' => 'ns2.brand.net',
            ]),
        ]);

        $this->registrar->renew($registrant, 2);
        $this->registrar->suspend($registrant);
        $this->registrar->unsuspend($registrant);
        $this->assertSame(['ns1.brand.net', 'ns2.brand.net'], $this->registrar->getNameservers($registrant));
        $this->registrar->setNameservers($registrant, ['ns1.new.net', 'ns2.new.net']);

        $sync = $this->registrar->syncStatus($registrant);
        $this->assertSame('active', $sync['status']);
        $this->assertSame(gmdate('Y-m-d H:i:s', $expTs), $sync['expires_at']);

        $this->assertSame('EPP Code: RC-EPP-SECRET', $this->registrar->handleClientAction($registrant, 'epp_code'));
        $this->assertSame('Domain transfer lock has been disabled.', $this->registrar->handleClientAction($registrant, 'registrar_lock'));
        $this->assertArrayNotHasKey('whois_privacy', $this->registrar->getClientAction($registrant));

        Http::assertSent(fn ($req) => $req->method() === 'POST'
            && $req->url() === 'https://test.httpapi.com/api/domains/modify-ns.json'
            && str_contains($req->body(), 'ns=ns1.new.net&ns=ns2.new.net'));
    }
}
