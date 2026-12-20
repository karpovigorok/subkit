<?php

namespace SubKit\Listeners;

use SubKit\Events\SubscriptionCanceled;
use SubKit\Events\SubscriptionPlanChanged;
use SubKit\Models\ScheduledPlanChange;

/**
 * A scheduled downgrade is over once the price changed or the subscription ended.
 */
class ClearScheduledPlanChange
{
    public function handle(SubscriptionPlanChanged|SubscriptionCanceled $event): void
    {
        if ($event->subscription) {
            ScheduledPlanChange::where('subscription_id', $event->subscription->id)->delete();
        }
    }
}
