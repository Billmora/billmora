<?php

namespace App\Contracts\Registrar;

use App\Support\DomainCheckoutContext;

interface ValidatesBeforeCart
{
    /**
     * Validate domain checkout input and availability before adding to cart.
     * Return null when valid, or a user-facing error message string when invalid.
     *
     * @param  \App\Support\DomainCheckoutContext  $context
     * @return string|null
     */
    public function validateBeforeCart(DomainCheckoutContext $context): ?string;
}
