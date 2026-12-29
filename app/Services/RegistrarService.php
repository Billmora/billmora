<?php

namespace App\Services;

use App\Contracts\Registrar\ManagesChildNameservers;
use App\Contracts\Registrar\ManagesDns;
use App\Contracts\Registrar\ManagesForwarding;
use App\Contracts\Registrar\ManagesNameservers;
use App\Contracts\Registrar\UsesDefaultNameservers;
use App\Contracts\Registrar\ValidatesBeforeCart;
use App\Contracts\Registrar\ViewsWhois;
use App\Contracts\RegistrarInterface;
use App\Models\Registrant;
use App\Models\Tld;
use App\Exceptions\RegistrarException;
use App\Support\DomainCheckoutContext;

class RegistrarService
{
    /**
     * Inject the PluginManager dependency into the service.
     *
     * @param  \App\Services\PluginManager  $manager
     */
    public function __construct(
        private PluginManager $manager
    ) {}

    /**
     * Boot and return the registrar plugin instance and its configuration for the given registrant.
     *
     * @param  \App\Models\Registrant  $registrant
     * @return array{0: \App\Contracts\RegistrarInterface, 1: array<string, mixed>}
     *
     * @throws \App\Exceptions\RegistrarException
     */
    public function bootPluginFor(Registrant $registrant): array
    {
        if (!$registrant->plugin) {
            throw new RegistrarException(__('admin/registrars.provider.driver_missing'));
        }

        if (!$registrant->plugin->is_active) {
            throw new RegistrarException(__('admin/registrars.provider.disabled', ['name' => $registrant->plugin->name]));
        }

        $plugin = $this->manager->bootInstance($registrant->plugin);

        if (!$plugin) {
            throw new RegistrarException(__('admin/registrars.provider.driver_class_missing', [
                'driver' => $registrant->plugin->provider
            ]));
        }

        $instanceConfig = $registrant->plugin->config ?? [];

        return [$plugin, $instanceConfig];
    }

    /**
     * Boot and return the registrar plugin instance and its configuration for the given Tld.
     *
     * @param  \App\Models\Tld  $tld
     * @return array{0: \App\Contracts\RegistrarInterface, 1: array<string, mixed>}
     *
     * @throws \App\Exceptions\RegistrarException
     */
    public function bootPluginForTld(Tld $tld): array
    {
        if (!$tld->plugin) {
            throw new RegistrarException(__('admin/registrars.provider.driver_missing'));
        }

        if (!$tld->plugin->is_active) {
            throw new RegistrarException(__('admin/registrars.provider.disabled', ['name' => $tld->plugin->name]));
        }

        $plugin = $this->manager->bootInstance($tld->plugin);

        if (!$plugin) {
            throw new RegistrarException(__('admin/registrars.provider.driver_class_missing', [
                'driver' => $tld->plugin->provider
            ]));
        }

        $instanceConfig = $tld->plugin->config ?? [];

        return [$plugin, $instanceConfig];
    }

    /**
     * Run the optional pre-cart validation hook on the registrar plugin for the given TLD.
     *
     * @param  \App\Models\Tld  $tld
     * @param  string  $domain
     * @param  string  $type  'register' or 'transfer'
     * @param  string|null  $eppCode
     * @return string|null
     */
    public function validateBeforeCart(Tld $tld, string $domain, string $type, ?string $eppCode): ?string
    {
        [$plugin] = $this->bootPluginForTld($tld);

        if ($plugin instanceof ValidatesBeforeCart) {
            return $plugin->validateBeforeCart(new DomainCheckoutContext(
                tld: $tld,
                domain: $domain,
                type: $type,
                eppCode: $eppCode,
            ));
        }

        return null;
    }

    /**
     * Determine optional management capabilities supported by the registrar plugin.
     *
     * @return array{nameservers: bool, dns: bool, forwarding: bool, child_nameservers: bool, default_nameservers: bool, whois: bool}
     */
    public function getCapabilities(?RegistrarInterface $plugin): array
    {
        return [
            'nameservers' => $plugin instanceof ManagesNameservers,
            'dns' => $plugin instanceof ManagesDns,
            'forwarding' => $plugin instanceof ManagesForwarding,
            'child_nameservers' => $plugin instanceof ManagesChildNameservers,
            'default_nameservers' => $plugin instanceof UsesDefaultNameservers,
            'whois' => $plugin instanceof ViewsWhois,
        ];
    }
}
