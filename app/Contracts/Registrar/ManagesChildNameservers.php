<?php

namespace App\Contracts\Registrar;

use App\Models\Registrant;

interface ManagesChildNameservers
{
    /**
     * Fetch child nameservers (glue / host records) registered under the domain.
     *
     * @return array<int, array{
     *     id: string|int|null,
     *     hostname: string,
     *     ip_address: string,
     * }>
     */
    public function getChildNameservers(Registrant $registrant): array;

    /**
     * Register a new child nameserver (glue record).
     */
    public function addChildNameserver(Registrant $registrant, string $hostname, string $ipAddress): void;

    /**
     * Update an existing child nameserver IP address.
     */
    public function updateChildNameserver(Registrant $registrant, string|int $id, string $hostname, string $ipAddress): void;

    /**
     * Delete a registered child nameserver.
     */
    public function deleteChildNameserver(Registrant $registrant, string|int $id, string $hostname): void;
}
