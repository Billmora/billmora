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
use Plugins\Registrars\Namecheap\NamecheapRegistrar;
use Tests\TestCase;

class NamecheapRegistrarTest extends TestCase
{
    use RefreshDatabase;

    private NamecheapRegistrar $registrar;
    private Plugin $plugin;
    private User $user;
    private Tld $tldCom;
    private Tld $tldCoId;

    protected function setUp(): void
    {
        parent::setUp();

        Event::fake([
            \App\Events\Order\Created::class,
            \App\Events\Registrant\Created::class,
        ]);

        $this->plugin = Plugin::create([
            'provider' => 'Namecheap',
            'name' => 'Namecheap',
            'type' => 'registrar',
            'is_active' => true,
            'config' => [
                'api_user' => 'secret_user',
                'api_key' => 'super_secret_key',
                'username' => 'reseller_account',
                'client_ip' => '203.0.113.10',
                'sandbox' => false,
                'enable_whois_privacy' => true,
            ],
        ]);

        $this->registrar = new NamecheapRegistrar($this->app);
        $this->registrar->setInstanceConfig($this->plugin->config);
        $this->registrar->setPluginModel($this->plugin);

        $this->user = User::create([
            'first_name' => 'Budi',
            'last_name' => 'Santoso',
            'email' => 'budi@example.com',
            'password' => 'secret123',
            'status' => 'active',
        ]);

        $this->tldCom = Tld::create([
            'tld' => '.com',
            'plugin_id' => $this->plugin->id,
            'min_years' => 1,
            'max_years' => 10,
            'status' => 'visible',
        ]);

        $this->tldCoId = Tld::create([
            'tld' => '.co.id',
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
            'company_name' => 'PT Contoh',
            'street_address_1' => 'Jl. Sudirman No. 1',
            'street_address_2' => 'Lt. 5',
            'city' => 'Jakarta',
            'state' => 'DKI Jakarta',
            'postcode' => '10220',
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
            'years' => 3,
            'currency' => 'USD',
            'price' => 30,
            'status' => 'pending',
            'nameservers' => ['ns1.example.net', 'ns2.example.net'],
            'configuration' => [],
        ], $overrides));
    }

    public function test_test_connection_succeeds_and_uses_custom_username(): void
    {
        Http::fake([
            'https://api.namecheap.com/xml.response*' => Http::response(
                '<?xml version="1.0" encoding="utf-8"?>
                <ApiResponse Status="OK"><Errors/><CommandResponse Type="namecheap.users.getBalances"><UserGetBalancesResult Currency="USD" AvailableBalance="150.00"/></CommandResponse></ApiResponse>'
            ),
        ]);

        $this->assertTrue($this->registrar->testConnection($this->plugin->config));

        Http::assertSent(function ($request) {
            return str_contains($request->url(), 'https://api.namecheap.com/xml.response')
                && $request['ApiUser'] === 'secret_user'
                && $request['UserName'] === 'reseller_account'
                && $request['Command'] === 'namecheap.users.getBalances';
        });
    }

    public function test_api_errors_collect_all_messages_and_redact_sensitive_payload(): void
    {
        Log::spy();

        Http::fake([
            'https://api.namecheap.com/xml.response*' => Http::response(
                '<?xml version="1.0" encoding="utf-8"?>
                <ApiResponse Status="ERROR">
                    <Errors>
                        <Error Number="1011150">Invalid request IP</Error>
                        <Error Number="1011102">API Key is invalid</Error>
                    </Errors>
                    <CommandResponse/>
                </ApiResponse>'
            ),
        ]);

        try {
            $this->registrar->testConnection($this->plugin->config);
            $this->fail('Expected RegistrarException was not thrown.');
        } catch (RegistrarException $e) {
            $this->assertStringContainsString('[1011150] Invalid request IP', $e->getMessage());
            $this->assertStringContainsString('[1011102] API Key is invalid', $e->getMessage());
        }

        Log::shouldHaveReceived('error')->withArgs(function ($message, $context) {
            return ($context['params']['ApiKey'] ?? null) === '[REDACTED]'
                && ($context['params']['ApiUser'] ?? null) === '[REDACTED]'
                && ($context['params']['UserName'] ?? null) === '[REDACTED]';
        });
    }

    public function test_validate_before_cart_handles_available_taken_premium_and_transfer(): void
    {
        Http::fakeSequence()
            ->push('<ApiResponse Status="OK"><CommandResponse><DomainCheckResult Domain="free.com" Available="true" IsPremiumName="false"/></CommandResponse></ApiResponse>')
            ->push('<ApiResponse Status="OK"><CommandResponse><DomainCheckResult Domain="taken.com" Available="false" IsPremiumName="false"/></CommandResponse></ApiResponse>')
            ->push('<ApiResponse Status="OK"><CommandResponse><DomainCheckResult Domain="gold.com" Available="true" IsPremiumName="true" PremiumRegistrationPrice="2500.00"/></CommandResponse></ApiResponse>')
            ->push('<ApiResponse Status="OK"><CommandResponse><DomainCheckResult Domain="notreg.com" Available="true" IsPremiumName="false"/></CommandResponse></ApiResponse>')
            ->push('<ApiResponse Status="OK"><CommandResponse><DomainCheckResult Domain="xfer.com" Available="false" IsPremiumName="false"/></CommandResponse></ApiResponse>');

        $this->assertNull($this->registrar->validateBeforeCart(new DomainCheckoutContext($this->tldCom, 'free.com', 'register')));
        $this->assertStringContainsString('already registered', (string) $this->registrar->validateBeforeCart(new DomainCheckoutContext($this->tldCom, 'taken.com', 'register')));
        $this->assertStringContainsString('premium', (string) $this->registrar->validateBeforeCart(new DomainCheckoutContext($this->tldCom, 'gold.com', 'register')));
        $this->assertStringContainsString('EPP', (string) $this->registrar->validateBeforeCart(new DomainCheckoutContext($this->tldCom, 'xfer.com', 'transfer', '')));
        $this->assertStringContainsString('does not appear to be registered', (string) $this->registrar->validateBeforeCart(new DomainCheckoutContext($this->tldCom, 'notreg.com', 'transfer', 'VALIDEPP123')));
        $this->assertNull($this->registrar->validateBeforeCart(new DomainCheckoutContext($this->tldCom, 'xfer.com', 'transfer', 'VALIDEPP123')));
    }

    public function test_create_uses_registrant_years_billing_contacts_epp_phone_nameservers_and_whoisguard(): void
    {
        $this->createBilling();
        $registrant = $this->createRegistrant(['years' => 3]);

        Http::fake([
            'https://api.namecheap.com/xml.response' => Http::response(
                '<ApiResponse Status="OK"><CommandResponse>
                    <DomainCreateResult Domain="example.com" Registered="true" DomainID="78901" OrderID="55512" WhoisguardEnable="true"/>
                </CommandResponse></ApiResponse>'
            ),
        ]);

        $this->registrar->create($registrant);

        Http::assertSent(function ($request) {
            return $request->method() === 'POST'
                && $request['Command'] === 'namecheap.domains.create'
                && (int) $request['Years'] === 3
                && $request['RegistrantFirstName'] === 'Budi'
                && $request['RegistrantLastName'] === 'Santoso'
                && $request['RegistrantAddress1'] === 'Jl. Sudirman No. 1'
                && $request['RegistrantAddress2'] === 'Lt. 5'
                && $request['RegistrantOrganizationName'] === 'PT Contoh'
                && $request['RegistrantCountry'] === 'ID'
                && $request['RegistrantPhone'] === '+62.81234567890'
                && $request['Nameservers'] === 'ns1.example.net,ns2.example.net'
                && $request['AddFreeWhoisguard'] === 'yes'
                && $request['WGEnabled'] === 'yes';
        });

        $registrant->refresh();
        $this->assertSame('78901', $registrant->configuration['namecheap_domain_id']);
        $this->assertSame('55512', $registrant->configuration['namecheap_order_id']);
        $this->assertTrue($registrant->configuration['whois_privacy']);
    }

    public function test_create_fails_fast_when_billing_profile_is_missing_or_incomplete(): void
    {
        $registrant = $this->createRegistrant();

        $this->expectException(RegistrarException::class);
        $this->expectExceptionMessage('billing profile is incomplete');

        $this->registrar->create($registrant);
    }

    public function test_nameservers_split_multi_part_tld_accurately(): void
    {
        $registrant = $this->createRegistrant([
            'tld_id' => $this->tldCoId->id,
            'domain' => 'mybrand.co.id',
        ]);

        Http::fakeSequence()
            ->push('<ApiResponse Status="OK"><CommandResponse><DomainDNSGetListResult><Nameserver>dns1.example.id</Nameserver><Nameserver>dns2.example.id</Nameserver></DomainDNSGetListResult></CommandResponse></ApiResponse>')
            ->push('<ApiResponse Status="OK"><CommandResponse><DomainDNSSetCustomResult Updated="true"/></CommandResponse></ApiResponse>');

        $this->assertSame(['dns1.example.id', 'dns2.example.id'], $this->registrar->getNameservers($registrant));

        $this->registrar->setNameservers($registrant, ['ns1.brand.id', 'ns2.brand.id']);

        Http::assertSent(function ($request) {
            return $request['Command'] === 'namecheap.domains.dns.setCustom'
                && $request['SLD'] === 'mybrand'
                && $request['TLD'] === 'co.id'
                && $request['Nameservers'] === 'ns1.brand.id,ns2.brand.id';
        });
    }

    public function test_sync_status_parses_mm_dd_yyyy_and_completes_pending_transfer(): void
    {
        $registrant = $this->createRegistrant([
            'status' => 'pending_transfer',
            'configuration' => ['namecheap_transfer_id' => '99123'],
        ]);

        Http::fakeSequence()
            ->push('<ApiResponse Status="OK"><CommandResponse><TransferGetStatusResult TransferID="99123" StatusID="5"/></CommandResponse></ApiResponse>')
            ->push('<ApiResponse Status="OK"><CommandResponse>
                <DomainGetInfoResult IsExpired="false">
                    <DomainDetails><ExpiredDate>04/21/2028</ExpiredDate></DomainDetails>
                    <Whoisguard Enabled="true"><ID>445566</ID></Whoisguard>
                </DomainGetInfoResult>
            </CommandResponse></ApiResponse>');

        $result = $this->registrar->syncStatus($registrant);

        $this->assertSame('active', $result['status']);
        $this->assertSame('2028-04-21 00:00:00', $result['expires_at']);

        $registrant->refresh();
        $this->assertTrue($registrant->configuration['whois_privacy']);
        $this->assertSame('445566', $registrant->configuration['namecheap_whoisguard_id']);
    }

    public function test_client_actions_toggle_whoisguard_and_registrar_lock(): void
    {
        $registrant = $this->createRegistrant([
            'status' => 'active',
            'configuration' => [
                'namecheap_whoisguard_id' => '445566',
                'whois_privacy' => false,
                'registrar_lock' => true,
            ],
        ]);

        Http::fakeSequence()
            ->push('<ApiResponse Status="OK"><CommandResponse><WhoisguardEnableResult IsSuccess="true"/></CommandResponse></ApiResponse>')
            ->push('<ApiResponse Status="OK"><CommandResponse><DomainSetRegistrarLockResult IsSuccess="true"/></CommandResponse></ApiResponse>');

        $privacyMsg = $this->registrar->handleClientAction($registrant, 'whois_privacy');
        $this->assertSame('WHOIS Privacy has been enabled.', $privacyMsg);

        $registrant->refresh();
        $this->assertTrue($registrant->configuration['whois_privacy']);

        $lockMsg = $this->registrar->handleClientAction($registrant, 'registrar_lock');
        $this->assertSame('Domain transfer lock has been disabled.', $lockMsg);

        $registrant->refresh();
        $this->assertFalse($registrant->configuration['registrar_lock']);
    }

    public function test_communication_exception_wraps_in_registrar_exception_with_properties(): void
    {
        Http::fake([
            'https://api.namecheap.com/xml.response*' => function () {
                throw new \Illuminate\Http\Client\ConnectionException(
                    'cURL error 28: Connection timeout for https://api.namecheap.com/xml.response?ApiUser=secret_user&ApiKey=super_secret_key&UserName=reseller_account'
                );
            },
        ]);

        try {
            $this->registrar->testConnection($this->plugin->config);
            $this->fail('Expected RegistrarException was not thrown.');
        } catch (RegistrarException $e) {
            $this->assertStringContainsString('Namecheap Communication Error', $e->getMessage());
            $this->assertStringNotContainsString('super_secret_key', $e->getMessage());
            $this->assertStringNotContainsString('secret_user', $e->getMessage());
            $this->assertStringContainsString('ApiKey=[REDACTED]', $e->getMessage());
            $this->assertSame(['command' => 'namecheap.users.getBalances'], $e->getProperties());
            $this->assertNull($e->getPrevious());
        }
    }
}
