<?php

namespace SubKit\Exceptions;

use Laravel\Cashier\Subscription as CashierSubscription;
use RuntimeException;

/**
 * Thrown by checkout() when the billable already has a live paid subscription in the plan's group:
 * a second one would be charged in parallel. Switch plans with changePlan() instead.
 */
class PlanChangeRequiredException extends RuntimeException
{
    public function __construct(public readonly CashierSubscription $subscription, public readonly string $planCode)
    {
        parent::__construct("The billable already has a paid subscription in this plan's group; change its plan to [{$planCode}] instead of starting a new subscription.");
    }
}
