<?php

namespace Tests\Feature;

use App\Models\Currency;
use App\Models\Plugin;
use App\Models\Registrant;
use App\Models\Tld;
use App\Models\User;
use App\Services\RegistrarService;
use Billmora;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Plugins\Registrars\Handreg\HandregRegistrar;
use Plugins\Registrars\Namecheap\NamecheapRegistrar;
use Plugins\Registrars\Rdash\RdashRegistrar;
use Plugins\Registrars\ResellerClub\ResellerClubRegistrar;
use Tests\TestCase;

class DomainManagementWorkspacesTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;
    private User $otherUser;
    private Plugin $rdashPlugin;
    private Plugin $namecheapPlugin;
    private Plugin $rcPlugin;
    private Plugin $handregPlugin;
    private Tld $tld;

    protected function setUp(): void
    {
        parent::setUp();

        Event::fake([
            \App\Events\Order\Created::class,
            \App\Events\Registrant\Created::class,
        ]);

        Billmora::setGeneral([
            'company_maintenance' => false,
            'domain_registration_enabled' => true,
            'domain_transfer_enabled' => true,
        ]);

        Currency::create([
            'code' => 'USD',
            'prefix' => '$',
            'suffix' => 'USD',
            'format' => '1,234.56',
            'base_rate' => 1,
            'is_default' => true,
        ]);

        $this->owner = User::create([
            'first_name' => 'Owner',
            'last_name' => 'User',
            'email' => 'owner@example.com',
            'password' => 'secret123',
            'status' => 'active',
        ]);

        $this->otherUser = User::create([
            'first_name' => 'Other',
            'last_name' => 'User',
            'email' => 'other@example.com',
            'password' => 'secret123',
            'status' => 'active',
        ]);

        $this->rdashPlugin = Plugin::create([
            'provider' => 'Rdash',
            'name' => 'RDASH',
            'type' => 'registrar',
            'is_active' => true,
            'config' => ['reseller_id' => '82', 'api_key' => 'rdash_secret', 'sandbox' => true],
        ]);

        $this->namecheapPlugin = Plugin::create([
            'provider' => 'Namecheap',
            'name' => 'Namecheap',
            'type' => 'registrar',
            'is_active' => true,
            'config' => ['api_user' => 'ncuser', 'api_key' => 'nckey', 'client_ip' => '203.0.113.10', 'sandbox' => true],
        ]);

        $this->rcPlugin = Plugin::create([
            'provider' => 'ResellerClub',
            'name' => 'ResellerClub',
            'type' => 'registrar',
            'is_active' => true,
            'config' => ['reseller_id' => '998877', 'api_key' => 'rckey', 'sandbox' => true],
        ]);

        $this->handregPlugin = Plugin::create([
            'provider' => 'Handreg',
            'name' => 'Handreg',
            'type' => 'registrar',
            'is_active' => true,
            'config' => [],
        ]);

        $this->tld = Tld::create([
            'tld' => 'com',
            'plugin_id' => $this->rdashPlugin->id,
            'min_years' => 1,
            'max_years' => 10,
            'status' => 'visible',
        ]);
    }

    private function createRegistrant(Plugin $plugin, array $config = [], string $domain = 'example.com'): Registrant
    {
        return Registrant::create([
            'user_id' => $this->owner->id,
            'tld_id' => $this->tld->id,
            'plugin_id' => $plugin->id,
            'domain' => $domain,
            'registration_type' => 'register',
            'years' => 1,
            'currency' => 'USD',
            'price' => 10,
            'status' => 'active',
            'nameservers' => ['ns1.example.com', 'ns2.example.com'],
            'configuration' => $config,
        ]);
    }

    public function test_registrar_service_reports_capabilities_accurately(): void
    {
        $service = app(RegistrarService::class);

        $this->assertSame(
            ['nameservers' => false, 'dns' => false, 'forwarding' => false, 'child_nameservers' => false, 'default_nameservers' => false, 'whois' => false],
            $service->getCapabilities(new HandregRegistrar($this->app)),
        );

        foreach ([RdashRegistrar::class, NamecheapRegistrar::class, ResellerClubRegistrar::class] as $class) {
            $this->assertSame(
                ['nameservers' => true, 'dns' => true, 'forwarding' => true, 'child_nameservers' => true, 'default_nameservers' => true, 'whois' => true],
                $service->getCapabilities(new $class($this->app)),
            );
        }
    }

    public function test_handreg_domain_blocks_optional_management_routes_and_other_users_receive_404(): void
    {
        $registrant = $this->createRegistrant($this->handregPlugin);

        $this->actingAs($this->owner)
            ->get(route('client.registrants.nameservers.show', $registrant->registrant_number))
            ->assertRedirect(route('client.registrants.show', $registrant->registrant_number));

        $this->actingAs($this->owner)
            ->get(route('client.registrants.dns.show', $registrant->registrant_number))
            ->assertRedirect(route('client.registrants.show', $registrant->registrant_number));

        $this->actingAs($this->owner)
            ->get(route('client.registrants.forwarding.show', $registrant->registrant_number))
            ->assertRedirect(route('client.registrants.show', $registrant->registrant_number));

        $this->actingAs($this->owner)
            ->get(route('client.registrants.child-nameservers.show', $registrant->registrant_number))
            ->assertRedirect(route('client.registrants.show', $registrant->registrant_number));

        $this->actingAs($this->owner)
            ->get(route('client.registrants.whois.show', $registrant->registrant_number))
            ->assertRedirect(route('client.registrants.show', $registrant->registrant_number));

        $this->actingAs($this->otherUser)
            ->get(route('client.registrants.dns.show', $registrant->registrant_number))
            ->assertNotFound();

        $this->actingAs($this->otherUser)
            ->get(route('client.registrants.whois.show', $registrant->registrant_number))
            ->assertNotFound();
    }

    public function test_rdash_dns_forwarding_and_child_nameserver_routes_work_end_to_end(): void
    {
        $registrant = $this->createRegistrant($this->rdashPlugin, ['rdash_domain_id' => 269]);

        Http::fake([
            'https://api.sandbox-rdash.id/v1/domains/269/dns/record' => Http::response(['success' => true, 'data' => 'Deleted']),
            'https://api.sandbox-rdash.id/v1/domains/269/dns' => function ($request) {
                if ($request->method() === 'GET') {
                    return Http::response([
                        'success' => true,
                        'data' => [
                            ['prefix' => '@', 'name' => 'example.com.', 'type' => 'A', 'content' => '203.0.113.10', 'ttl' => 3600],
                        ],
                    ]);
                }

                return Http::response(['success' => true, 'data' => 'Saved']);
            },
            'https://api.sandbox-rdash.id/v1/domains/269/forwarding/15' => Http::response(['success' => true]),
            'https://api.sandbox-rdash.id/v1/domains/269/forwarding' => function ($request) {
                if ($request->method() === 'GET') {
                    return Http::response([
                        'success' => true,
                        'data' => [['id' => 15, 'from' => '@', 'to' => 'https://target.example.net']],
                    ]);
                }

                return Http::response(['success' => true]);
            },
            'https://api.sandbox-rdash.id/v1/domains/269/hosts/216' => Http::response(['success' => true]),
            'https://api.sandbox-rdash.id/v1/domains/269/hosts' => function ($request) {
                if ($request->method() === 'GET') {
                    return Http::response([
                        'data' => [['id' => 216, 'hostname' => 'ns1', 'ip_address' => '198.51.100.1']],
                    ]);
                }

                return Http::response(['success' => true, 'data' => ['id' => 217]]);
            },
        ]);

        $this->actingAs($this->owner)
            ->get(route('client.registrants.dns.show', $registrant->registrant_number))
            ->assertOk()
            ->assertSee('203.0.113.10');

        $this->actingAs($this->owner)
            ->post(route('client.registrants.dns.store', $registrant->registrant_number), [
                'name' => 'www',
                'type' => 'CNAME',
                'content' => 'example.com.',
                'ttl' => 1800,
            ])
            ->assertSessionHas('success');

        $this->actingAs($this->owner)
            ->delete(route('client.registrants.dns.destroy', $registrant->registrant_number), [
                'name' => '@',
                'type' => 'A',
                'content' => '203.0.113.10',
            ])
            ->assertSessionHas('success');

        $this->actingAs($this->owner)
            ->get(route('client.registrants.forwarding.show', $registrant->registrant_number))
            ->assertOk()
            ->assertSee('https://target.example.net');

        $this->actingAs($this->owner)
            ->post(route('client.registrants.forwarding.store', $registrant->registrant_number), [
                'from' => 'blog',
                'to' => 'https://blog.example.net',
            ])
            ->assertSessionHas('success');

        $this->actingAs($this->owner)
            ->delete(route('client.registrants.forwarding.destroy', [$registrant->registrant_number, 15]))
            ->assertSessionHas('success');

        $this->actingAs($this->owner)
            ->get(route('client.registrants.child-nameservers.show', $registrant->registrant_number))
            ->assertOk()
            ->assertSee('ns1.example.com')
            ->assertSee('198.51.100.1');

        $this->actingAs($this->owner)
            ->post(route('client.registrants.child-nameservers.store', $registrant->registrant_number), [
                'hostname' => 'ns2',
                'ip_address' => '198.51.100.2',
            ])
            ->assertSessionHas('success');

        $this->actingAs($this->owner)
            ->put(route('client.registrants.child-nameservers.update', [$registrant->registrant_number, 216]), [
                'hostname' => 'ns1',
                'ip_address' => '198.51.100.9',
            ])
            ->assertSessionHas('success');

        $this->actingAs($this->owner)
            ->delete(route('client.registrants.child-nameservers.destroy', [$registrant->registrant_number, 216]), [
                'hostname' => 'ns1',
            ])
            ->assertSessionHas('success');
    }

    public function test_namecheap_dns_forwarding_and_child_nameservers(): void
    {
        $registrant = $this->createRegistrant($this->namecheapPlugin);
        $nc = new NamecheapRegistrar($this->app);
        $nc->setInstanceConfig($this->namecheapPlugin->config);
        $nc->setPluginModel($this->namecheapPlugin);

        Http::fake(function ($request) {
            $command = $request->data()['Command'] ?? '';

            return match ($command) {
                'namecheap.domains.dns.getHosts' => Http::response(<<<'XML'
                    <ApiResponse Status="OK">
                      <CommandResponse Type="namecheap.domains.dns.getHosts">
                        <DomainDNSGetHostsResult Domain="example.com">
                          <host Name="@" Type="A" Address="203.0.113.10" MXPref="10" TTL="1800" />
                          <host Name="blog" Type="URL301" Address="https://blog.example.net" MXPref="10" TTL="1800" />
                        </DomainDNSGetHostsResult>
                      </CommandResponse>
                    </ApiResponse>
                XML),
                'namecheap.domains.dns.setHosts' => Http::response(<<<'XML'
                    <ApiResponse Status="OK">
                      <CommandResponse Type="namecheap.domains.dns.setHosts">
                        <DomainDNSSetHostsResult Domain="example.com" IsSuccess="true" />
                      </CommandResponse>
                    </ApiResponse>
                XML),
                'namecheap.domains.ns.create' => Http::response(<<<'XML'
                    <ApiResponse Status="OK">
                      <CommandResponse Type="namecheap.domains.ns.create">
                        <DomainNSCreateResult Domain="example.com" Nameserver="ns1.example.com" IP="198.51.100.1" IsSuccess="true" />
                      </CommandResponse>
                    </ApiResponse>
                XML),
                'namecheap.domains.ns.getInfo' => Http::response(<<<'XML'
                    <ApiResponse Status="OK">
                      <CommandResponse Type="namecheap.domains.ns.getInfo">
                        <DomainNSInfoResult Domain="example.com" Nameserver="ns1.example.com" IP="198.51.100.1" />
                      </CommandResponse>
                    </ApiResponse>
                XML),
                'namecheap.domains.ns.update' => Http::response(<<<'XML'
                    <ApiResponse Status="OK">
                      <CommandResponse Type="namecheap.domains.ns.update">
                        <DomainNSUpdateResult Domain="example.com" Nameserver="ns1.example.com" IsSuccess="true" />
                      </CommandResponse>
                    </ApiResponse>
                XML),
                'namecheap.domains.ns.delete' => Http::response(<<<'XML'
                    <ApiResponse Status="OK">
                      <CommandResponse Type="namecheap.domains.ns.delete">
                        <DomainNSDeleteResult Domain="example.com" Nameserver="ns1.example.com" IsSuccess="true" />
                      </CommandResponse>
                    </ApiResponse>
                XML),
                default => Http::response('<ApiResponse Status="ERROR"><Errors><Error Number="1">Unexpected</Error></Errors></ApiResponse>', 400),
            };
        });

        $records = $nc->getDnsRecords($registrant);
        $this->assertCount(1, $records);
        $this->assertSame('A', $records[0]['type']);

        $forwardings = $nc->getForwardings($registrant);
        $this->assertSame([['id' => 'blog', 'from' => 'blog', 'to' => 'https://blog.example.net']], $forwardings);

        $nc->addDnsRecord($registrant, ['name' => 'mail', 'type' => 'MX', 'content' => '10 mail.example.com.', 'ttl' => 3600]);
        $nc->setForwarding($registrant, '@', 'https://target.example.net');
        $nc->deleteForwarding($registrant, 'blog');

        $nc->addChildNameserver($registrant, 'ns1', '198.51.100.1');
        $registrant->refresh();
        $this->assertSame(['ns1'], $registrant->configuration['child_nameservers']);
        $this->assertSame([['id' => 'ns1', 'hostname' => 'ns1', 'ip_address' => '198.51.100.1']], $nc->getChildNameservers($registrant));
        $nc->updateChildNameserver($registrant, 'ns1', 'ns1', '198.51.100.9');
        $nc->deleteChildNameserver($registrant, 'ns1', 'ns1');
        $registrant->refresh();
        $this->assertSame([], $registrant->configuration['child_nameservers']);
    }

    public function test_use_default_nameservers_route_resets_namecheap_and_rdash(): void
    {
        $ncRegistrant = $this->createRegistrant($this->namecheapPlugin, [], 'ncdefault.com');
        $rdashRegistrant = $this->createRegistrant($this->rdashPlugin, ['rdash_domain_id' => 269], 'rdashdefault.com');

        Billmora::setGeneral([
            'domain_nameserver_1' => 'ns1.sandbox-rna.id',
            'domain_nameserver_2' => 'ns2.sandbox-rna.id',
        ]);

        Http::fake(function ($request) {
            $command = $request->data()['Command'] ?? '';
            if ($command === 'namecheap.domains.dns.setDefault') {
                return Http::response(<<<'XML'
                    <ApiResponse Status="OK">
                      <CommandResponse Type="namecheap.domains.dns.setDefault">
                        <DomainDNSSetDefaultResult Domain="ncdefault.com" Updated="true" />
                      </CommandResponse>
                    </ApiResponse>
                XML);
            }
            if ($command === 'namecheap.domains.dns.getList') {
                return Http::response(<<<'XML'
                    <ApiResponse Status="OK">
                      <CommandResponse Type="namecheap.domains.dns.getList">
                        <DomainDNSGetListResult Domain="ncdefault.com">
                          <Nameserver>dns1.registrar-servers.com</Nameserver>
                          <Nameserver>dns2.registrar-servers.com</Nameserver>
                        </DomainDNSGetListResult>
                      </CommandResponse>
                    </ApiResponse>
                XML);
            }

            return Http::response(['success' => true, 'data' => 'Updated']);
        });

        $this->actingAs($this->owner)
            ->post(route('client.registrants.nameservers.default', $ncRegistrant->registrant_number))
            ->assertSessionHas('success');

        $ncRegistrant->refresh();
        $this->assertSame(['dns1.registrar-servers.com', 'dns2.registrar-servers.com'], $ncRegistrant->nameservers);

        $this->actingAs($this->owner)
            ->post(route('client.registrants.nameservers.default', $rdashRegistrant->registrant_number))
            ->assertSessionHas('success');

        $rdashRegistrant->refresh();
        $this->assertSame(['ns1.sandbox-rna.id', 'ns2.sandbox-rna.id'], $rdashRegistrant->nameservers);

        Billmora::setGeneral([
            'domain_nameserver_1' => '',
            'domain_nameserver_2' => '',
        ]);

        $this->actingAs($this->owner)
            ->post(route('client.registrants.nameservers.default', $rdashRegistrant->registrant_number))
            ->assertSessionHas('error', __('client/registrants.nameservers.failed'));
    }

    public function test_whois_workspace_works_for_rdash_namecheap_and_resellerclub(): void
    {
        $rdashRegistrant = $this->createRegistrant($this->rdashPlugin, ['rdash_domain_id' => 269], 'rdashwhois.my.id');
        $ncRegistrant = $this->createRegistrant($this->namecheapPlugin, [], 'ncwhois.com');
        $rcRegistrant = $this->createRegistrant($this->rcPlugin, ['rc_order_id' => 123456], 'rcwhois.com');

        Http::fake([
            'https://api.sandbox-rdash.id/v1/domains/whois*' => Http::response([
                'success' => true,
                'data' => [
                    'status' => ['serverTransferProhibited'],
                    'dnssec' => 'Unsigned',
                    'created_at' => '2026-04-13 05:04:18',
                    'updated_at' => '',
                    'expired_at' => '2027-04-13 23:04:59',
                    'nameserver' => ['ns1.sandbox-rna.id', 'ns2.sandbox-rna.id'],
                ],
            ]),
            'https://api.sandbox.namecheap.com/xml.response' => function ($request) {
                $command = $request->data()['Command'] ?? '';
                if ($command === 'namecheap.domains.getInfo') {
                    return Http::response(<<<'XML'
                        <ApiResponse Status="OK">
                          <CommandResponse Type="namecheap.domains.getInfo">
                            <DomainGetInfoResult Status="Ok">
                              <DomainDetails>
                                <CreatedDate>04/13/2026</CreatedDate>
                                <ExpiredDate>04/13/2027</ExpiredDate>
                              </DomainDetails>
                              <DnsDetails>
                                <Nameserver>dns1.registrar-servers.com</Nameserver>
                                <Nameserver>dns2.registrar-servers.com</Nameserver>
                              </DnsDetails>
                            </DomainGetInfoResult>
                          </CommandResponse>
                        </ApiResponse>
                    XML);
                }

                return Http::response(<<<'XML'
                    <ApiResponse Status="OK">
                      <CommandResponse Type="namecheap.domains.getContacts">
                        <DomainContactsResult Domain="ncwhois.com">
                          <Registrant>
                            <FirstName>John</FirstName>
                            <LastName>Doe</LastName>
                            <OrganizationName>Acme</OrganizationName>
                            <EmailAddress>john@example.com</EmailAddress>
                            <Phone>+1.5551234567</Phone>
                            <Address1>123 Main St</Address1>
                            <City>Austin</City>
                            <StateProvince>TX</StateProvince>
                            <PostalCode>78701</PostalCode>
                            <Country>US</Country>
                          </Registrant>
                        </DomainContactsResult>
                      </CommandResponse>
                    </ApiResponse>
                XML);
            },
            'https://test.httpapi.com/api/domains/details.json*' => Http::response([
                'orderstatus' => ['transferlock'],
                'creationtime' => 1776056658,
                'endtime' => 1807592658,
                'ns1' => 'ns1.example.com',
                'ns2' => 'ns2.example.com',
                'registrantcontact' => [
                    'name' => 'Siti Aminah',
                    'company' => 'CV Nusantara',
                    'emailaddr' => 'siti@example.com',
                    'telnocc' => '62',
                    'telno' => '81234567890',
                    'address1' => 'Jl. Asia Afrika',
                    'city' => 'Bandung',
                    'state' => 'Jawa Barat',
                    'zip' => '40111',
                    'country' => 'ID',
                ],
            ]),
        ]);

        $this->actingAs($this->owner)
            ->get(route('client.registrants.whois.show', $rdashRegistrant->registrant_number))
            ->assertOk()
            ->assertSee('serverTransferProhibited')
            ->assertSee('ns1.sandbox-rna.id');

        $nc = new NamecheapRegistrar($this->app);
        $nc->setInstanceConfig($this->namecheapPlugin->config);
        $ncWhois = $nc->getWhois($ncRegistrant);
        $this->assertSame('John Doe', $ncWhois['contacts']['registrant']['name']);
        $this->assertSame(['dns1.registrar-servers.com', 'dns2.registrar-servers.com'], $ncWhois['nameservers']);

        $rc = new ResellerClubRegistrar($this->app);
        $rc->setInstanceConfig($this->rcPlugin->config);
        $rcWhois = $rc->getWhois($rcRegistrant);
        $this->assertSame('Siti Aminah', $rcWhois['contacts']['registrant']['name']);
        $this->assertSame('+62.81234567890', $rcWhois['contacts']['registrant']['phone']);
    }

    public function test_resellerclub_dns_forwarding_and_child_nameservers(): void
    {
        $registrant = $this->createRegistrant($this->rcPlugin, ['rc_order_id' => 123456]);
        $rc = new ResellerClubRegistrar($this->app);
        $rc->setInstanceConfig($this->rcPlugin->config);
        $rc->setPluginModel($this->rcPlugin);

        Http::fake([
            'https://test.httpapi.com/api/dns/manage/search-records.json*' => function ($request) {
                if (($request['type'] ?? '') === 'A') {
                    return Http::response([
                        'recsindb' => '1',
                        'recsonpage' => '1',
                        '1' => ['host' => '@', 'value' => '203.0.113.10', 'timetolive' => '3600'],
                    ]);
                }

                return Http::response(['recsindb' => '0', 'recsonpage' => '0']);
            },
            'https://test.httpapi.com/api/dns/manage/add-ipv4-record.json*' => Http::response(['status' => 'Success']),
            'https://test.httpapi.com/api/dns/manage/modify-mx-record.json*' => Http::response(['status' => 'Success']),
            'https://test.httpapi.com/api/dns/manage/delete-ipv4-record.json*' => Http::response(['status' => 'Success']),
            'https://test.httpapi.com/api/domainforward/details.json*' => Http::response(['forward' => 'https://target.example.net']),
            'https://test.httpapi.com/api/domainforward/manage.json*' => Http::response(['status' => 'Success']),
            'https://test.httpapi.com/api/domainforward/disable.json*' => Http::response(['status' => 'Success']),
            'https://test.httpapi.com/api/domains/details.json*' => Http::response([
                'cns' => ['ns1.example.com' => ['198.51.100.1']],
            ]),
            'https://test.httpapi.com/api/domains/add-cns.json*' => Http::response(['status' => 'Success']),
            'https://test.httpapi.com/api/domains/modify-cns-ip.json*' => Http::response(['status' => 'Success']),
            'https://test.httpapi.com/api/domains/delete-cns-ip.json*' => Http::response(['status' => 'Success']),
        ]);

        $records = $rc->getDnsRecords($registrant);
        $this->assertSame([['id' => null, 'name' => '@', 'type' => 'A', 'content' => '203.0.113.10', 'ttl' => 3600]], $records);

        $rc->addDnsRecord($registrant, ['name' => 'app', 'type' => 'A', 'content' => '203.0.113.20', 'ttl' => 3600]);
        $rc->updateDnsRecord($registrant, [
            'name' => '@',
            'type' => 'MX',
            'content' => '10 mail.example.com',
            'ttl' => 3600,
            'original_name' => '@',
            'original_type' => 'MX',
            'original_content' => '20 old.example.com',
        ]);
        $rc->deleteDnsRecord($registrant, ['name' => '@', 'type' => 'A', 'content' => '203.0.113.10']);

        $this->assertSame([['id' => 'root', 'from' => '@', 'to' => 'https://target.example.net']], $rc->getForwardings($registrant));
        $rc->setForwarding($registrant, '@', 'https://new.example.net');
        $rc->deleteForwarding($registrant, 'root');

        $this->assertSame([['id' => 'ns1', 'hostname' => 'ns1', 'ip_address' => '198.51.100.1']], $rc->getChildNameservers($registrant));
        $rc->addChildNameserver($registrant, 'ns2', '198.51.100.2');
        $rc->updateChildNameserver($registrant, 'ns1', 'ns1', '198.51.100.9');
        $rc->deleteChildNameserver($registrant, 'ns1', 'ns1');
    }
}
