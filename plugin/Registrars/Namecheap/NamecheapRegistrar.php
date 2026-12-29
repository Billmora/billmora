<?php

namespace Plugins\Registrars\Namecheap;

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
use Carbon\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class NamecheapRegistrar extends AbstractPlugin implements RegistrarInterface, ValidatesBeforeCart, SyncsTldPricing, ManagesNameservers, ManagesDns, ManagesForwarding, ManagesChildNameservers, UsesDefaultNameservers, ViewsWhois
{
    private const SANDBOX_API_URL = 'https://api.sandbox.namecheap.com/xml.response';
    private const PRODUCTION_API_URL = 'https://api.namecheap.com/xml.response';

    /**
     * Common ISO 3166-1 alpha-2 country dialing codes used when normalizing client phone numbers.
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
     * Keys that must never be written to application logs.
     *
     * @var list<string>
     */
    private const REDACTED_KEYS = [
        'ApiKey',
        'ApiUser',
        'UserName',
        'EPPCode',
        'RegistrantPhone',
        'RegistrantEmailAddress',
        'RegistrantAddress1',
        'RegistrantAddress2',
        'TechPhone',
        'TechEmailAddress',
        'TechAddress1',
        'TechAddress2',
        'AdminPhone',
        'AdminEmailAddress',
        'AdminAddress1',
        'AdminAddress2',
        'AuxBillingPhone',
        'AuxBillingEmailAddress',
        'AuxBillingAddress1',
        'AuxBillingAddress2',
    ];

    /**
     * Get global configuration schema for admin panel.
     */
    public function getConfigSchema(): array
    {
        return [
            'api_user' => [
                'type' => 'text',
                'label' => 'API User',
                'required' => true,
                'rules' => 'required|string',
                'helper' => 'Your Namecheap API username.',
            ],
            'api_key' => [
                'type' => 'password',
                'label' => 'API Key',
                'required' => true,
                'rules' => 'required|string',
                'helper' => 'Your Namecheap API key.',
            ],
            'username' => [
                'type' => 'text',
                'label' => 'Account Username (Optional)',
                'required' => false,
                'rules' => 'nullable|string',
                'helper' => 'Leave blank to use API User. Only required when acting on behalf of a different Namecheap account.',
            ],
            'client_ip' => [
                'type' => 'text',
                'label' => 'Whitelisted Client IP',
                'required' => true,
                'rules' => 'required|ip',
                'helper' => 'The server IP address whitelisted in your Namecheap API settings.',
            ],
            'sandbox' => [
                'type' => 'toggle',
                'label' => 'Sandbox Mode',
                'default' => false,
                'rules' => 'boolean',
                'helper' => 'Enable to use the Namecheap Sandbox API endpoint.',
            ],
            'default_nameservers' => [
                'type' => 'textarea',
                'label' => 'Default Nameservers (Optional)',
                'required' => false,
                'rules' => 'nullable|string',
                'helper' => 'One nameserver per line. Used during registration when the client does not specify custom nameservers.',
            ],
        ];
    }

    /**
     * Test connection to Namecheap API using provided credentials.
     */
    public function testConnection(array $config): bool
    {
        $this->request('namecheap.users.getBalances', [], 'POST', $config, 10);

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
     * Fetch 1-year wholesale TLD pricing from Namecheap for register, transfer, and renew.
     *
     * @return array<string, array{currency: string, register_price: float, transfer_price: float, renew_price: float}>
     */
    public function getTldPricing(): array
    {
        $actions = [
            'REGISTER' => 'register_price',
            'TRANSFER' => 'transfer_price',
            'RENEW' => 'renew_price',
        ];

        $merged = [];

        foreach ($actions as $actionName => $priceKey) {
            $response = $this->request('namecheap.users.getPricing', [
                'ProductType' => 'DOMAIN',
                'ActionName' => $actionName,
            ], 'POST', null, 60);

            $productType = $response->UserGetPricingResult->ProductType ?? null;
            if (!$productType || !isset($productType->ProductCategory)) {
                continue;
            }

            foreach ($productType->ProductCategory as $category) {
                if (!isset($category->Product)) {
                    continue;
                }

                foreach ($category->Product as $product) {
                    $tld = ltrim(strtolower(trim((string) $product->attributes()->Name)), '.');
                    if ($tld === '' || !isset($product->Price)) {
                        continue;
                    }

                    $oneYearPrice = null;
                    $currency = 'USD';

                    foreach ($product->Price as $priceNode) {
                        $attrs = $priceNode->attributes();
                        $duration = (int) ($attrs->Duration ?? 0);
                        $durationType = strtoupper((string) ($attrs->DurationType ?? ''));

                        if ($duration === 1 && $durationType === 'YEAR') {
                            $yourPrice = (string) ($attrs->YourPrice ?? '');
                            $regularPrice = (string) ($attrs->Price ?? $attrs->RegularPrice ?? '0');
                            $oneYearPrice = (float) ($yourPrice !== '' ? $yourPrice : $regularPrice);
                            $currency = strtoupper((string) ($attrs->Currency ?? 'USD')) ?: 'USD';
                            break;
                        }
                    }

                    if ($oneYearPrice === null) {
                        continue;
                    }

                    if (!isset($merged[$tld])) {
                        $merged[$tld] = [
                            'currency' => $currency,
                            'register_price' => 0.0,
                            'transfer_price' => 0.0,
                            'renew_price' => 0.0,
                        ];
                    }

                    $merged[$tld]['currency'] = $currency;
                    $merged[$tld][$priceKey] = $oneYearPrice;
                }
            }
        }

        return array_filter(
            $merged,
            fn (array $entry) => $entry['register_price'] > 0
                || $entry['transfer_price'] > 0
                || $entry['renew_price'] > 0
        );
    }

    /**
     * Check domain availability via Namecheap API.
     *
     * @return array{available: bool, premium: bool, price: ?float}
     */
    public function checkAvailability(string $domain): array
    {
        $domain = strtolower(trim($domain));

        $response = $this->request('namecheap.domains.check', [
            'DomainList' => $domain,
        ]);

        $domainCheck = $response->DomainCheckResult[0] ?? null;

        if (!$domainCheck) {
            throw new RegistrarException('Failed to parse Namecheap domain availability response.');
        }

        $attributes = $domainCheck->attributes();
        $errorNo = (string) ($attributes->ErrorNo ?? '0');

        if ($errorNo !== '' && $errorNo !== '0') {
            $description = (string) ($attributes->Description ?? 'Unknown domain check error.');
            throw new RegistrarException("Namecheap domain check failed [{$errorNo}]: {$description}");
        }

        $isAvailable = strtolower((string) $attributes->Available) === 'true';
        $isPremium = strtolower((string) $attributes->IsPremiumName) === 'true';
        $price = $isPremium ? (float) $attributes->PremiumRegistrationPrice : null;

        return [
            'available' => $isAvailable,
            'premium' => $isPremium,
            'price' => $price,
        ];
    }

    /**
     * Register a new domain on Namecheap.
     */
    public function create(Registrant $registrant): void
    {
        $years = max(1, min(10, (int) ($registrant->years ?: 1)));

        $params = array_merge([
            'DomainName' => strtolower(trim($registrant->domain)),
            'Years' => $years,
        ], $this->prepareContactDetails($registrant));

        $nameservers = $this->resolveRegistrationNameservers($registrant);
        if (!empty($nameservers)) {
            $params['Nameservers'] = implode(',', $nameservers);
        }

        $params['AddFreeWhoisguard'] = 'yes';
        $params['WGEnabled'] = 'yes';

        $response = $this->request('namecheap.domains.create', $params, 'POST');
        $domainResult = $response->DomainCreateResult[0] ?? null;

        if (!$domainResult || strtolower((string) $domainResult->attributes()->Registered) !== 'true') {
            throw new RegistrarException("Namecheap failed to register domain {$registrant->domain}.");
        }

        $attrs = $domainResult->attributes();
        $configuration = $registrant->configuration ?? [];
        $configuration['namecheap_domain_id'] = (string) ($attrs->DomainID ?? '');
        $configuration['namecheap_order_id'] = (string) ($attrs->OrderID ?? '');
        $configuration['whois_privacy'] = strtolower((string) ($attrs->WhoisguardEnable ?? 'false')) === 'true';

        $resolvedNameservers = $nameservers;
        if (empty($resolvedNameservers)) {
            try {
                $resolvedNameservers = $this->getNameservers($registrant);
            } catch (RegistrarException) {
                $resolvedNameservers = [];
            }
        }

        if (!empty($resolvedNameservers)) {
            $configuration['nameservers'] = $resolvedNameservers;
        }

        $registrant->update([
            'nameservers' => !empty($resolvedNameservers) ? $resolvedNameservers : $registrant->nameservers,
            'configuration' => $configuration,
        ]);
    }

    /**
     * Initiate a domain transfer on Namecheap.
     */
    public function transfer(Registrant $registrant, string $eppCode): void
    {
        $eppCode = trim($eppCode);
        if ($eppCode === '') {
            throw new RegistrarException("An EPP / Authorization code is required to transfer {$registrant->domain}.");
        }

        $years = max(1, min(10, (int) ($registrant->years ?: 1)));

        $response = $this->request('namecheap.domains.transfer.create', [
            'DomainName' => strtolower(trim($registrant->domain)),
            'Years' => $years,
            'EPPCode' => $eppCode,
        ], 'POST');

        $transferResult = $response->DomainTransferCreateResult[0] ?? null;

        if (!$transferResult || strtolower((string) $transferResult->attributes()->Transfer) !== 'true') {
            throw new RegistrarException("Namecheap failed to initiate transfer for {$registrant->domain}.");
        }

        $attrs = $transferResult->attributes();
        $configuration = $registrant->configuration ?? [];
        $configuration['namecheap_transfer_id'] = (string) ($attrs->TransferID ?? '');
        $configuration['namecheap_order_id'] = (string) ($attrs->OrderID ?? '');

        $registrant->update([
            'configuration' => $configuration,
        ]);
    }

    /**
     * Renew an existing domain on Namecheap.
     */
    public function renew(Registrant $registrant, int $years = 1): void
    {
        $years = max(1, min(10, $years));

        $response = $this->request('namecheap.domains.renew', [
            'DomainName' => strtolower(trim($registrant->domain)),
            'Years' => $years,
        ], 'POST');

        $renewResult = $response->DomainRenewResult[0] ?? null;

        if (!$renewResult || strtolower((string) $renewResult->attributes()->Renew) !== 'true') {
            throw new RegistrarException("Namecheap failed to renew domain {$registrant->domain}.");
        }
    }

    /**
     * Get current nameservers for a domain.
     *
     * @return array<int, string>
     */
    public function getNameservers(Registrant $registrant): array
    {
        [$sld, $tld] = $this->splitDomain($registrant);

        $response = $this->request('namecheap.domains.dns.getList', [
            'SLD' => $sld,
            'TLD' => $tld,
        ]);

        $nameservers = [];
        $listResult = $response->DomainDNSGetListResult ?? null;

        if ($listResult && isset($listResult->Nameserver)) {
            foreach ($listResult->Nameserver as $ns) {
                $nameservers[] = (string) $ns;
            }
        }

        return $nameservers;
    }

    /**
     * Set custom nameservers for a domain.
     *
     * @param  array<int, string>  $nameservers
     */
    public function setNameservers(Registrant $registrant, array $nameservers): void
    {
        $cleanNameservers = array_values(array_filter(array_map('trim', $nameservers)));

        if (count($cleanNameservers) < 2) {
            throw new RegistrarException('At least two nameservers are required by Namecheap.');
        }

        [$sld, $tld] = $this->splitDomain($registrant);

        $response = $this->request('namecheap.domains.dns.setCustom', [
            'SLD' => $sld,
            'TLD' => $tld,
            'Nameservers' => implode(',', $cleanNameservers),
        ], 'POST');

        $setResult = $response->DomainDNSSetCustomResult[0] ?? null;
        if (!$setResult || strtolower((string) $setResult->attributes()->Updated) !== 'true') {
            throw new RegistrarException("Namecheap failed to update nameservers for {$registrant->domain}.");
        }

        $configuration = $registrant->configuration ?? [];
        $configuration['nameservers'] = $cleanNameservers;

        $registrant->update([
            'configuration' => $configuration,
        ]);
    }

    /**
     * Reset domain nameservers back to Namecheap's default DNS (BasicDNS).
     *
     * @return array<int, string>
     */
    public function setDefaultNameservers(Registrant $registrant): array
    {
        [$sld, $tld] = $this->splitDomain($registrant);

        $response = $this->request('namecheap.domains.dns.setDefault', [
            'SLD' => $sld,
            'TLD' => $tld,
        ], 'POST');

        $setResult = $response->DomainDNSSetDefaultResult[0] ?? null;
        if (!$setResult || strtolower((string) $setResult->attributes()->Updated) !== 'true') {
            throw new RegistrarException("Namecheap failed to reset default nameservers for {$registrant->domain}.");
        }

        $defaults = $this->getNameservers($registrant);
        $configuration = $registrant->configuration ?? [];
        $configuration['nameservers'] = $defaults;
        $registrant->update(['configuration' => $configuration]);

        return $defaults;
    }

    /**
     * Fetch DNS host records (excluding URL forwarding entries) via namecheap.domains.dns.getHosts.
     *
     * @return array<int, array{id: string|int|null, name: string, type: string, content: string, ttl: int}>
     */
    public function getDnsRecords(Registrant $registrant): array
    {
        $hosts = $this->fetchAllHosts($registrant);
        $records = [];

        foreach ($hosts as $host) {
            if (in_array($host['type'], ['URL', 'URL301', 'FRAME'], true)) {
                continue;
            }

            $content = $host['type'] === 'MX'
                ? trim("{$host['mx_pref']} {$host['address']}")
                : $host['address'];

            $records[] = [
                'id' => null,
                'name' => $host['name'],
                'type' => $host['type'],
                'content' => $content,
                'ttl' => $host['ttl'],
            ];
        }

        return $records;
    }

    /**
     * Add a DNS record by fetching all hosts, appending the new entry, and saving via setHosts.
     *
     * @param  array{name: string, type: string, content: string, ttl: int}  $record
     */
    public function addDnsRecord(Registrant $registrant, array $record): void
    {
        $hosts = $this->fetchAllHosts($registrant);
        $hosts[] = $this->normalizeHostForNamecheap($record);
        $this->saveAllHosts($registrant, $hosts);
    }

    /**
     * Update an existing DNS record via getHosts + setHosts.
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
        $hosts = $this->fetchAllHosts($registrant);
        $matchName = strtolower(trim((string) ($record['original_name'] ?? $record['name'])));
        $matchType = strtoupper(trim((string) ($record['original_type'] ?? $record['type'])));
        $matchContent = trim((string) ($record['original_content'] ?? ''));

        $updated = false;
        foreach ($hosts as $index => $host) {
            $hostContent = $host['type'] === 'MX'
                ? trim("{$host['mx_pref']} {$host['address']}")
                : $host['address'];

            if (
                strtolower($host['name']) === $matchName
                && $host['type'] === $matchType
                && ($matchContent === '' || $hostContent === $matchContent || $host['address'] === $matchContent)
            ) {
                $hosts[$index] = $this->normalizeHostForNamecheap($record);
                $updated = true;
                break;
            }
        }

        if (!$updated) {
            throw new RegistrarException('The DNS record to update was not found at Namecheap.');
        }

        $this->saveAllHosts($registrant, $hosts);
    }

    /**
     * Delete a DNS record via getHosts + setHosts.
     *
     * @param  array{id?: string|int|null, name: string, type: string, content: string}  $record
     */
    public function deleteDnsRecord(Registrant $registrant, array $record): void
    {
        $hosts = $this->fetchAllHosts($registrant);
        $matchName = strtolower(trim($record['name']));
        $matchType = strtoupper(trim($record['type']));
        $matchContent = trim($record['content']);

        $removed = false;
        $filtered = [];

        foreach ($hosts as $host) {
            $hostContent = $host['type'] === 'MX'
                ? trim("{$host['mx_pref']} {$host['address']}")
                : $host['address'];

            if (
                !$removed
                && strtolower($host['name']) === $matchName
                && $host['type'] === $matchType
                && ($hostContent === $matchContent || $host['address'] === $matchContent)
            ) {
                $removed = true;
                continue;
            }

            $filtered[] = $host;
        }

        if (!$removed) {
            throw new RegistrarException('The DNS record to delete was not found at Namecheap.');
        }

        $this->saveAllHosts($registrant, $filtered);
    }

    /**
     * Fetch URL forwarding entries (URL / URL301 / FRAME) stored in Namecheap host records.
     *
     * @return array<int, array{id: string|int, from: string, to: string}>
     */
    public function getForwardings(Registrant $registrant): array
    {
        $hosts = $this->fetchAllHosts($registrant);
        $rules = [];

        foreach ($hosts as $host) {
            if (!in_array($host['type'], ['URL', 'URL301', 'FRAME'], true)) {
                continue;
            }

            $rules[] = [
                'id' => $host['name'],
                'from' => $host['name'],
                'to' => $host['address'],
            ];
        }

        return $rules;
    }

    /**
     * Create or replace a URL301 forwarding rule inside Namecheap host records.
     */
    public function setForwarding(Registrant $registrant, string $from, string $to): void
    {
        $from = trim($from);
        $to = trim($to);
        $hosts = $this->fetchAllHosts($registrant);

        $replaced = false;
        foreach ($hosts as $index => $host) {
            if (in_array($host['type'], ['URL', 'URL301', 'FRAME'], true) && strtolower($host['name']) === strtolower($from)) {
                $hosts[$index] = ['name' => $from, 'type' => 'URL301', 'address' => $to, 'mx_pref' => '10', 'ttl' => 1800];
                $replaced = true;
                break;
            }
        }

        if (!$replaced) {
            $hosts[] = ['name' => $from, 'type' => 'URL301', 'address' => $to, 'mx_pref' => '10', 'ttl' => 1800];
        }

        $this->saveAllHosts($registrant, $hosts);
    }

    /**
     * Delete a URL forwarding rule by source host name via getHosts + setHosts.
     */
    public function deleteForwarding(Registrant $registrant, string|int $id): void
    {
        $target = strtolower(trim((string) $id));
        $hosts = $this->fetchAllHosts($registrant);
        $filtered = array_values(array_filter(
            $hosts,
            fn (array $host) => !(in_array($host['type'], ['URL', 'URL301', 'FRAME'], true) && strtolower($host['name']) === $target)
        ));

        $this->saveAllHosts($registrant, $filtered);
    }

    /**
     * Fetch known child nameservers via namecheap.domains.ns.getInfo.
     *
     * @return array<int, array{id: string|int|null, hostname: string, ip_address: string}>
     */
    public function getChildNameservers(Registrant $registrant): array
    {
        [$sld, $tld] = $this->splitDomain($registrant);
        $domain = strtolower(trim($registrant->domain));
        $prefixes = (array) ($registrant->configuration['child_nameservers'] ?? []);
        $results = [];

        foreach ($prefixes as $prefix) {
            $prefix = strtolower(trim((string) $prefix));
            if ($prefix === '') {
                continue;
            }

            try {
                $response = $this->request('namecheap.domains.ns.getInfo', [
                    'SLD' => $sld,
                    'TLD' => $tld,
                    'Nameserver' => "{$prefix}.{$domain}",
                ]);
                $info = $response->DomainNSInfoResult[0] ?? null;
                $ip = trim((string) ($info?->attributes()->IP ?? ''));
                if ($ip !== '') {
                    $results[] = [
                        'id' => $prefix,
                        'hostname' => $prefix,
                        'ip_address' => $ip,
                    ];
                }
            } catch (RegistrarException) {
                continue;
            }
        }

        return $results;
    }

    /**
     * Register a child nameserver (glue record) via namecheap.domains.ns.create.
     */
    public function addChildNameserver(Registrant $registrant, string $hostname, string $ipAddress): void
    {
        [$sld, $tld] = $this->splitDomain($registrant);
        $prefix = strtolower(trim($hostname));
        $domain = strtolower(trim($registrant->domain));

        $this->request('namecheap.domains.ns.create', [
            'SLD' => $sld,
            'TLD' => $tld,
            'Nameserver' => "{$prefix}.{$domain}",
            'IP' => trim($ipAddress),
        ], 'POST');

        $configuration = $registrant->configuration ?? [];
        $list = array_values(array_unique(array_merge((array) ($configuration['child_nameservers'] ?? []), [$prefix])));
        $configuration['child_nameservers'] = $list;
        $registrant->update(['configuration' => $configuration]);
    }

    /**
     * Update a child nameserver IP address via namecheap.domains.ns.update.
     */
    public function updateChildNameserver(Registrant $registrant, string|int $id, string $hostname, string $ipAddress): void
    {
        [$sld, $tld] = $this->splitDomain($registrant);
        $prefix = strtolower(trim($hostname));
        $domain = strtolower(trim($registrant->domain));
        $fullNs = "{$prefix}.{$domain}";

        $infoResponse = $this->request('namecheap.domains.ns.getInfo', [
            'SLD' => $sld,
            'TLD' => $tld,
            'Nameserver' => $fullNs,
        ]);
        $oldIp = trim((string) ($infoResponse->DomainNSInfoResult[0]?->attributes()->IP ?? ''));
        if ($oldIp === '') {
            throw new RegistrarException("Could not determine current IP for {$fullNs}.");
        }

        $this->request('namecheap.domains.ns.update', [
            'SLD' => $sld,
            'TLD' => $tld,
            'Nameserver' => $fullNs,
            'OldIP' => $oldIp,
            'IP' => trim($ipAddress),
        ], 'POST');
    }

    /**
     * Delete a child nameserver via namecheap.domains.ns.delete.
     */
    public function deleteChildNameserver(Registrant $registrant, string|int $id, string $hostname): void
    {
        [$sld, $tld] = $this->splitDomain($registrant);
        $prefix = strtolower(trim($hostname ?: (string) $id));
        $domain = strtolower(trim($registrant->domain));

        $this->request('namecheap.domains.ns.delete', [
            'SLD' => $sld,
            'TLD' => $tld,
            'Nameserver' => "{$prefix}.{$domain}",
        ], 'POST');

        $configuration = $registrant->configuration ?? [];
        $list = array_values(array_filter(
            (array) ($configuration['child_nameservers'] ?? []),
            fn ($item) => strtolower((string) $item) !== $prefix,
        ));
        $configuration['child_nameservers'] = $list;
        $registrant->update(['configuration' => $configuration]);
    }

    /**
     * Fetch all raw host records from Namecheap.
     *
     * @return array<int, array{name: string, type: string, address: string, mx_pref: string, ttl: int}>
     */
    private function fetchAllHosts(Registrant $registrant): array
    {
        [$sld, $tld] = $this->splitDomain($registrant);
        $response = $this->request('namecheap.domains.dns.getHosts', [
            'SLD' => $sld,
            'TLD' => $tld,
        ]);

        $hosts = [];
        $result = $response->DomainDNSGetHostsResult ?? null;
        if ($result && isset($result->host)) {
            foreach ($result->host as $host) {
                $attrs = $host->attributes();
                $hosts[] = [
                    'name' => (string) ($attrs->Name ?? '@'),
                    'type' => strtoupper((string) ($attrs->Type ?? 'A')),
                    'address' => (string) ($attrs->Address ?? ''),
                    'mx_pref' => (string) ($attrs->MXPref ?? '10'),
                    'ttl' => max(60, (int) ($attrs->TTL ?? 1800)),
                ];
            }
        }

        return $hosts;
    }

    /**
     * Replace all host records at Namecheap using 1-indexed POST parameters.
     *
     * @param  array<int, array{name: string, type: string, address: string, mx_pref: string, ttl: int}>  $hosts
     */
    private function saveAllHosts(Registrant $registrant, array $hosts): void
    {
        [$sld, $tld] = $this->splitDomain($registrant);
        $params = [
            'SLD' => $sld,
            'TLD' => $tld,
        ];

        $i = 1;
        foreach ($hosts as $host) {
            $params["HostName{$i}"] = $host['name'];
            $params["RecordType{$i}"] = strtoupper($host['type']);
            $params["Address{$i}"] = $host['address'];
            $params["TTL{$i}"] = max(60, min(60000, (int) $host['ttl']));
            if (strtoupper($host['type']) === 'MX') {
                $params["MXPref{$i}"] = $host['mx_pref'] !== '' ? $host['mx_pref'] : '10';
            }
            $i++;
        }

        $response = $this->request('namecheap.domains.dns.setHosts', $params, 'POST');
        $setResult = $response->DomainDNSSetHostsResult[0] ?? null;
        if (!$setResult || strtolower((string) $setResult->attributes()->IsSuccess) !== 'true') {
            throw new RegistrarException("Namecheap failed to update DNS host records for {$registrant->domain}.");
        }
    }

    /**
     * Normalize a Billmora DNS record array into Namecheap's host structure.
     *
     * @param  array{name: string, type: string, content: string, ttl?: int}  $record
     * @return array{name: string, type: string, address: string, mx_pref: string, ttl: int}
     */
    private function normalizeHostForNamecheap(array $record): array
    {
        $type = strtoupper(trim($record['type']));
        $content = trim($record['content']);
        $mxPref = '10';
        $address = $content;

        if ($type === 'MX' && preg_match('/^(\d+)\s+(.+)$/', $content, $matches)) {
            $mxPref = $matches[1];
            $address = trim($matches[2]);
        }

        return [
            'name' => trim($record['name']),
            'type' => $type,
            'address' => $address,
            'mx_pref' => $mxPref,
            'ttl' => max(60, min(60000, (int) ($record['ttl'] ?? 1800))),
        ];
    }

    /**
     * Fetch registration status, dates, nameservers, and contacts via getInfo + getContacts.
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
        $domainName = strtolower(trim($registrant->domain));

        $infoResponse = $this->request('namecheap.domains.getInfo', ['DomainName' => $domainName]);
        $info = $infoResponse->DomainGetInfoResult[0] ?? null;

        $statuses = [];
        if ($info) {
            $statusAttr = trim((string) ($info->attributes()->Status ?? ''));
            if ($statusAttr !== '') {
                $statuses[] = $statusAttr;
            }
        }

        $createdAt = trim((string) ($info?->DomainDetails?->CreatedDate ?? '')) ?: null;
        $expiresAt = trim((string) ($info?->DomainDetails?->ExpiredDate ?? '')) ?: null;

        $nameservers = [];
        if ($info && isset($info->DnsDetails->Nameserver)) {
            foreach ($info->DnsDetails->Nameserver as $ns) {
                $nsValue = trim((string) $ns);
                if ($nsValue !== '') {
                    $nameservers[] = $nsValue;
                }
            }
        }

        $contacts = [];
        $contactsResponse = $this->request('namecheap.domains.getContacts', ['DomainName' => $domainName]);
        $contactResult = $contactsResponse->DomainContactsResult[0] ?? null;

        if ($contactResult) {
            foreach (['Registrant' => 'registrant', 'Admin' => 'admin', 'Tech' => 'tech', 'AuxBilling' => 'billing'] as $xmlNode => $role) {
                $node = $contactResult->{$xmlNode} ?? null;
                if (!$node) {
                    continue;
                }

                $name = trim(((string) ($node->FirstName ?? '')) . ' ' . ((string) ($node->LastName ?? '')));
                $addressParts = array_filter([
                    trim((string) ($node->Address1 ?? '')),
                    trim((string) ($node->City ?? '')),
                    trim((string) ($node->StateProvince ?? '')),
                    trim((string) ($node->PostalCode ?? '')),
                    trim((string) ($node->Country ?? '')),
                ]);

                $contacts[$role] = [
                    'name' => $name !== '' ? $name : null,
                    'organization' => trim((string) ($node->OrganizationName ?? '')) ?: null,
                    'email' => trim((string) ($node->EmailAddress ?? '')) ?: null,
                    'phone' => trim((string) ($node->Phone ?? '')) ?: null,
                    'address' => !empty($addressParts) ? implode(', ', $addressParts) : null,
                ];
            }
        }

        return [
            'status' => $statuses,
            'created_at' => $createdAt,
            'updated_at' => null,
            'expires_at' => $expiresAt,
            'nameservers' => $nameservers,
            'contacts' => $contacts,
        ];
    }

    /**
     * Sync domain status, transfer completion, expiration date, and WhoisGuard metadata.
     *
     * @return array{status: string, expires_at: ?string}
     */
    public function syncStatus(Registrant $registrant): array
    {
        $transferId = $registrant->configuration['namecheap_transfer_id'] ?? null;

        if ($registrant->status === 'pending_transfer' && !empty($transferId)) {
            $transferResponse = $this->request('namecheap.domains.transfer.getStatus', [
                'TransferID' => $transferId,
            ]);

            $statusResult = $transferResponse->TransferGetStatusResult[0] ?? null;
            $statusId = (string) ($statusResult?->attributes()->StatusID ?? '');

            // Namecheap Transfer StatusID 5 = Completed; 4/11/14/15/16/17/25 = Cancelled/Failed.
            if (in_array($statusId, ['4', '11', '14', '15', '16', '17', '25'], true)) {
                return [
                    'status' => 'cancelled',
                    'expires_at' => $registrant->expires_at?->toDateTimeString(),
                ];
            }

            if ($statusId !== '5') {
                return [
                    'status' => 'pending_transfer',
                    'expires_at' => $registrant->expires_at?->toDateTimeString(),
                ];
            }
        }

        $response = $this->request('namecheap.domains.getInfo', [
            'DomainName' => strtolower(trim($registrant->domain)),
        ]);

        $domainInfo = $response->DomainGetInfoResult[0] ?? null;
        if (!$domainInfo) {
            throw new RegistrarException("Failed to parse Namecheap domain info for {$registrant->domain}.");
        }

        $isExpired = strtolower((string) ($domainInfo->attributes()->IsExpired ?? 'false')) === 'true';
        $status = $registrant->status;

        if ($isExpired) {
            $status = 'expired';
        } elseif (in_array($status, ['pending', 'processing', 'pending_transfer'], true)) {
            $status = 'active';
        }

        $expiredDateRaw = trim((string) ($domainInfo->DomainDetails->ExpiredDate ?? ''));
        $expiresAt = $this->parseNamecheapDate($expiredDateRaw) ?? $registrant->expires_at?->toDateTimeString();

        $configuration = $registrant->configuration ?? [];
        $whoisGuard = $domainInfo->Whoisguard ?? null;

        if ($whoisGuard) {
            $configuration['whois_privacy'] = strtolower((string) ($whoisGuard->attributes()->Enabled ?? 'false')) === 'true';
            $whoisGuardId = trim((string) ($whoisGuard->ID ?? ''));
            if ($whoisGuardId !== '') {
                $configuration['namecheap_whoisguard_id'] = $whoisGuardId;
            }

            $registrant->update([
                'configuration' => $configuration,
            ]);
        }

        return [
            'status' => $status,
            'expires_at' => $expiresAt,
        ];
    }

    /**
     * Define custom client area actions for Namecheap domains.
     *
     * @return array<string, array<string, mixed>>
     */
    public function getClientAction(Registrant $registrant): array
    {
        $config = $registrant->configuration ?? [];
        $privacyEnabled = (bool) ($config['whois_privacy'] ?? false);
        $isLocked = (bool) ($config['registrar_lock'] ?? true);

        return [
            'whois_privacy' => [
                'type' => 'submit',
                'label' => $privacyEnabled ? 'Disable WHOIS Privacy' : 'Enable WHOIS Privacy',
                'icon' => 'lucide-shield',
                'method' => 'POST',
            ],
            'registrar_lock' => [
                'type' => 'submit',
                'label' => $isLocked ? 'Unlock Domain Transfer' : 'Lock Domain Transfer',
                'icon' => $isLocked ? 'lucide-lock-open' : 'lucide-lock',
                'method' => 'POST',
            ],
            'epp_code' => [
                'type' => 'submit',
                'label' => 'Request EPP Code',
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
        if ($slug === 'whois_privacy') {
            $enabled = (bool) ($registrant->configuration['whois_privacy'] ?? false);
            $this->toggleWhoisPrivacy($registrant, !$enabled);

            return !$enabled
                ? 'WHOIS Privacy has been enabled.'
                : 'WHOIS Privacy has been disabled.';
        }

        if ($slug === 'registrar_lock') {
            $isLocked = (bool) ($registrant->configuration['registrar_lock'] ?? true);
            $this->setRegistrarLock($registrant, !$isLocked);

            return !$isLocked
                ? 'Domain transfer lock has been enabled.'
                : 'Domain transfer lock has been disabled.';
        }

        if ($slug === 'epp_code') {
            return 'EPP codes cannot be retrieved automatically for this domain. Please contact support to receive your authorization code.';
        }

        return null;
    }

    /**
     * Enable or disable Namecheap WhoisGuard for a domain.
     */
    private function toggleWhoisPrivacy(Registrant $registrant, bool $enable): void
    {
        $config = $registrant->configuration ?? [];
        $whoisGuardId = $config['namecheap_whoisguard_id'] ?? null;

        if (empty($whoisGuardId)) {
            $info = $this->request('namecheap.domains.getInfo', [
                'DomainName' => strtolower(trim($registrant->domain)),
            ]);
            $whoisGuardId = trim((string) ($info->DomainGetInfoResult[0]->Whoisguard->ID ?? ''));
        }

        if ($whoisGuardId === '') {
            throw new RegistrarException('WHOIS Privacy (WhoisGuard) is not available for this domain.');
        }

        if ($enable) {
            $email = trim((string) ($registrant->user?->email ?? ''));
            if ($email === '') {
                throw new RegistrarException('Client email address is required to enable WHOIS Privacy.');
            }

            $this->request('namecheap.whoisguard.enable', [
                'WhoisguardID' => $whoisGuardId,
                'ForwardedToEmail' => $email,
            ], 'POST');
        } else {
            $this->request('namecheap.whoisguard.disable', [
                'WhoisguardID' => $whoisGuardId,
            ], 'POST');
        }

        $config['namecheap_whoisguard_id'] = $whoisGuardId;
        $config['whois_privacy'] = $enable;

        $registrant->update([
            'configuration' => $config,
        ]);
    }

    /**
     * Lock or unlock domain transfer at Namecheap.
     */
    private function setRegistrarLock(Registrant $registrant, bool $lock): void
    {
        $response = $this->request('namecheap.domains.setRegistrarLock', [
            'DomainName' => strtolower(trim($registrant->domain)),
            'LockAction' => $lock ? 'LOCK' : 'UNLOCK',
        ], 'POST');

        $result = $response->DomainSetRegistrarLockResult[0] ?? null;
        if (!$result || strtolower((string) $result->attributes()->IsSuccess) !== 'true') {
            throw new RegistrarException("Namecheap failed to update transfer lock for {$registrant->domain}.");
        }

        $config = $registrant->configuration ?? [];
        $config['registrar_lock'] = $lock;

        $registrant->update([
            'configuration' => $config,
        ]);
    }

    /**
     * Prepare and strictly validate Namecheap contact fields from User & UserBilling.
     * Fails fast with a clear error message when required registrant details are missing.
     *
     * @return array<string, string>
     */
    private function prepareContactDetails(Registrant $registrant): array
    {
        $user = $registrant->user;
        if (!$user) {
            throw new RegistrarException('Registrant user record is missing.');
        }

        $billing = $user->billing;
        if (!$billing) {
            throw new RegistrarException('Client billing profile is incomplete. Please complete address and phone details before registering a domain.');
        }

        $firstName = trim((string) $user->first_name);
        $lastName = trim((string) $user->last_name);
        $email = trim((string) $user->email);
        $address1 = trim((string) $billing->street_address_1);
        $address2 = trim((string) $billing->street_address_2);
        $city = trim((string) $billing->city);
        $state = trim((string) $billing->state);
        $postcode = trim((string) $billing->postcode);
        $country = strtoupper(trim((string) $billing->country));
        $rawPhone = trim((string) $billing->phone_number);
        $company = trim((string) $billing->company_name);

        $missing = [];
        foreach ([
            'first name' => $firstName,
            'last name' => $lastName,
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

        $phone = $this->formatEppPhone($rawPhone, $country);

        $contact = [
            'FirstName' => $firstName,
            'LastName' => $lastName,
            'Address1' => $address1,
            'City' => $city,
            'StateProvince' => $state,
            'PostalCode' => $postcode,
            'Country' => $country,
            'Phone' => $phone,
            'EmailAddress' => $email,
        ];

        if ($address2 !== '') {
            $contact['Address2'] = $address2;
        }

        if ($company !== '') {
            $contact['OrganizationName'] = $company;
        }

        $params = [];
        foreach (['Registrant', 'Tech', 'Admin', 'AuxBilling'] as $role) {
            foreach ($contact as $key => $value) {
                $params["{$role}{$key}"] = $value;
            }
        }

        return $params;
    }

    /**
     * Format a phone number into Namecheap's required EPP format: "+{country_code}.{digits}".
     */
    private function formatEppPhone(string $rawPhone, string $countryIso): string
    {
        $normalized = preg_replace('/[\s\-\(\)]+/', '', trim($rawPhone)) ?? '';

        if (preg_match('/^\+\d{1,3}\.\d{4,14}$/', $normalized)) {
            return $normalized;
        }

        $dialCode = self::COUNTRY_DIAL_CODES[$countryIso] ?? null;

        if (str_starts_with($normalized, '+')) {
            $digits = substr($normalized, 1);
            if ($dialCode && str_starts_with($digits, $dialCode)) {
                $subscriber = ltrim(substr($digits, strlen($dialCode)), '0');
                if (preg_match('/^\d{4,14}$/', $subscriber)) {
                    return "+{$dialCode}.{$subscriber}";
                }
            }
        }

        $digitsOnly = preg_replace('/\D+/', '', $normalized) ?? '';
        if ($dialCode && $digitsOnly !== '') {
            if (str_starts_with($digitsOnly, '0')) {
                $subscriber = ltrim($digitsOnly, '0');
            } elseif (str_starts_with($digitsOnly, $dialCode)) {
                $subscriber = substr($digitsOnly, strlen($dialCode));
            } else {
                $subscriber = $digitsOnly;
            }

            if (preg_match('/^\d{4,14}$/', $subscriber)) {
                return "+{$dialCode}.{$subscriber}";
            }
        }

        throw new RegistrarException(
            'Client phone number could not be formatted for Namecheap. Please use international format (e.g., +62.81234567890).'
        );
    }

    /**
     * Resolve custom nameservers from the registrant order or fall back to plugin defaults.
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
     * Split a domain into [SLD, TLD] accurately, including multi-part TLDs like .co.id or .com.au.
     *
     * @return array{0: string, 1: string}
     */
    private function splitDomain(Registrant $registrant): array
    {
        $domain = strtolower(trim($registrant->domain));
        $knownTld = ltrim(strtolower(trim((string) ($registrant->tld?->tld ?? ''))), '.');

        if ($knownTld !== '' && str_ends_with($domain, '.' . $knownTld)) {
            $sld = substr($domain, 0, -strlen('.' . $knownTld));
            if ($sld !== '') {
                return [$sld, $knownTld];
            }
        }

        $parts = explode('.', $domain, 2);
        if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
            throw new RegistrarException("Invalid domain format: \"{$registrant->domain}\".");
        }

        return [$parts[0], $parts[1]];
    }

    /**
     * Parse Namecheap MM/DD/YYYY date string into SQL datetime format.
     */
    private function parseNamecheapDate(string $rawDate): ?string
    {
        if ($rawDate === '') {
            return null;
        }

        try {
            return Carbon::createFromFormat('m/d/Y', $rawDate)->startOfDay()->toDateTimeString();
        } catch (\Throwable) {
            try {
                return Carbon::parse($rawDate)->toDateTimeString();
            } catch (\Throwable) {
                return null;
            }
        }
    }

    /**
     * Execute an API command against Namecheap's XML endpoint.
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>|null  $overrideConfig
     */
    private function request(
        string $command,
        array $params = [],
        string $method = 'POST',
        ?array $overrideConfig = null,
        int $timeout = 30,
    ): \SimpleXMLElement {
        $config = $overrideConfig ?? $this->instanceConfig;

        $sandbox = filter_var($config['sandbox'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $url = $sandbox ? self::SANDBOX_API_URL : self::PRODUCTION_API_URL;

        $apiUser = trim((string) ($config['api_user'] ?? ''));
        $apiKey = trim((string) ($config['api_key'] ?? ''));
        $username = trim((string) ($config['username'] ?? '')) ?: $apiUser;
        $clientIp = trim((string) ($config['client_ip'] ?? ''));

        if ($apiUser === '' || $apiKey === '' || $clientIp === '') {
            throw new RegistrarException('Namecheap API credentials (API User, API Key, Client IP) are required.');
        }

        $payload = array_merge([
            'ApiUser' => $apiUser,
            'ApiKey' => $apiKey,
            'UserName' => $username,
            'Command' => $command,
            'ClientIp' => $clientIp,
        ], $params);

        try {
            $http = Http::connectTimeout(30)->timeout($timeout);
            $response = strtoupper($method) === 'GET'
                ? $http->get($url, $payload)
                : $http->asForm()->post($url, $payload);

            if (!$response->successful()) {
                throw new RegistrarException("Namecheap API HTTP error: {$response->status()}.");
            }

            $previousUseErrors = libxml_use_internal_errors(true);
            try {
                $xml = simplexml_load_string($response->body());
            } finally {
                libxml_clear_errors();
                libxml_use_internal_errors($previousUseErrors);
            }

            if ($xml === false) {
                throw new RegistrarException('Failed to parse Namecheap XML API response.');
            }

            $status = strtoupper((string) ($xml->attributes()->Status ?? ''));
            if ($status === 'ERROR') {
                $errors = [];
                if (isset($xml->Errors->Error)) {
                    foreach ($xml->Errors->Error as $err) {
                        $code = (string) ($err->attributes()->Number ?? '');
                        $message = trim((string) $err);
                        $errors[] = $code !== '' ? "[{$code}] {$message}" : $message;
                    }
                }

                $errorSummary = !empty($errors) ? implode(' | ', $errors) : 'Unknown Namecheap API error.';
                throw new RegistrarException("Namecheap API Error: {$errorSummary}");
            }

            return $xml->CommandResponse;
        } catch (RegistrarException $e) {
            Log::error("Namecheap API Error: {$e->getMessage()}", [
                'command' => $command,
                'sandbox' => $sandbox,
                'params' => $this->redactPayload($payload),
            ]);

            throw $e;
        } catch (\Throwable $e) {
            $safeMessage = $this->redactMessage($e->getMessage());

            Log::error("Namecheap Communication Error: {$safeMessage}", [
                'command' => $command,
                'sandbox' => $sandbox,
                'params' => $this->redactPayload($payload),
            ]);

            throw new RegistrarException(
                "Namecheap Communication Error: {$safeMessage}",
                ['command' => $command],
                0,
                null,
            );
        }
    }

    /**
     * Redact sensitive query parameters that cURL may embed inside exception messages.
     */
    private function redactMessage(string $message): string
    {
        $pattern = '/\b(' . implode('|', array_map(fn (string $k) => preg_quote($k, '/'), self::REDACTED_KEYS)) . ')=[^&\s]*/i';

        return preg_replace($pattern, '$1=[REDACTED]', $message) ?? $message;
    }

    /**
     * Redact API credentials, EPP codes, and client PII before writing to logs.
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
}
