<?php

namespace App\Contracts\Registrar;

interface SyncsTldPricing
{
    /**
     * Fetch 1-year wholesale TLD pricing from the registrar.
     * Keys must be normalized lowercase TLDs without a leading dot (e.g. 'com', 'co.id').
     *
     * @return array<string, array{
     *     currency: string,
     *     register_price: float,
     *     transfer_price: float,
     *     renew_price: float,
     *     min_years?: int,
     *     max_years?: int,
     * }>
     */
    public function getTldPricing(): array;
}
