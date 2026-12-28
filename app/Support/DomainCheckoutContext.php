<?php

namespace App\Support;

use App\Models\Tld;

final readonly class DomainCheckoutContext
{
    /**
     * @param  \App\Models\Tld  $tld
     * @param  string  $domain
     * @param  string  $type  'register' or 'transfer'
     * @param  string|null  $eppCode
     */
    public function __construct(
        public Tld $tld,
        public string $domain,
        public string $type,
        public ?string $eppCode = null,
    ) {}
}
