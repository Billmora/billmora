<?php

namespace App\Contracts\Registrar;

use App\Models\Registrant;

interface UsesDefaultNameservers
{
    /**
     * Reset the domain's nameservers back to the registrar or configured defaults.
     *
     * @return array<int, string>
     */
    public function setDefaultNameservers(Registrant $registrant): array;
}
