<?php

namespace Plugins\Registrars\ResellerClub;

use App\Contracts\Registrar\ManagesChildNameservers;
use App\Contracts\Registrar\ManagesDns;
use App\Contracts\Registrar\ManagesForwarding;
use App\Contracts\Registrar\ManagesNameservers;
use App\Contracts\Registrar\SyncsTldPricing;
use App\Contracts\Registrar\UsesDefaultNameservers;
use App\Contracts\Registrar\ValidatesBeforeCart;
use App\Contracts\Registrar\ViewsWhois;
use App\Contracts\RegistrarInterface;
use App\Exceptions\RegistrarException;
use App\Models\Registrant;
use App\Support\AbstractPlugin;
use App\Support\DomainCheckoutContext;
use Billmora;
use Carbon\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class ResellerClubRegistrar extends AbstractPlugin implements RegistrarInterface, ValidatesBeforeCart, SyncsTldPricing, ManagesNameservers, ManagesDns, ManagesForwarding, ManagesChildNameservers, UsesDefaultNameservers, ViewsWhois
{
    private const SANDBOX_API_URL = 'https://test.httpapi.com/api';
    private const PRODUCTION_API_URL = 'https://httpapi.com/api';

    /**
     * Common ISO 3166-1 alpha-2 country dialing codes (without leading "+").
     *
     * @var array<string, string>
     */
    private const COUNTRY_DIAL_CODES = [
        'AU' => '61',
        'BR' => '55',
        'CA' => '1',
        'CN' => '86',
        'DE' => '49',
        'ES' => '34',
        'FR' => '33',
        'GB' => '44',
        'HK' => '852',
        'ID' => '62',
        'IN' => '91',
        'IT' => '39',
        'JP' => '81',
        'KR' => '82',
        'MY' => '60',
        'NL' => '31',
        'NZ' => '64',
        'PH' => '63',
        'SG' => '65',
        'TH' => '66',
        'TW' => '886',
        'US' => '1',
        'VN' => '84',
    ];

    /**
     * Keys redacted from logs and exception messages.
     *
     * @var list<string>
     */
    private const REDACTED_KEYS = [
        'api-key',
        'auth-userid',
        'auth-password',
        'passwd',
        'auth-code',
        'domsecret',
        'email',
        'username',
        'phone',
        'address-line-1',
        'address-line-2',
    ];

    /**
     * Get global configuration schema for admin panel.
     */
    public function getConfigSchema(): array
    {
        return [
            'reseller_id' => [
                'type' => 'text',
                'label' => 'Reseller ID (auth-userid)',
                'required' => true,
                'rules' => 'required|string',
                'helper' => 'Your ResellerClub / LogicBoxes Reseller ID.',
            ],
            'api_key' => [
                'type' => 'password',
                'label' => 'API Key',
                'required' => true,
                'rules' => 'required|string',
                'helper' => 'Generated under Settings → API in your ResellerClub Control Panel (ensure server IP is whitelisted).',
            ],
            'sandbox' => [
                'type' => 'toggle',
                'label' => 'Sandbox / Test Mode',
                'default' => false,
                'rules' => 'boolean',
                'helper' => 'Enable to use https://test.httpapi.com/api for testing.',
            ],
            'default_nameservers' => [
                'type' => 'textarea',
                'label' => 'Default Nameservers (Optional)',
                'required' => false,
                'rules' => 'nullable|string',
                'helper' => 'One nameserver per line (at least 2 entries). Used when the client does not specify custom nameservers.',
            ],
        ];
    }

    /**
     * Test API credentials and IP whitelisting via GET /resellers/details.json.
     */
    public function testConnection(array $config): bool
    {
        $this->request('GET', '/resellers/details.json', [], $config, 15);

        return true;
    }

    /**
     * Validate domain checkout before adding to cart.
     */
    public function validateBeforeCart(DomainCheckoutContext $context): ?string
    {
        if ($context->type === 'transfer') {
            $eppCode = trim((string) $context->eppCode);
            if ($eppCode === '') {
                return 'An EPP / Authorization code is required for domain transfers.';
            }
            if (strlen($eppCode) < 4 || strlen($eppCode) > 128) {
                return 'The EPP / Authorization code length is invalid.';
            }
        }

        $availability = $this->checkAvailability($context->domain);

        if ($context->type === 'register') {
            if (!$availability['available']) {
                return "The domain \"{$context->domain}\" is already registered or unavailable.";
            }

            if ($availability['premium']) {
                return "The domain \"{$context->domain}\" is a premium domain and cannot be ordered with standard TLD pricing.";
            }
        } elseif ($context->type === 'transfer' && $availability['available']) {
            return "The domain \"{$context->domain}\" does not appear to be registered and cannot be transferred.";
        }

        return null;
    }

    /**
     * Fetch 1-year wholesale TLD pricing via category-keys-mapping + reseller-cost-price.
     *
     * @return array<string, array{currency: string, register_price: float, transfer_price: float, renew_price: float}>
     */
    public function getTldPricing(): array
    {
        $resellerDetails = $this->request('GET', '/resellers/details.json', [], null, 30);
        $currency = strtoupper(trim((string) ($resellerDetails['sellingcurrencysymbol'] ?? 'USD'))) ?: 'USD';

        $mapping = $this->request('GET', '/products/category-keys-mapping.json', [], null, 60);
        $domainMappings = $mapping['domorder'] ?? [];

        if (!is_array($domainMappings) || empty($domainMappings)) {
            return [];
        }

        $costs = $this->request('GET', '/products/reseller-cost-price.json', [], null, 60);
        $pricing = [];

        foreach ($domainMappings as $key => $value) {
            if (!is_array($value)) {
                continue;
            }

            // LogicBoxes v1 returns domorder as a list of single-key maps: [{"domcno": ["com"]}, ...].
            $entries = is_int($key) ? $value : [$key => $value];

            foreach ($entries as $productKey => $tlds) {
                $productKey = (string) $productKey;
                if (
                    $productKey === 'personalizeddemo'
                    || str_starts_with($productKey, 'demo')
                    || !is_array($tlds)
                    || empty($tlds)
                    || !isset($costs[$productKey])
                    || !is_array($costs[$productKey])
                ) {
                    continue;
                }

                $entry = $costs[$productKey];
                // LogicBoxes may nest prices directly or inside ["0"]["pricing"].
                $priceMap = isset($entry['0']['pricing']) && is_array($entry['0']['pricing'])
                    ? $entry['0']['pricing']
                    : $entry;

                $registerAction = $priceMap['addnewdomain'] ?? [];
                $transferAction = $priceMap['addtransferdomain'] ?? $priceMap['transferdomain'] ?? [];
                $renewAction = $priceMap['renewdomain'] ?? [];

                $registerPrice = (float) ($registerAction['1'] ?? $registerAction[1] ?? 0);
                $transferPrice = (float) ($transferAction['1'] ?? $transferAction[1] ?? 0);
                $renewPrice = (float) ($renewAction['1'] ?? $renewAction[1] ?? 0);

                if ($registerPrice <= 0 && $transferPrice <= 0 && $renewPrice <= 0) {
                    continue;
                }

                foreach ($tlds as $rawTld) {
                    $tld = ltrim(strtolower(trim((string) $rawTld)), '.');
                    if ($tld === '' || str_contains($tld, '*') || !preg_match('/^[a-z0-9]/', $tld)) {
                        continue;
                    }

                    $pricing[$tld] = [
                        'currency' => $currency,
                        'register_price' => $registerPrice,
                        'transfer_price' => $transferPrice,
                        'renew_price' => $renewPrice,
                    ];
                }
            }
        }

        return $pricing;
    }

    /**
     * Check domain availability via GET /domains/available.json.
     *
     * @return array{available: bool, premium: bool, price: ?float}
     */
    public function checkAvailability(string $domain): array
    {
        $domain = strtolower(trim($domain));
        [$sld, $tld] = $this->splitRawDomain($domain);

        $response = $this->request('GET', '/domains/available.json', [
            'domain-name' => $sld,
            'tlds' => $tld,
        ]);

        $entry = $response[$domain] ?? null;
        if (!is_array($entry)) {
            throw new RegistrarException('Failed to parse ResellerClub domain availability response.');
        }

        $status = strtolower(trim((string) ($entry['status'] ?? '')));

        return [
            'available' => $status === 'available',
            'premium' => false,
            'price' => null,
        ];
    }

    /**
     * Register a new domain via POST /domains/register.json.
     */
    public function create(Registrant $registrant): void
    {
        [$customerId, $contactId] = $this->resolveCustomerAndContact($registrant);
        $years = max(1, min(10, (int) ($registrant->years ?: 1)));
        $nameservers = $this->resolveRegistrationNameservers($registrant);

        if (count($nameservers) < 2) {
            throw new RegistrarException('At least two nameservers are required to register a domain with ResellerClub.');
        }

        $response = $this->request('POST', '/domains/register.json', [
            'domain-name' => strtolower(trim($registrant->domain)),
            'years' => $years,
            'ns' => $nameservers,
            'customer-id' => $customerId,
            'reg-contact-id' => $contactId,
            'admin-contact-id' => $contactId,
            'tech-contact-id' => $contactId,
            'billing-contact-id' => $contactId,
            'invoice-option' => 'NoInvoice',
        ]);

        $orderId = (int) ($response['entityid'] ?? 0);
        if ($orderId <= 0) {
            throw new RegistrarException("ResellerClub did not return an order ID after registering {$registrant->domain}.");
        }

        $configuration = $registrant->configuration ?? [];
        $configuration['rc_order_id'] = $orderId;
        $configuration['rc_customer_id'] = $customerId;
        $configuration['rc_contact_id'] = $contactId;
        $configuration['nameservers'] = $nameservers;

        $registrant->update(['configuration' => $configuration]);
    }

    /**
     * Initiate a domain transfer via POST /domains/transfer.json.
     */
    public function transfer(Registrant $registrant, string $eppCode): void
    {
        $eppCode = trim($eppCode);
        if ($eppCode === '') {
            throw new RegistrarException("An EPP / Authorization code is required to transfer {$registrant->domain}.");
        }

        [$customerId, $contactId] = $this->resolveCustomerAndContact($registrant);

        $params = [
            'domain-name' => strtolower(trim($registrant->domain)),
            'auth-code' => $eppCode,
            'customer-id' => $customerId,
            'reg-contact-id' => $contactId,
            'admin-contact-id' => $contactId,
            'tech-contact-id' => $contactId,
            'billing-contact-id' => $contactId,
            'invoice-option' => 'NoInvoice',
        ];

        $nameservers = $this->resolveRegistrationNameservers($registrant);
        if (count($nameservers) >= 2) {
            $params['ns'] = $nameservers;
        }

        $response = $this->request('POST', '/domains/transfer.json', $params);
        $orderId = (int) ($response['entityid'] ?? 0);

        if ($orderId <= 0) {
            throw new RegistrarException("ResellerClub did not return an order ID after initiating transfer for {$registrant->domain}.");
        }

        $configuration = $registrant->configuration ?? [];
        $configuration['rc_order_id'] = $orderId;
        $configuration['rc_customer_id'] = $customerId;
        $configuration['rc_contact_id'] = $contactId;

        $registrant->update(['configuration' => $configuration]);
    }

    /**
     * Renew a domain via POST /domains/renew.json.
     */
    public function renew(Registrant $registrant, int $years = 1): void
    {
        $orderId = $this->resolveOrderId($registrant);
        $years = max(1, min(10, $years));

        $expTimestamp = $registrant->expires_at?->timestamp;
        if (!$expTimestamp) {
            $details = $this->request('GET', '/domains/details.json', [
                'order-id' => $orderId,
                'options' => 'OrderDetails',
            ]);
            $expTimestamp = isset($details['endtime']) ? (int) $details['endtime'] : null;
        }

        if (!$expTimestamp) {
            throw new RegistrarException("Could not determine current expiry timestamp for {$registrant->domain}.");
        }

        $this->request('POST', '/domains/renew.json', [
            'order-id' => $orderId,
            'years' => $years,
            'exp-date' => $expTimestamp,
            'invoice-option' => 'NoInvoice',
        ]);
    }

    /**
     * Suspend a domain order via POST /orders/suspend.json.
     */
    public function suspend(Registrant $registrant): void
    {
        $orderId = $this->resolveOrderId($registrant);

        $this->request('POST', '/orders/suspend.json', [
            'order-id' => $orderId,
            'reason' => 'Suspended by billing system',
        ]);
    }

    /**
     * Unsuspend a domain order via POST /orders/unsuspend.json.
     */
    public function unsuspend(Registrant $registrant): void
    {
        $orderId = $this->resolveOrderId($registrant);

        $this->request('POST', '/orders/unsuspend.json', [
            'order-id' => $orderId,
        ]);
    }

    /**
     * Fetch current nameservers via GET /domains/details.json?options=NsDetails.
     *
     * @return array<int, string>
     */
    public function getNameservers(Registrant $registrant): array
    {
        $orderId = $this->resolveOrderId($registrant);

        $details = $this->request('GET', '/domains/details.json', [
            'order-id' => $orderId,
            'options' => 'NsDetails',
        ]);

        return $this->extractNameservers($details);
    }

    /**
     * Update nameservers via POST /domains/modify-ns.json.
     *
     * @param  array<int, string>  $nameservers
     */
    public function setNameservers(Registrant $registrant, array $nameservers): void
    {
        $clean = array_slice(array_values(array_filter(array_map('trim', $nameservers))), 0, 13);

        if (count($clean) < 2) {
            throw new RegistrarException('At least two nameservers are required by ResellerClub.');
        }

        $orderId = $this->resolveOrderId($registrant);

        $this->request('POST', '/domains/modify-ns.json', [
            'order-id' => $orderId,
            'ns' => $clean,
        ]);

        $configuration = $registrant->configuration ?? [];
        $configuration['nameservers'] = $clean;

        $registrant->update(['configuration' => $configuration]);
    }

    /**
     * Reset domain nameservers to plugin default nameservers or general domain settings.
     *
     * @return array<int, string>
     */
    public function setDefaultNameservers(Registrant $registrant): array
    {
        $defaults = $this->resolveDefaultNameserverList();
        if (count($defaults) < 2) {
            throw new RegistrarException('Default nameservers are not configured.');
        }

        $this->setNameservers($registrant, $defaults);

        return $defaults;
    }

    /**
     * Resolve configured default nameservers (plugin config first, then general settings).
     *
     * @return array<int, string>
     */
    private function resolveDefaultNameserverList(): array
    {
        $defaultRaw = (string) $this->getInstanceConfig('default_nameservers', '');
        if (trim($defaultRaw) !== '') {
            $defaults = array_values(array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', $defaultRaw) ?: [])));
            if (count($defaults) >= 2) {
                return $defaults;
            }
        }

        $general = [];
        for ($i = 1; $i <= 5; $i++) {
            $ns = trim((string) (Billmora::getGeneral("domain_nameserver_{$i}") ?? ''));
            if ($ns !== '') {
                $general[] = $ns;
            }
        }

        return count($general) >= 2 ? $general : [];
    }

    /**
     * Fetch DNS records across supported types via GET /dns/manage/search-records.json.
     *
     * @return array<int, array{id: string|int|null, name: string, type: string, content: string, ttl: int}>
     */
    public function getDnsRecords(Registrant $registrant): array
    {
        $domain = strtolower(trim($registrant->domain));
        $records = [];

        foreach (['A', 'AAAA', 'CNAME', 'MX', 'TXT', 'NS', 'SRV'] as $type) {
            try {
                $response = $this->request('GET', '/dns/manage/search-records.json', [
                    'domain-name' => $domain,
                    'type' => $type,
                    'no-of-records' => 50,
                    'page-no' => 1,
                ]);
            } catch (RegistrarException) {
                continue;
            }

            if (!is_array($response)) {
                continue;
            }

            foreach ($response as $key => $item) {
                if (in_array((string) $key, ['recsonpage', 'recsindb'], true) || !is_array($item)) {
                    continue;
                }

                $value = trim((string) ($item['value'] ?? ''));
                if ($type === 'MX' && isset($item['priority']) && $item['priority'] !== '') {
                    $value = trim($item['priority'] . ' ' . $value);
                }

                $records[] = [
                    'id' => null,
                    'name' => trim((string) ($item['host'] ?? '@')) ?: '@',
                    'type' => $type,
                    'content' => $value,
                    'ttl' => max(60, (int) ($item['timetolive'] ?? 7200)),
                ];
            }
        }

        return $records;
    }

    /**
     * Add a DNS record via POST /dns/manage/add-{type}-record.json.
     *
     * @param  array{name: string, type: string, content: string, ttl: int}  $record
     */
    public function addDnsRecord(Registrant $registrant, array $record): void
    {
        $type = strtoupper(trim($record['type']));
        $slug = $this->dnsTypeSlug($type);
        $params = [
            'domain-name' => strtolower(trim($registrant->domain)),
            'host' => trim($record['name']),
            'ttl' => max(60, (int) ($record['ttl'] ?? 7200)),
        ];

        $value = trim($record['content']);
        if ($type === 'MX' && preg_match('/^(\d+)\s+(.+)$/', $value, $matches)) {
            $params['priority'] = $matches[1];
            $params['value'] = trim($matches[2]);
        } else {
            $params['value'] = $value;
        }

        $this->request('POST', "/dns/manage/add-{$slug}-record.json", $params);
    }

    /**
     * Update a DNS record via POST /dns/manage/modify-{type}-record.json (or delete+add if type/host changed).
     *
     * @param  array{
     *     id?: string|int|null,
     *     name: string,
     *     type: string,
     *     content: string,
     *     ttl: int,
     *     original_name?: string|null,
     *     original_type?: string|null,
     *     original_content?: string|null,
     * }  $record
     */
    public function updateDnsRecord(Registrant $registrant, array $record): void
    {
        $origName = trim((string) ($record['original_name'] ?? $record['name']));
        $origType = strtoupper(trim((string) ($record['original_type'] ?? $record['type'])));
        $origContent = trim((string) ($record['original_content'] ?? $record['content']));
        $newName = trim($record['name']);
        $newType = strtoupper(trim($record['type']));
        $newContent = trim($record['content']);

        if ($origName !== $newName || $origType !== $newType) {
            $this->deleteDnsRecord($registrant, [
                'name' => $origName,
                'type' => $origType,
                'content' => $origContent,
            ]);
            $this->addDnsRecord($registrant, [
                'name' => $newName,
                'type' => $newType,
                'content' => $newContent,
                'ttl' => max(60, (int) ($record['ttl'] ?? 7200)),
            ]);

            return;
        }

        $slug = $this->dnsTypeSlug($newType);
        $currentValue = $origContent;
        $newValue = $newContent;
        $params = [
            'domain-name' => strtolower(trim($registrant->domain)),
            'host' => $newName,
            'ttl' => max(60, (int) ($record['ttl'] ?? 7200)),
        ];

        if ($newType === 'MX') {
            if (preg_match('/^(\d+)\s+(.+)$/', $origContent, $m)) {
                $currentValue = trim($m[2]);
            }
            if (preg_match('/^(\d+)\s+(.+)$/', $newContent, $m)) {
                $params['priority'] = $m[1];
                $newValue = trim($m[2]);
            }
        }

        $params['current-value'] = $currentValue;
        $params['new-value'] = $newValue;

        $this->request('POST', "/dns/manage/modify-{$slug}-record.json", $params);
    }

    /**
     * Delete a DNS record via POST /dns/manage/delete-{type}-record.json.
     *
     * @param  array{id?: string|int|null, name: string, type: string, content: string}  $record
     */
    public function deleteDnsRecord(Registrant $registrant, array $record): void
    {
        $type = strtoupper(trim($record['type']));
        $slug = $this->dnsTypeSlug($type);
        $value = trim($record['content']);
        if ($type === 'MX' && preg_match('/^(\d+)\s+(.+)$/', $value, $matches)) {
            $value = trim($matches[2]);
        }

        $this->request('POST', "/dns/manage/delete-{$slug}-record.json", [
            'domain-name' => strtolower(trim($registrant->domain)),
            'host' => trim($record['name']),
            'value' => $value,
        ]);
    }

    /**
     * Fetch domain forwarding configuration via GET /domainforward/details.json.
     *
     * @return array<int, array{id: string|int, from: string, to: string}>
     */
    public function getForwardings(Registrant $registrant): array
    {
        $orderId = $this->resolveOrderId($registrant);

        try {
            $details = $this->request('GET', '/domainforward/details.json', [
                'order-id' => $orderId,
            ]);
        } catch (RegistrarException) {
            return [];
        }

        $target = trim((string) ($details['forward'] ?? $details['forward-to'] ?? ''));
        if ($target === '') {
            return [];
        }

        return [
            ['id' => 'root', 'from' => '@', 'to' => $target],
        ];
    }

    /**
     * Configure domain forwarding via POST /domainforward/manage.json (or activate if inactive).
     */
    public function setForwarding(Registrant $registrant, string $from, string $to): void
    {
        $orderId = $this->resolveOrderId($registrant);
        $payload = [
            'order-id' => $orderId,
            'forward-to' => trim($to),
            'url-masking' => 'false',
            'sub-domain-forwarding' => trim($from) === '*' ? 'true' : 'false',
            'path-forwarding' => 'true',
        ];

        try {
            $this->request('POST', '/domainforward/manage.json', $payload);
        } catch (RegistrarException) {
            $this->request('POST', '/domainforward/activate.json', $payload);
        }
    }

    /**
     * Disable domain forwarding via POST /domainforward/disable.json.
     */
    public function deleteForwarding(Registrant $registrant, string|int $id): void
    {
        $orderId = $this->resolveOrderId($registrant);

        $this->request('POST', '/domainforward/disable.json', [
            'order-id' => $orderId,
        ]);
    }

    /**
     * Fetch registered child nameservers from GET /domains/details.json?options=All.
     *
     * @return array<int, array{id: string|int|null, hostname: string, ip_address: string}>
     */
    public function getChildNameservers(Registrant $registrant): array
    {
        $orderId = $this->resolveOrderId($registrant);
        $details = $this->request('GET', '/domains/details.json', [
            'order-id' => $orderId,
            'options' => 'All',
        ]);

        $cnsMap = $details['cns'] ?? [];
        if (!is_array($cnsMap)) {
            return [];
        }

        $domain = strtolower(trim($registrant->domain));
        $hosts = [];

        foreach ($cnsMap as $fqdn => $ips) {
            $fqdnLower = strtolower(trim((string) $fqdn));
            $prefix = str_ends_with($fqdnLower, '.' . $domain)
                ? substr($fqdnLower, 0, -(strlen($domain) + 1))
                : $fqdnLower;

            $ipList = is_array($ips) ? $ips : [$ips];
            foreach ($ipList as $ip) {
                $ip = trim((string) $ip);
                if ($ip !== '') {
                    $hosts[] = [
                        'id' => $prefix,
                        'hostname' => $prefix,
                        'ip_address' => $ip,
                    ];
                }
            }
        }

        return $hosts;
    }

    /**
     * Add a child nameserver via POST /domains/add-cns.json.
     */
    public function addChildNameserver(Registrant $registrant, string $hostname, string $ipAddress): void
    {
        $orderId = $this->resolveOrderId($registrant);
        $cns = strtolower(trim($hostname)) . '.' . strtolower(trim($registrant->domain));

        $this->request('POST', '/domains/add-cns.json', [
            'order-id' => $orderId,
            'cns' => $cns,
            'ip' => trim($ipAddress),
        ]);
    }

    /**
     * Update a child nameserver IP address via POST /domains/modify-cns-ip.json.
     */
    public function updateChildNameserver(Registrant $registrant, string|int $id, string $hostname, string $ipAddress): void
    {
        $orderId = $this->resolveOrderId($registrant);
        $prefix = strtolower(trim($hostname));
        $cns = $prefix . '.' . strtolower(trim($registrant->domain));

        $existing = collect($this->getChildNameservers($registrant))
            ->first(fn (array $row) => $row['hostname'] === $prefix);

        if (!$existing) {
            throw new RegistrarException("Child nameserver {$cns} was not found in ResellerClub.");
        }

        $this->request('POST', '/domains/modify-cns-ip.json', [
            'order-id' => $orderId,
            'cns' => $cns,
            'old-ip' => $existing['ip_address'],
            'new-ip' => trim($ipAddress),
        ]);
    }

    /**
     * Delete a child nameserver IP via POST /domains/delete-cns-ip.json.
     */
    public function deleteChildNameserver(Registrant $registrant, string|int $id, string $hostname): void
    {
        $orderId = $this->resolveOrderId($registrant);
        $prefix = strtolower(trim($hostname ?: (string) $id));
        $cns = $prefix . '.' . strtolower(trim($registrant->domain));

        $existing = collect($this->getChildNameservers($registrant))
            ->first(fn (array $row) => $row['hostname'] === $prefix);

        if (!$existing) {
            throw new RegistrarException("Child nameserver {$cns} was not found in ResellerClub.");
        }

        $this->request('POST', '/domains/delete-cns-ip.json', [
            'order-id' => $orderId,
            'cns' => $cns,
            'ip' => $existing['ip_address'],
        ]);
    }

    /**
     * Map DNS record type to LogicBoxes /dns/manage/{action}-{slug}-record.json path slug.
     */
    private function dnsTypeSlug(string $type): string
    {
        return match (strtoupper($type)) {
            'A' => 'ipv4',
            'AAAA' => 'ipv6',
            'CNAME' => 'cname',
            'MX' => 'mx',
            'TXT' => 'txt',
            'NS' => 'ns',
            'SRV' => 'srv',
            default => throw new RegistrarException("Unsupported DNS record type \"{$type}\" for ResellerClub."),
        };
    }

    /**
     * Fetch structured WHOIS / registration summary via GET /domains/details.json?options=All.
     *
     * @return array{
     *     status: array<int, string>,
     *     created_at: ?string,
     *     updated_at: ?string,
     *     expires_at: ?string,
     *     nameservers: array<int, string>,
     *     contacts: array<string, array{name: ?string, organization: ?string, email: ?string, phone: ?string, address: ?string}>,
     * }
     */
    public function getWhois(Registrant $registrant): array
    {
        $orderId = $this->resolveOrderId($registrant);
        $details = $this->request('GET', '/domains/details.json', [
            'order-id' => $orderId,
            'options' => 'All',
        ]);

        $statuses = array_values(array_filter(array_map('strval', (array) ($details['orderstatus'] ?? []))));
        if (empty($statuses) && !empty($details['currentstatus'])) {
            $statuses[] = (string) $details['currentstatus'];
        }

        $contacts = [];
        foreach (['registrantcontact' => 'registrant', 'admincontact' => 'admin', 'techcontact' => 'tech', 'billingcontact' => 'billing'] as $key => $role) {
            $c = $details[$key] ?? null;
            if (!is_array($c)) {
                continue;
            }

            $addressParts = array_filter([
                trim((string) ($c['address1'] ?? '')),
                trim((string) ($c['city'] ?? '')),
                trim((string) ($c['state'] ?? '')),
                trim((string) ($c['zip'] ?? '')),
                trim((string) ($c['country'] ?? '')),
            ]);

            $phone = '';
            if (!empty($c['telnocc']) || !empty($c['telno'])) {
                $phone = rtrim('+' . ltrim((string) ($c['telnocc'] ?? ''), '+') . '.' . ((string) ($c['telno'] ?? '')), '.');
            }

            $contacts[$role] = [
                'name' => trim((string) ($c['name'] ?? '')) ?: null,
                'organization' => trim((string) ($c['company'] ?? '')) ?: null,
                'email' => trim((string) ($c['emailaddr'] ?? '')) ?: null,
                'phone' => $phone !== '' ? $phone : null,
                'address' => !empty($addressParts) ? implode(', ', $addressParts) : null,
            ];
        }

        return [
            'status' => $statuses,
            'created_at' => !empty($details['creationtime']) ? Carbon::createFromTimestamp((int) $details['creationtime'])->toDateTimeString() : null,
            'updated_at' => null,
            'expires_at' => !empty($details['endtime']) ? Carbon::createFromTimestamp((int) $details['endtime'])->toDateTimeString() : null,
            'nameservers' => $this->extractNameservers($details),
            'contacts' => $contacts,
        ];
    }

    /**
     * Sync domain status, expiry timestamp, theft protection lock, privacy, and nameservers.
     *
     * @return array{status: string, expires_at: ?string}
     */
    public function syncStatus(Registrant $registrant): array
    {
        $orderId = $this->resolveOrderId($registrant);

        $details = $this->request('GET', '/domains/details.json', [
            'order-id' => $orderId,
            'options' => 'All',
        ]);

        $currentStatus = strtolower(trim((string) ($details['currentstatus'] ?? '')));

        $status = match ($currentStatus) {
            'active' => 'active',
            'suspended' => 'suspended',
            'expired', 'pending delete restorable' => 'expired',
            'deleted', 'archived' => 'cancelled',
            'inactive' => $registrant->status === 'pending_transfer' ? 'pending_transfer' : $registrant->status,
            default => $registrant->status,
        };

        $expiresAt = !empty($details['endtime'])
            ? Carbon::createFromTimestamp((int) $details['endtime'])->toDateTimeString()
            : $registrant->expires_at?->toDateTimeString();

        $orderStatuses = array_map('strtolower', (array) ($details['orderstatus'] ?? []));
        $isLocked = in_array('transferlock', $orderStatuses, true) || in_array('resellerlock', $orderStatuses, true);

        $configuration = $registrant->configuration ?? [];
        $configuration['rc_order_id'] = $orderId;
        $configuration['registrar_lock'] = $isLocked;

        if (isset($details['isprivacyprotected'])) {
            $configuration['whois_privacy'] = strtolower((string) $details['isprivacyprotected']) === 'true';
        }

        $nsList = $this->extractNameservers($details);
        if (!empty($nsList)) {
            $configuration['nameservers'] = $nsList;
        }

        $registrant->update(['configuration' => $configuration]);

        return [
            'status' => $status,
            'expires_at' => $expiresAt,
        ];
    }

    /**
     * Define custom client area actions for ResellerClub domains.
     *
     * @return array<string, array<string, mixed>>
     */
    public function getClientAction(Registrant $registrant): array
    {
        $config = $registrant->configuration ?? [];
        $isLocked = (bool) ($config['registrar_lock'] ?? true);

        return [
            'registrar_lock' => [
                'type' => 'submit',
                'label' => $isLocked ? 'Unlock Domain Transfer' : 'Lock Domain Transfer',
                'icon' => $isLocked ? 'lucide-lock-open' : 'lucide-lock',
                'method' => 'POST',
            ],
            'epp_code' => [
                'type' => 'submit',
                'label' => 'View EPP Code',
                'icon' => 'lucide-key',
                'method' => 'POST',
            ],
        ];
    }

    /**
     * Handle custom client area actions.
     */
    public function handleClientAction(Registrant $registrant, string $slug, array $data = []): ?string
    {
        $orderId = $this->resolveOrderId($registrant);
        $config = $registrant->configuration ?? [];

        if ($slug === 'registrar_lock') {
            $isLocked = (bool) ($config['registrar_lock'] ?? true);
            $newState = !$isLocked;

            $endpoint = $newState
                ? '/domains/enable-theft-protection.json'
                : '/domains/disable-theft-protection.json';

            $this->request('POST', $endpoint, ['order-id' => $orderId]);

            $config['registrar_lock'] = $newState;
            $registrant->update(['configuration' => $config]);

            return $newState
                ? 'Domain transfer lock has been enabled.'
                : 'Domain transfer lock has been disabled.';
        }

        if ($slug === 'epp_code') {
            $details = $this->request('GET', '/domains/details.json', [
                'order-id' => $orderId,
                'options' => 'OrderDetails',
            ]);
            $secret = trim((string) ($details['domsecret'] ?? ''));

            if ($secret === '') {
                throw new RegistrarException('ResellerClub did not return an EPP code for this domain.');
            }

            return "EPP Code: {$secret}";
        }

        return null;
    }

    /**
     * Resolve or create the ResellerClub customer ID and default contact ID.
     *
     * @return array{0: int, 1: int}
     */
    private function resolveCustomerAndContact(Registrant $registrant): array
    {
        $cachedCustomerId = (int) ($registrant->configuration['rc_customer_id'] ?? 0);
        $cachedContactId = (int) ($registrant->configuration['rc_contact_id'] ?? 0);

        if ($cachedCustomerId > 0 && $cachedContactId > 0) {
            return [$cachedCustomerId, $cachedContactId];
        }

        $user = $registrant->user;
        if (!$user) {
            throw new RegistrarException('Registrant user record is missing.');
        }

        $email = trim((string) $user->email);
        if ($email === '') {
            throw new RegistrarException('Client email address is required for domain registration.');
        }

        $customerId = $cachedCustomerId;
        if ($customerId <= 0) {
            try {
                $existing = $this->request('GET', '/customers/details.json', [
                    'username' => $email,
                ]);
                $customerId = (int) ($existing['customerid'] ?? 0);
            } catch (RegistrarException) {
                $customerId = 0;
            }
        }

        if ($customerId <= 0) {
            $contactData = $this->validateContactDetails($registrant);
            $password = Str::password(16, true, true, true, false);

            $signup = $this->request('POST', '/customers/signup.json', array_merge($contactData, [
                'username' => $email,
                'passwd' => $password,
                'lang-pref' => 'en',
            ]));

            $customerId = is_numeric($signup) ? (int) $signup : (int) ($signup['customerid'] ?? 0);
            if ($customerId <= 0) {
                throw new RegistrarException('ResellerClub failed to return a customer ID after signup.');
            }
        }

        $contactId = $cachedContactId;
        if ($contactId <= 0) {
            try {
                $defaults = $this->request('GET', '/contacts/default.json', [
                    'customer-id' => $customerId,
                    'type' => 'Contact',
                ]);
                $contactId = (int) ($defaults['Contact']['registrant'] ?? $defaults['registrant'] ?? 0);
            } catch (RegistrarException) {
                $contactId = 0;
            }
        }

        if ($contactId <= 0) {
            $contactData = $this->validateContactDetails($registrant);
            $added = $this->request('POST', '/contacts/add.json', array_merge($contactData, [
                'customer-id' => $customerId,
                'type' => 'Contact',
            ]));

            $contactId = is_numeric($added) ? (int) $added : (int) ($added['contactid'] ?? 0);
            if ($contactId <= 0) {
                throw new RegistrarException('ResellerClub failed to return a contact ID after creation.');
            }
        }

        return [$customerId, $contactId];
    }

    /**
     * Validate and build LogicBoxes contact payload from User & UserBilling.
     *
     * @return array<string, string>
     */
    private function validateContactDetails(Registrant $registrant): array
    {
        $user = $registrant->user;
        $billing = $user?->billing;

        if (!$billing) {
            throw new RegistrarException('Client billing profile is incomplete. Please complete address and phone details before registering a domain.');
        }

        $fullName = trim($user->first_name . ' ' . $user->last_name);
        $email = trim((string) $user->email);
        $company = trim((string) $billing->company_name) ?: 'N/A';
        $address1 = trim((string) $billing->street_address_1);
        $address2 = trim((string) $billing->street_address_2);
        $city = trim((string) $billing->city);
        $state = trim((string) $billing->state);
        $postcode = trim((string) $billing->postcode);
        $country = strtoupper(trim((string) $billing->country));
        $rawPhone = trim((string) $billing->phone_number);

        $missing = [];
        foreach ([
            'full name' => $fullName,
            'email address' => $email,
            'street address' => $address1,
            'city' => $city,
            'state/province' => $state,
            'postal code' => $postcode,
            'country' => $country,
            'phone number' => $rawPhone,
        ] as $label => $value) {
            if ($value === '') {
                $missing[] = $label;
            }
        }

        if (!empty($missing)) {
            throw new RegistrarException(
                'Incomplete client billing profile for domain registration. Missing: ' . implode(', ', $missing) . '.'
            );
        }

        if (strlen($country) !== 2) {
            throw new RegistrarException("Client billing country must be a 2-letter ISO code (received: \"{$country}\").");
        }

        [$phoneCc, $phone] = $this->splitPhone($rawPhone, $country);

        $data = [
            'name' => $fullName,
            'company' => $company,
            'email' => $email,
            'address-line-1' => $address1,
            'city' => $city,
            'state' => $state,
            'country' => $country,
            'zipcode' => $postcode,
            'phone-cc' => $phoneCc,
            'phone' => $phone,
        ];

        if ($address2 !== '') {
            $data['address-line-2'] = $address2;
        }

        return $data;
    }

    /**
     * Split phone number into [country_dial_code, subscriber_digits] as required by LogicBoxes.
     *
     * @return array{0: string, 1: string}
     */
    private function splitPhone(string $rawPhone, string $countryIso): array
    {
        $normalized = preg_replace('/[\s\-\(\)]+/', '', trim($rawPhone)) ?? '';

        if (preg_match('/^\+(\d{1,3})\.(\d{4,12})$/', $normalized, $m)) {
            return [$m[1], $m[2]];
        }

        $dialCode = self::COUNTRY_DIAL_CODES[$countryIso] ?? null;
        $digitsOnly = preg_replace('/\D+/', '', $normalized) ?? '';

        if ($dialCode && $digitsOnly !== '') {
            if (str_starts_with($normalized, '+') && str_starts_with($digitsOnly, $dialCode)) {
                $subscriber = ltrim(substr($digitsOnly, strlen($dialCode)), '0');
            } elseif (str_starts_with($digitsOnly, '0')) {
                $subscriber = ltrim($digitsOnly, '0');
            } elseif (str_starts_with($digitsOnly, $dialCode)) {
                $subscriber = substr($digitsOnly, strlen($dialCode));
            } else {
                $subscriber = $digitsOnly;
            }

            if (preg_match('/^\d{4,12}$/', $subscriber)) {
                return [$dialCode, $subscriber];
            }
        }

        throw new RegistrarException(
            'Client phone number could not be formatted for ResellerClub. Please use international format (e.g., +62.81234567890).'
        );
    }

    /**
     * Resolve ResellerClub domain order ID from configuration or lookup endpoint.
     */
    private function resolveOrderId(Registrant $registrant): int
    {
        $cached = (int) ($registrant->configuration['rc_order_id'] ?? 0);
        if ($cached > 0) {
            return $cached;
        }

        $result = $this->request('GET', '/domains/orderid.json', [
            'domain-name' => strtolower(trim($registrant->domain)),
        ]);

        $orderId = is_numeric($result) ? (int) $result : 0;
        if ($orderId <= 0) {
            throw new RegistrarException("Could not find order ID for {$registrant->domain} in ResellerClub.");
        }

        $config = $registrant->configuration ?? [];
        $config['rc_order_id'] = $orderId;
        $registrant->update(['configuration' => $config]);

        return $orderId;
    }

    /**
     * Extract ns1..ns13 nameserver list from a domain details payload.
     *
     * @param  array<string, mixed>  $details
     * @return array<int, string>
     */
    private function extractNameservers(array $details): array
    {
        $list = [];
        for ($i = 1; $i <= 13; $i++) {
            $ns = trim((string) ($details["ns{$i}"] ?? ''));
            if ($ns !== '') {
                $list[] = $ns;
            }
        }

        return $list;
    }

    /**
     * Resolve custom nameservers from the registrant order or plugin defaults.
     *
     * @return array<int, string>
     */
    private function resolveRegistrationNameservers(Registrant $registrant): array
    {
        $orderNs = $registrant->nameservers;
        if (is_array($orderNs)) {
            $clean = array_values(array_filter(array_map('trim', $orderNs)));
            if (count($clean) >= 2) {
                return $clean;
            }
        }

        $defaultRaw = (string) $this->getInstanceConfig('default_nameservers', '');
        if (trim($defaultRaw) !== '') {
            $defaults = array_values(array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', $defaultRaw) ?: [])));
            if (count($defaults) >= 2) {
                return $defaults;
            }
        }

        return [];
    }

    /**
     * Split a raw domain name into [SLD, TLD] accurately, including multi-part TLDs.
     *
     * @return array{0: string, 1: string}
     */
    private function splitRawDomain(string $domain): array
    {
        $parts = explode('.', strtolower(trim($domain)), 2);
        if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
            throw new RegistrarException("Invalid domain format: \"{$domain}\".");
        }

        return [$parts[0], $parts[1]];
    }

    /**
     * Serialize query/form parameters using repeated keys for arrays (required by LogicBoxes).
     *
     * @param  array<string, mixed>  $params
     */
    private function buildQueryString(array $params): string
    {
        $pairs = [];

        foreach ($params as $key => $value) {
            if (is_array($value)) {
                foreach ($value as $item) {
                    $pairs[] = rawurlencode((string) $key) . '=' . rawurlencode((string) $item);
                }
            } elseif ($value !== null) {
                $pairs[] = rawurlencode((string) $key) . '=' . rawurlencode((string) $value);
            }
        }

        return implode('&', $pairs);
    }

    /**
     * Execute an HTTP request against the ResellerClub (LogicBoxes) API.
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>|null  $overrideConfig
     * @return mixed
     */
    private function request(
        string $method,
        string $endpoint,
        array $params = [],
        ?array $overrideConfig = null,
        int $timeout = 30,
    ): mixed {
        $config = $overrideConfig ?? $this->instanceConfig;

        $resellerId = trim((string) ($config['reseller_id'] ?? ''));
        $apiKey = trim((string) ($config['api_key'] ?? ''));
        $sandbox = filter_var($config['sandbox'] ?? false, FILTER_VALIDATE_BOOLEAN);

        $baseUrl = rtrim(
            $sandbox ? self::SANDBOX_API_URL : self::PRODUCTION_API_URL,
            '/'
        );

        if ($resellerId === '' || $apiKey === '') {
            throw new RegistrarException('ResellerClub Reseller ID and API Key are required.');
        }

        $payload = array_merge([
            'auth-userid' => $resellerId,
            'api-key' => $apiKey,
        ], $params);

        $url = $baseUrl . '/' . ltrim($endpoint, '/');
        $verb = strtoupper($method);
        $encoded = $this->buildQueryString($payload);

        try {
            $http = Http::connectTimeout(30)->timeout($timeout);

            $response = $verb === 'POST'
                ? $http->withBody($encoded, 'application/x-www-form-urlencoded')->post($url)
                : $http->get($url . '?' . $encoded);

            $rawBody = trim($response->body());
            $decoded = json_decode($rawBody, true);

            if (!$response->successful()) {
                if (is_array($decoded) && !empty($decoded['message'])) {
                    $message = (string) $decoded['message'];
                } elseif ($response->status() === 403 && str_contains(strtolower($rawBody), 'cloudflare')) {
                    $message = 'HTTP 403 (Blocked by Cloudflare WAF before reaching ResellerClub API — check outbound server IP/network or contact ResellerClub support).';
                } else {
                    $message = "HTTP {$response->status()}";
                }

                throw new RegistrarException(
                    "ResellerClub API Error: {$message}",
                    ['endpoint' => $endpoint, 'status' => $response->status()],
                );
            }

            if (
                is_array($decoded)
                && (
                    in_array(strtoupper((string) ($decoded['status'] ?? '')), ['ERROR', 'FAILED'], true)
                    || (!empty($decoded['error']) && empty($decoded['status']))
                )
            ) {
                $message = (string) ($decoded['message'] ?? $decoded['msg'] ?? $decoded['error'] ?? 'Unknown API error.');
                throw new RegistrarException(
                    "ResellerClub API Error: {$message}",
                    ['endpoint' => $endpoint, 'status' => $response->status()],
                );
            }

            if (json_last_error() === JSON_ERROR_NONE) {
                return $decoded;
            }

            if (is_numeric($rawBody)) {
                return (int) $rawBody;
            }

            throw new RegistrarException(
                'Failed to parse ResellerClub API response.',
                ['endpoint' => $endpoint, 'status' => $response->status()],
            );
        } catch (RegistrarException $e) {
            Log::error("ResellerClub API Error: {$this->redactMessage($e->getMessage())}", [
                'method' => $verb,
                'endpoint' => $endpoint,
                'sandbox' => $sandbox,
                'params' => $this->redactPayload($payload),
            ]);

            throw $e;
        } catch (\Throwable $e) {
            $safeMessage = $this->redactMessage($e->getMessage());

            Log::error("ResellerClub Communication Error: {$safeMessage}", [
                'method' => $verb,
                'endpoint' => $endpoint,
                'sandbox' => $sandbox,
                'params' => $this->redactPayload($payload),
            ]);

            throw new RegistrarException(
                "ResellerClub Communication Error: {$safeMessage}",
                ['endpoint' => $endpoint],
                0,
                null,
            );
        }
    }

    /**
     * Redact API credentials, passwords, auth codes, and PII from log payloads.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function redactPayload(array $payload): array
    {
        foreach (self::REDACTED_KEYS as $key) {
            if (array_key_exists($key, $payload)) {
                $payload[$key] = '[REDACTED]';
            }
        }

        return $payload;
    }

    /**
     * Redact sensitive query parameters that cURL may embed inside exception messages.
     */
    private function redactMessage(string $message): string
    {
        $pattern = '/\b(' . implode('|', array_map(fn (string $k) => preg_quote($k, '/'), self::REDACTED_KEYS)) . ')=[^&\s]*/i';

        return preg_replace($pattern, '$1=[REDACTED]', $message) ?? $message;
    }
}
