<?php

namespace App\Contracts\Provisioning;

use App\Support\ServiceCheckoutContext;

interface ValidatesBeforeCart
{
    /**
     * Validate service checkout input and availability before adding to cart.
     * Return null when valid, or a user-facing error message string when invalid.
     *
     * @param  \App\Support\ServiceCheckoutContext  $context
     * @return string|null
     */
    public function validateBeforeCart(ServiceCheckoutContext $context): ?string;
}
