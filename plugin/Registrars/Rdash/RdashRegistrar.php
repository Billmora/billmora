<?php

namespace Plugins\Registrars\Rdash;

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

class RdashRegistrar extends AbstractPlugin implements RegistrarInterface, ValidatesBeforeCart, SyncsTldPricing, ManagesNameservers, ManagesDns, ManagesForwarding, ManagesChildNameservers, UsesDefaultNameservers, ViewsWhois
{
    private const PRODUCTION_API_URL = 'https://api.rdash.id/v1';
    private const SANDBOX_API_URL = 'https://api.sandbox-rdash.id/v1';

    /**
     * Keys redacted from logs and error messages.
     *
     * @var list<string>
     */
    private const REDACTED_KEYS = [
        'api_key',
        'authorization',
        'auth_code',
        'password',
        'password_confirmation',
        'email',
        'voice',
        'fax',
        'street_1',
        'street_2',
    ];

    /**
     * Get global configuration schema for admin panel.
     */
    public function getConfigSchema(): array
    {
        return [
            'reseller_id' => [
                'type' => 'text',
                'label' => 'Reseller ID',
                'required' => true,
                'rules' => 'required|string',
                'helper' => 'Your RDASH / RNA.id Reseller ID (used as HTTP Basic Auth username).',
            ],
            'api_key' => [
                'type' => 'password',
                'label' => 'API Key',
                'required' => true,
                'rules' => 'required|string',
                'helper' => 'API key generated in your RDASH dashboard (ensure this server IP is whitelisted).',
            ],
            'sandbox' => [
                'type' => 'toggle',
                'label' => 'Sandbox / Test Mode',
                'default' => false,
                'rules' => 'boolean',
                'helper' => 'Enable to use https://api.sandbox-rdash.id/v1 for testing. Keep disabled in production (https://api.rdash.id/v1).',
            ],
            'default_nameservers' => [
                'type' => 'textarea',
                'label' => 'Default Nameservers (Optional)',
                'required' => false,
                'rules' => 'nullable|string',
                'helper' => 'One nameserver per line (2–5 entries). Used when the client does not specify custom nameservers.',
            ],
        ];
    }

