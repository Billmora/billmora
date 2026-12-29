<?php

namespace App\Contracts\Registrar;

use App\Models\Registrant;

interface ManagesForwarding
{
    /**
     * Fetch domain forwarding / URL redirect rules for the domain.
     *
     * @return array<int, array{
     *     id: string|int,
     *     from: string,
     *     to: string,
     * }>
     */
    public function getForwardings(Registrant $registrant): array;

    /**
     * Create or update a domain forwarding rule.
     */
    public function setForwarding(Registrant $registrant, string $from, string $to): void;

    /**
     * Delete a domain forwarding rule by its provider identifier.
     */
    public function deleteForwarding(Registrant $registrant, string|int $id): void;
}
