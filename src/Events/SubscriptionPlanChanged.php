<?php

namespace SubKit\Events;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use Laravel\Cashier\Subscription as CashierSubscription;
use SubKit\Models\Plan;

/**
 * The price of a subscription changed: an upgrade, a downgrade that reached the end of the period,
 * or a swap made in the provider's dashboard. $from / $to are null when the price matches no plan;
 * $direction is 'upgrade' or 'downgrade' (see PlanChangeResult), null when it cannot be told.
 */
class SubscriptionPlanChanged
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public readonly Model $user,
        public readonly ?CashierSubscription $subscription,
        public readonly ?Plan $from,
        public readonly ?Plan $to,
        public readonly ?string $direction,
        public readonly array $payload,
    ) {}
}