    /**
     * Verify RDASH API credentials and IP whitelist via GET /account/profile.
     */
    public function testConnection(array $config): bool
    {
        $this->request('GET', '/account/profile', [], $config, 15);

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
     * Fetch 1-year wholesale TLD pricing from RDASH (paginated GET /account/prices).
     *
     * @return array<string, array{currency: string, register_price: float, transfer_price: float, renew_price: float}>
     */
    public function getTldPricing(): array
    {
        $pricing = [];
        $page = 1;
        $maxPages = 50;

        do {
            $response = $this->request('GET', '/account/prices', [
                'page' => $page,
                'limit' => 100,
            ], null, 60);

            $items = $response['data'] ?? [];
            if (!is_array($items) || empty($items)) {
                break;
            }

            foreach ($items as $item) {
                $extension = $item['domain_extension'] ?? [];
                $status = isset($extension['status']) ? (int) $extension['status'] : 1;
                if ($status !== 1) {
                    continue;
                }

                $tld = ltrim(strtolower(trim((string) ($extension['extension'] ?? ''))), '.');
                if ($tld === '') {
                    continue;
                }

                $currency = strtoupper(trim((string) ($item['currency'] ?? 'IDR'))) ?: 'IDR';
                $registerPrice = (float) ($item['registration']['1'] ?? $item['registration'][1] ?? 0);
                $renewPrice = (float) ($item['renewal']['1'] ?? $item['renewal'][1] ?? 0);
                $transferPrice = (float) ($item['transfer'] ?? 0);

                if ($registerPrice <= 0 && $renewPrice <= 0 && $transferPrice <= 0) {
                    continue;
                }

                $pricing[$tld] = [
                    'currency' => $currency,
                    'register_price' => $registerPrice,
                    'transfer_price' => $transferPrice,
                    'renew_price' => $renewPrice,
                ];
            }

            $lastPage = (int) ($response['meta']['last_page'] ?? $page);
            $page++;
        } while ($page <= $lastPage && $page <= $maxPages);

        return $pricing;
    }

    /**
     * Check domain availability via GET /domains/availability.
     *
     * @return array{available: bool, premium: bool, price: ?float}
     */
    public function checkAvailability(string $domain): array
    {
        $domain = strtolower(trim($domain));

        $response = $this->request('GET', '/domains/availability', [
            'domain' => $domain,
            'include_premium_domains' => 1,
        ]);

        $data = $response['data'] ?? null;
        if (!is_array($data)) {
            throw new RegistrarException('Failed to parse RDASH domain availability response.');
        }

        // OpenAPI spec documents array items while the live example returns a single object.
        $entry = isset($data[0]) && is_array($data[0]) ? $data[0] : $data;

        $available = (bool) ($entry['available'] ?? false);
        $isPremium = (bool) ($entry['is_premium_name'] ?? false);
        $price = $isPremium && isset($entry['premium_registration_price'])
            ? (float) $entry['premium_registration_price']
            : null;

        return [
            'available' => $available,
            'premium' => $isPremium,
            'price' => $price,
        ];
    }

    /**
     * Register a new domain via POST /domains.
     */
    public function create(Registrant $registrant): void
    {
        $customerId = $this->resolveCustomerId($registrant);
        $years = max(1, min(10, (int) ($registrant->years ?: 1)));

        $payload = [
            'name' => strtolower(trim($registrant->domain)),
            'period' => $years,
            'customer_id' => $customerId,
            'include_premium_domains' => 0,
        ];

        $nameservers = $this->resolveRegistrationNameservers($registrant);
        foreach ($nameservers as $idx => $ns) {
            $payload["nameserver[{$idx}]"] = $ns;
        }

        $response = $this->request('POST', '/domains', $payload);
        $domainData = $response['data'] ?? [];

        $configuration = $registrant->configuration ?? [];
        $configuration['rdash_customer_id'] = $customerId;

        if (!empty($domainData['id'])) {
            $configuration['rdash_domain_id'] = (int) $domainData['id'];
        }
        if (isset($domainData['whois_protection'])) {
            $configuration['whois_privacy'] = (bool) $domainData['whois_protection'];
        }
        if (isset($domainData['is_locked'])) {
            $configuration['registrar_lock'] = (bool) $domainData['is_locked'];
        }
        $resolvedNameservers = $nameservers;
        if (empty($resolvedNameservers)) {
            for ($i = 1; $i <= 5; $i++) {
                $ns = trim((string) ($domainData["nameserver_{$i}"] ?? ''));
                if ($ns !== '') {
                    $resolvedNameservers[] = $ns;
                }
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
     * Initiate a domain transfer via POST /domains/transfer.
     */
    public function transfer(Registrant $registrant, string $eppCode): void
    {
        $eppCode = trim($eppCode);
        if ($eppCode === '') {
            throw new RegistrarException("An EPP / Authorization code is required to transfer {$registrant->domain}.");
        }

        $customerId = $this->resolveCustomerId($registrant);
        $years = max(1, min(10, (int) ($registrant->years ?: 1)));

        $payload = [
            'name' => strtolower(trim($registrant->domain)),
            'auth_code' => $eppCode,
            'period' => $years,
            'customer_id' => $customerId,
        ];

        $nameservers = $this->resolveRegistrationNameservers($registrant);
        foreach ($nameservers as $idx => $ns) {
            $payload["nameserver[{$idx}]"] = $ns;
        }

        $response = $this->request('POST', '/domains/transfer', $payload);
        $domainData = $response['data'] ?? [];

        $configuration = $registrant->configuration ?? [];
        $configuration['rdash_customer_id'] = $customerId;

        if (!empty($domainData['id'])) {
            $configuration['rdash_domain_id'] = (int) $domainData['id'];
        }

        $registrant->update([
            'configuration' => $configuration,
        ]);
    }

    /**
     * Renew a domain via POST /domains/{domain_id}/renew.
     */
    public function renew(Registrant $registrant, int $years = 1): void
    {
        $domainInfo = $this->fetchDomainDetails($registrant);
        $domainId = (int) ($domainInfo['id'] ?? 0);

        if ($domainId <= 0) {
            throw new RegistrarException("Could not resolve RDASH domain ID for {$registrant->domain}.");
        }

        $currentDate = $registrant->expires_at?->format('Y-m-d')
            ?? $this->parseDateOnly((string) ($domainInfo['expired_at'] ?? ''));

        if (!$currentDate) {
            throw new RegistrarException("Could not determine current expiry date for {$registrant->domain}.");
        }

        $years = max(1, min(10, $years));

        $this->request('POST', "/domains/{$domainId}/renew", [
            'period' => $years,
            'current_date' => $currentDate,
        ]);
    }

    /**
     * Suspend a domain via PUT /domains/{domain_id}/suspended.
     */
    public function suspend(Registrant $registrant): void
    {
        $domainId = $this->resolveDomainId($registrant);

        $this->request('PUT', "/domains/{$domainId}/suspended", [
            'type' => 2,
            'reason' => 'Suspended by billing system',
        ]);
    }

    /**
     * Unsuspend a domain via DELETE /domains/{domain_id}/suspended.
     */
    public function unsuspend(Registrant $registrant): void
    {
        $domainId = $this->resolveDomainId($registrant);

        $this->request('DELETE', "/domains/{$domainId}/suspended");
    }

    /**
     * Get current nameservers from domain details.
     *
     * @return array<int, string>
     */
    public function getNameservers(Registrant $registrant): array
    {
        $data = $this->fetchDomainDetails($registrant);
        $nameservers = [];

        for ($i = 1; $i <= 5; $i++) {
            $ns = trim((string) ($data["nameserver_{$i}"] ?? ''));
            if ($ns !== '') {
                $nameservers[] = $ns;
            }
        }

        return $nameservers;
    }

    /**
     * Update custom nameservers via PUT /domains/{domain_id}/ns.
     *
     * @param  array<int, string>  $nameservers
     */
    public function setNameservers(Registrant $registrant, array $nameservers): void
    {
        $clean = array_slice(array_values(array_filter(array_map('trim', $nameservers))), 0, 5);

        if (count($clean) < 2) {
            throw new RegistrarException('At least two nameservers are required by RDASH.');
        }

        $domainId = $this->resolveDomainId($registrant);
        $payload = [];
        foreach ($clean as $idx => $ns) {
            $payload["nameserver[{$idx}]"] = $ns;
        }

        $this->request('PUT', "/domains/{$domainId}/ns", $payload);

        $configuration = $registrant->configuration ?? [];
        $configuration['nameservers'] = $clean;

        $registrant->update([
            'configuration' => $configuration,
        ]);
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
            $defaults = array_slice(
                array_values(array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', $defaultRaw) ?: []))),
                0,
                5
            );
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
     * Sync domain status, expiry date, lock state, WHOIS protection, and nameservers.
     *
     * @return array{status: string, expires_at: ?string}
     */
    public function syncStatus(Registrant $registrant): array
    {
        $data = $this->fetchDomainDetails($registrant);

        $statusLabel = strtolower(trim((string) ($data['status_label'] ?? '')));
        $statusCode = isset($data['status']) ? (int) $data['status'] : null;

        $status = match (true) {
            $statusCode === 1 || $statusLabel === 'active' => 'active',
            str_contains($statusLabel, 'transfer') => 'pending_transfer',
            str_contains($statusLabel, 'suspend') => 'suspended',
            str_contains($statusLabel, 'expired'), str_contains($statusLabel, 'grace'), str_contains($statusLabel, 'redemption') => 'expired',
            str_contains($statusLabel, 'cancel'), str_contains($statusLabel, 'delet'), str_contains($statusLabel, 'terminat') => 'cancelled',
            default => $registrant->status,
        };

        $expiresAt = null;
        if (!empty($data['expired_at'])) {
            try {
                $expiresAt = Carbon::parse((string) $data['expired_at'])->startOfDay()->toDateTimeString();
            } catch (\Throwable) {
                $expiresAt = $registrant->expires_at?->toDateTimeString();
            }
        } else {
            $expiresAt = $registrant->expires_at?->toDateTimeString();
        }

        $configuration = $registrant->configuration ?? [];
        if (!empty($data['id'])) {
            $configuration['rdash_domain_id'] = (int) $data['id'];
        }
        if (isset($data['is_locked'])) {
            $configuration['registrar_lock'] = (bool) $data['is_locked'];
        }
        if (isset($data['whois_protection'])) {
            $configuration['whois_privacy'] = (bool) $data['whois_protection'];
        }
        if (isset($data['whois_protection_allowed'])) {
            $configuration['whois_privacy_allowed'] = (bool) $data['whois_protection_allowed'];
        }
        if (isset($data['whois_protection_purchased'])) {
            $configuration['whois_privacy_purchased'] = (bool) $data['whois_protection_purchased'];
        }

        $nsList = [];
        for ($i = 1; $i <= 5; $i++) {
            $ns = trim((string) ($data["nameserver_{$i}"] ?? ''));
            if ($ns !== '') {
                $nsList[] = $ns;
            }
        }
        if (!empty($nsList)) {
            $configuration['nameservers'] = $nsList;
        }

        $registrant->update([
            'configuration' => $configuration,
        ]);

        return [
            'status' => $status,
            'expires_at' => $expiresAt,
        ];
    }

    /**
     * Fetch DNS records from GET /domains/{domain_id}/dns.
     *
     * @return array<int, array{id: string|int|null, name: string, type: string, content: string, ttl: int}>
     */
    public function getDnsRecords(Registrant $registrant): array
    {
        $domainId = $this->resolveDomainId($registrant);
        $response = $this->request('GET', "/domains/{$domainId}/dns");
        $items = $response['data'] ?? [];
        if (!is_array($items)) {
            return [];
        }

        $domain = strtolower(trim($registrant->domain));
        $records = [];

        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }

            $prefix = trim((string) ($item['prefix'] ?? ''));
            if ($prefix === '') {
                $rawName = rtrim(strtolower(trim((string) ($item['name'] ?? ''))), '.');
                if ($rawName === '' || $rawName === $domain) {
                    $prefix = '@';
                } elseif (str_ends_with($rawName, '.' . $domain)) {
                    $prefix = substr($rawName, 0, -(strlen($domain) + 1));
                } else {
                    $prefix = $rawName;
                }
            }

            $records[] = [
                'id' => null,
                'name' => $prefix,
                'type' => strtoupper(trim((string) ($item['type'] ?? 'A'))),
                'content' => trim((string) ($item['content'] ?? '')),
                'ttl' => max(60, (int) ($item['ttl'] ?? 3600)),
            ];
        }

        return $records;
    }

    /**
     * Add or upsert a single DNS record via PUT /domains/{domain_id}/dns.
     * Falls back to POST /domains/{domain_id}/dns to initialize the DNS zone on first record.
     *
     * @param  array{name: string, type: string, content: string, ttl: int}  $record
     */
    public function addDnsRecord(Registrant $registrant, array $record): void
    {
        $domainId = $this->resolveDomainId($registrant);
        $name = trim($record['name']);
        $type = strtoupper(trim($record['type']));
        $content = trim($record['content']);
        $ttl = max(60, (int) ($record['ttl'] ?? 3600));

        try {
            $this->request('PUT', "/domains/{$domainId}/dns", [
                'name' => $name,
                'type' => $type,
                'content' => $content,
                'ttl' => $ttl,
            ]);
        } catch (RegistrarException $e) {
            if (!str_contains(strtolower($e->getMessage()), 'create domain zone first')) {
                throw $e;
            }

            $this->request('POST', "/domains/{$domainId}/dns", [
                'records[0][name]' => $name,
                'records[0][type]' => $type,
                'records[0][content]' => $content,
                'records[0][ttl]' => $ttl,
            ]);
        }
    }

    /**
     * Update an existing DNS record (deletes previous entry when key attributes changed).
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
        $origName = trim((string) ($record['original_name'] ?? ''));
        $origType = strtoupper(trim((string) ($record['original_type'] ?? '')));
        $origContent = trim((string) ($record['original_content'] ?? ''));

        $newName = trim($record['name']);
        $newType = strtoupper(trim($record['type']));
        $newContent = trim($record['content']);

        if (
            $origName !== '' && $origType !== '' && $origContent !== ''
            && ($origName !== $newName || $origType !== $newType || $origContent !== $newContent)
        ) {
            $this->deleteDnsRecord($registrant, [
                'name' => $origName,
                'type' => $origType,
                'content' => $origContent,
            ]);
        }

        $this->addDnsRecord($registrant, [
            'name' => $newName,
            'type' => $newType,
            'content' => $newContent,
            'ttl' => max(60, (int) ($record['ttl'] ?? 3600)),
        ]);
    }

    /**
     * Delete a single DNS record via DELETE /domains/{domain_id}/dns/record.
     *
     * @param  array{id?: string|int|null, name: string, type: string, content: string}  $record
     */
    public function deleteDnsRecord(Registrant $registrant, array $record): void
    {
        $domainId = $this->resolveDomainId($registrant);

        $this->request('DELETE', "/domains/{$domainId}/dns/record", [
            'name' => trim($record['name']),
            'type' => strtoupper(trim($record['type'])),
            'content' => trim($record['content']),
        ]);
    }

    /**
     * Fetch domain forwarding rules via GET /domains/{domain_id}/forwarding.
     *
     * @return array<int, array{id: string|int, from: string, to: string}>
     */
    public function getForwardings(Registrant $registrant): array
    {
        $domainId = $this->resolveDomainId($registrant);
        $response = $this->request('GET', "/domains/{$domainId}/forwarding");
        $items = $response['data'] ?? [];
        if (!is_array($items)) {
            return [];
        }

        $rules = [];
        foreach ($items as $item) {
            if (!is_array($item) || !isset($item['id'])) {
                continue;
            }

            $rules[] = [
                'id' => $item['id'],
                'from' => trim((string) ($item['from'] ?? '@')),
                'to' => trim((string) ($item['to'] ?? '')),
            ];
        }

        return $rules;
    }

    /**
     * Create or update a domain forwarding rule via POST /domains/{domain_id}/forwarding.
     */
    public function setForwarding(Registrant $registrant, string $from, string $to): void
    {
        $domainId = $this->resolveDomainId($registrant);

        $this->request('POST', "/domains/{$domainId}/forwarding", [
            'from' => trim($from),
            'to' => trim($to),
        ]);
    }

    /**
     * Delete a domain forwarding rule via DELETE /domains/{domain_id}/forwarding/{forwarding_id}.
     */
    public function deleteForwarding(Registrant $registrant, string|int $id): void
    {
        $domainId = $this->resolveDomainId($registrant);

        $this->request('DELETE', "/domains/{$domainId}/forwarding/{$id}");
    }

    /**
     * Fetch child nameservers (hosts) via GET /domains/{domain_id}/hosts.
     *
     * @return array<int, array{id: string|int|null, hostname: string, ip_address: string}>
     */
    public function getChildNameservers(Registrant $registrant): array
    {
        $domainId = $this->resolveDomainId($registrant);
        $response = $this->request('GET', "/domains/{$domainId}/hosts");
        $items = $response['data'] ?? [];
        if (!is_array($items)) {
            return [];
        }

        $hosts = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }

            $hosts[] = [
                'id' => $item['id'] ?? null,
                'hostname' => strtolower(trim((string) ($item['hostname'] ?? ''))),
                'ip_address' => trim((string) ($item['ip_address'] ?? '')),
            ];
        }

        return $hosts;
    }

    /**
     * Create a child nameserver (glue record) via POST /domains/{domain_id}/hosts.
     */
    public function addChildNameserver(Registrant $registrant, string $hostname, string $ipAddress): void
    {
        $domainId = $this->resolveDomainId($registrant);

        $this->request('POST', "/domains/{$domainId}/hosts", [
            'hostname' => strtolower(trim($hostname)),
            'ip_address' => trim($ipAddress),
        ]);
    }

    /**
     * Update a child nameserver via PUT /domains/{domain_id}/hosts/{host_id}.
     */
    public function updateChildNameserver(Registrant $registrant, string|int $id, string $hostname, string $ipAddress): void
    {
        $domainId = $this->resolveDomainId($registrant);

        $this->request('PUT', "/domains/{$domainId}/hosts/{$id}", [
            'hostname' => strtolower(trim($hostname)),
            'ip_address' => trim($ipAddress),
        ]);
    }

    /**
     * Delete a child nameserver via DELETE /domains/{domain_id}/hosts/{host_id}.
     */
    public function deleteChildNameserver(Registrant $registrant, string|int $id, string $hostname): void
    {
        $domainId = $this->resolveDomainId($registrant);

        $this->request('DELETE', "/domains/{$domainId}/hosts/{$id}");
    }

    /**
     * Fetch structured WHOIS information via GET /domains/whois.
     *
     * @return array{
     *     status: array<int, string>,
     *     dnssec: ?string,
     *     created_at: ?string,
     *     updated_at: ?string,
     *     expires_at: ?string,
     *     nameservers: array<int, string>,
     * }
     */
    public function getWhois(Registrant $registrant): array
    {
        $response = $this->request('GET', '/domains/whois', [
            'domain' => strtolower(trim($registrant->domain)),
        ]);

        $data = $response['data'] ?? [];
        if (!is_array($data)) {
            return ['status' => [], 'nameservers' => []];
        }

        $statuses = array_values(array_filter(array_map('strval', (array) ($data['status'] ?? []))));
        $nameservers = array_values(array_filter(array_map('strval', (array) ($data['nameserver'] ?? []))));

        return [
            'status' => $statuses,
            'dnssec' => !empty($data['dnssec']) ? (string) $data['dnssec'] : null,
            'created_at' => !empty($data['created_at']) ? (string) $data['created_at'] : null,
            'updated_at' => !empty($data['updated_at']) ? (string) $data['updated_at'] : null,
            'expires_at' => !empty($data['expired_at']) ? (string) $data['expired_at'] : null,
            'nameservers' => $nameservers,
        ];
    }

    /**
     * Define custom client area actions for RDASH domains.
     *
     * @return array<string, array<string, mixed>>
     */
    public function getClientAction(Registrant $registrant): array
    {
        $config = $registrant->configuration ?? [];
        $isLocked = (bool) ($config['registrar_lock'] ?? false);

        return [
            'registrar_lock' => [
                'type' => 'submit',
                'label' => $isLocked ? 'Unlock Domain' : 'Lock Domain',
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
        $domainId = $this->resolveDomainId($registrant);
        $config = $registrant->configuration ?? [];

        if ($slug === 'registrar_lock') {
            $isLocked = (bool) ($config['registrar_lock'] ?? false);
            $newState = !$isLocked;

            if ($newState) {
                $this->request('PUT', "/domains/{$domainId}/locked", [
                    'reason' => 'Locked by client',
                ]);
            } else {
                $this->request('DELETE', "/domains/{$domainId}/locked");
            }

            $config['registrar_lock'] = $newState;
            $registrant->update(['configuration' => $config]);

            return $newState
                ? 'Domain lock has been enabled.'
                : 'Domain lock has been disabled.';
        }

        if ($slug === 'epp_code') {
            $response = $this->request('GET', "/domains/{$domainId}/auth_code");
            $authCode = trim((string) ($response['data'] ?? ''));

            if ($authCode === '') {
                throw new RegistrarException('RDASH did not return an EPP code for this domain.');
            }

            return "EPP Code: {$authCode}";
        }

        return null;
    }

    /**
     * Find an existing RDASH customer ID by email or create a new customer from User & UserBilling.
     */
    private function resolveCustomerId(Registrant $registrant): int
    {
        $cachedId = $registrant->configuration['rdash_customer_id'] ?? null;
        if (!empty($cachedId)) {
            return (int) $cachedId;
        }

        $user = $registrant->user;
        if (!$user) {
            throw new RegistrarException('Registrant user record is missing.');
        }

        $email = trim((string) $user->email);
        if ($email === '') {
            throw new RegistrarException('Client email address is required for domain registration.');
        }

        $existing = $this->request('GET', '/customers', [
            'email' => $email,
            'limit' => 10,
        ]);

        foreach (($existing['data'] ?? []) as $customer) {
            if (strtolower((string) ($customer['email'] ?? '')) === strtolower($email) && !empty($customer['id'])) {
                return (int) $customer['id'];
            }
        }

        $billing = $user->billing;
        if (!$billing) {
            throw new RegistrarException('Client billing profile is incomplete. Please complete address and phone details before registering a domain.');
        }

        $fullName = trim($user->first_name . ' ' . $user->last_name);
        $organization = trim((string) $billing->company_name) ?: $fullName;
        $street1 = trim((string) $billing->street_address_1);
        $street2 = trim((string) $billing->street_address_2);
        $city = trim((string) $billing->city);
        $state = trim((string) $billing->state);
        $postcode = trim((string) $billing->postcode);
        $countryCode = strtoupper(trim((string) $billing->country));
        $phone = preg_replace('/[^\d\+]/', '', trim((string) $billing->phone_number)) ?? '';

        $missing = [];
        foreach ([
            'full name' => $fullName,
            'street address' => $street1,
            'city' => $city,
            'state/province' => $state,
            'postal code' => $postcode,
            'country' => $countryCode,
            'phone number' => $phone,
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

        if (strlen($countryCode) !== 2) {
            throw new RegistrarException("Client billing country must be a 2-letter ISO code (received: \"{$countryCode}\").");
        }

        $digitsLen = strlen(preg_replace('/\D+/', '', $phone) ?? '');
        if ($digitsLen < 9 || $digitsLen > 20) {
            throw new RegistrarException('Client phone number must contain between 9 and 20 digits for RDASH.');
        }

        $password = Str::password(18, true, true, true, false);

        $payload = [
            'name' => $fullName,
            'email' => $email,
            'password' => $password,
            'password_confirmation' => $password,
            'organization' => $organization,
            'street_1' => $street1,
            'city' => $city,
            'state' => $state,
            'country_code' => $countryCode,
            'postal_code' => $postcode,
            'voice' => $phone,
        ];

        if ($street2 !== '') {
            $payload['street_2'] = $street2;
        }

        $created = $this->request('POST', '/customers', $payload);
        $customerId = (int) ($created['data']['id'] ?? 0);

        if ($customerId <= 0) {
            throw new RegistrarException('RDASH failed to return a customer ID after creation.');
        }

        return $customerId;
    }

    /**
     * Resolve RDASH domain ID from cached registrant configuration or lookup by domain name.
     */
    private function resolveDomainId(Registrant $registrant): int
    {
        $cachedId = $registrant->configuration['rdash_domain_id'] ?? null;
        if (!empty($cachedId)) {
            return (int) $cachedId;
        }

        $data = $this->fetchDomainDetails($registrant);
        $domainId = (int) ($data['id'] ?? 0);

        if ($domainId <= 0) {
            throw new RegistrarException("Could not find domain {$registrant->domain} in RDASH.");
        }

        $config = $registrant->configuration ?? [];
        $config['rdash_domain_id'] = $domainId;
        $registrant->update(['configuration' => $config]);

        return $domainId;
    }

    /**
     * Fetch domain details from RDASH using domain ID when cached or domain name fallback.
     *
     * @return array<string, mixed>
     */
    private function fetchDomainDetails(Registrant $registrant): array
    {
        $cachedId = $registrant->configuration['rdash_domain_id'] ?? null;

        if (!empty($cachedId)) {
            $response = $this->request('GET', "/domains/{$cachedId}");
        } else {
            $response = $this->request('GET', '/domains/details', [
                'domain_name' => strtolower(trim($registrant->domain)),
            ]);
        }

        $data = $response['data'] ?? null;
        if (!is_array($data) || empty($data)) {
            throw new RegistrarException("Failed to fetch RDASH domain details for {$registrant->domain}.");
        }

        return $data;
    }

    /**
     * Resolve custom nameservers from the registrant order or plugin defaults (2–5 entries).
     *
     * @return array<int, string>
     */
    private function resolveRegistrationNameservers(Registrant $registrant): array
    {
        $orderNs = $registrant->nameservers;
        if (is_array($orderNs)) {
            $clean = array_slice(array_values(array_filter(array_map('trim', $orderNs))), 0, 5);
            if (count($clean) >= 2) {
                return $clean;
            }
        }

        $defaultRaw = (string) $this->getInstanceConfig('default_nameservers', '');
        if (trim($defaultRaw) !== '') {
            $defaults = array_slice(
                array_values(array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', $defaultRaw) ?: []))),
                0,
                5
            );
            if (count($defaults) >= 2) {
                return $defaults;
            }
        }

        return [];
    }

    /**
     * Parse an RDASH date string into Y-m-d format.
     */
    private function parseDateOnly(string $rawDate): ?string
    {
        if (trim($rawDate) === '') {
            return null;
        }

        try {
            return Carbon::parse($rawDate)->format('Y-m-d');
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Execute an HTTP request against the RDASH Open API v1 using HTTP Basic Auth.
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>|null  $overrideConfig
     * @return array<string, mixed>
     */
    private function request(
        string $method,
        string $endpoint,
        array $params = [],
        ?array $overrideConfig = null,
        int $timeout = 30,
    ): array {
        $config = $overrideConfig ?? $this->instanceConfig;

        $resellerId = trim((string) ($config['reseller_id'] ?? ''));
        $apiKey = trim((string) ($config['api_key'] ?? ''));
        $sandbox = filter_var($config['sandbox'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $baseUrl = rtrim($sandbox ? self::SANDBOX_API_URL : self::PRODUCTION_API_URL, '/');

        if ($resellerId === '' || $apiKey === '') {
            throw new RegistrarException('RDASH Reseller ID and API Key are required.');
        }

        $url = $baseUrl . '/' . ltrim($endpoint, '/');
        $verb = strtoupper($method);

        try {
            $http = Http::withBasicAuth($resellerId, $apiKey)
                ->acceptJson()
                ->connectTimeout(30)
                ->timeout($timeout);

            $response = match ($verb) {
                'GET' => $http->get($url, $params),
                'POST' => $http->asForm()->post($url, $params),
                'PUT' => $http->asForm()->put($url, $params),
                'DELETE' => empty($params) ? $http->delete($url) : $http->asForm()->delete($url, $params),
                default => throw new RegistrarException("Unsupported HTTP method: {$verb}"),
            };

            $body = $response->json();

            if (!$response->successful() || (is_array($body) && isset($body['success']) && $body['success'] === false)) {
                $errorMessage = $this->extractErrorMessage($body, $response->status());
                throw new RegistrarException(
                    "RDASH API Error: {$errorMessage}",
                    ['endpoint' => $endpoint, 'status' => $response->status()],
                );
            }

            if (!is_array($body)) {
                $contentType = trim($response->header('Content-Type')) ?: 'unknown';
                $effectiveUri = (string) ($response->effectiveUri() ?? $url);
                $safeEffectiveUri = $this->redactMessage($effectiveUri);
                $bodyPreview = Str::limit(trim(preg_replace('/\s+/', ' ', strip_tags($response->body())) ?? ''), 120);

                $details = "HTTP {$response->status()}, Content-Type: {$contentType}, URL: {$safeEffectiveUri}";
                if ($bodyPreview !== '') {
                    $details .= ", Body: {$this->redactMessage($bodyPreview)}";
                }

                throw new RegistrarException(
                    "Failed to parse RDASH JSON API response ({$details}).",
                    [
                        'endpoint' => $endpoint,
                        'status' => $response->status(),
                        'content_type' => $contentType,
                        'effective_url' => $safeEffectiveUri,
                    ],
                );
            }

            return $body;
        } catch (RegistrarException $e) {
            Log::error("RDASH API Error: {$this->redactMessage($e->getMessage())}", [
                'method' => $verb,
                'endpoint' => $endpoint,
                'params' => $this->redactPayload($params),
            ]);

            throw $e;
        } catch (\Throwable $e) {
            $safeMessage = $this->redactMessage($e->getMessage());

            Log::error("RDASH Communication Error: {$safeMessage}", [
                'method' => $verb,
                'endpoint' => $endpoint,
                'params' => $this->redactPayload($params),
            ]);

            throw new RegistrarException(
                "RDASH Communication Error: {$safeMessage}",
                ['endpoint' => $endpoint],
                0,
                null,
            );
        }
    }

    /**
     * Extract a readable error message from RDASH JSON error payloads (including Laravel-style validation errors).
     */
    private function extractErrorMessage(mixed $body, int $status): string
    {
        if (!is_array($body)) {
            return "HTTP {$status}";
        }

        $messages = [];
        if (!empty($body['message']) && is_string($body['message'])) {
            $messages[] = trim($body['message']);
        }

        if (!empty($body['errors']) && is_array($body['errors'])) {
            foreach ($body['errors'] as $field => $errorList) {
                $text = is_array($errorList) ? implode(', ', $errorList) : (string) $errorList;
                $messages[] = "{$field}: {$text}";
            }
        }

        return !empty($messages) ? implode(' | ', $messages) : "HTTP {$status}";
    }

    /**
     * Redact credentials, auth codes, and client PII before writing to logs.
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
