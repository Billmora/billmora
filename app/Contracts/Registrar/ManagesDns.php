<?php

namespace App\Contracts\Registrar;

use App\Models\Registrant;

interface ManagesDns
{
    /**
     * Fetch DNS resource records for the domain.
     *
     * @return array<int, array{
     *     id: string|int|null,
     *     name: string,
     *     type: string,
     *     content: string,
     *     ttl: int,
     * }>
     */
    public function getDnsRecords(Registrant $registrant): array;

    /**
     * Add a single DNS resource record.
     *
     * @param  array{name: string, type: string, content: string, ttl: int}  $record
     */
    public function addDnsRecord(Registrant $registrant, array $record): void;

    /**
     * Update an existing DNS resource record.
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
    public function updateDnsRecord(Registrant $registrant, array $record): void;

    /**
     * Delete a single DNS resource record.
     *
     * @param  array{id?: string|int|null, name: string, type: string, content: string}  $record
     */
    public function deleteDnsRecord(Registrant $registrant, array $record): void;
}
