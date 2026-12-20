<?php

namespace SubKit\Services;

use Illuminate\Database\Eloquent\Model;
use Stripe\PaymentMethod;

/**
 * Thin seam over the Stripe API so payment-method syncing can be tested without network.
 */
class StripePaymentMethods
{
    public function find(Model $billable, string $paymentMethodId): ?PaymentMethod
    {
        return $billable->findPaymentMethod($paymentMethodId)?->asStripePaymentMethod();
    }
}
