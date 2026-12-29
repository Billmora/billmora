<?php

namespace App\Contracts\Registrar;

use App\Models\Registrant;

interface ManagesNameservers
{
    /**
     * Get current nameservers for the domain.
     *
     * @return array<int, string>
     */
    public function getNameservers(Registrant $registrant): array;

    /**
     * Set nameservers for the domain.
     *
     * @param  array<int, string>  $nameservers
     */
    public function setNameservers(Registrant $registrant, array $nameservers): void;
}
