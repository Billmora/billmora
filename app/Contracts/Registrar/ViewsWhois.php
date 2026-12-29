<?php

namespace App\Contracts\Registrar;

use App\Models\Registrant;

interface ViewsWhois
{
    /**
     * Fetch structured WHOIS / registration summary details for the domain.
     *
     * @return array{
     *     status: array<int, string>,
     *     dnssec?: string|null,
     *     created_at?: string|null,
     *     updated_at?: string|null,
     *     expires_at?: string|null,
     *     nameservers: array<int, string>,
     *     contacts?: array<string, array{
     *         name?: string|null,
     *         organization?: string|null,
     *         email?: string|null,
     *         phone?: string|null,
     *         address?: string|null,
     *     }>,
     * }
     */
    public function getWhois(Registrant $registrant): array;
}
