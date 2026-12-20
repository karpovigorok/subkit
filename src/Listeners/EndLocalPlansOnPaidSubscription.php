<?php

namespace SubKit\Listeners;

use SubKit\Events\SubscriptionCreated;
use SubKit\Services\LocalSubscriptions;

/**
 * A local ($0, demo) plan is a stand-in until the billable pays. When a real subscription is
 * created, the local one ends, so a billable never holds two active plans.
 * Controlled by `subkit.end_local_plans_on_paid`.
 */
class EndLocalPlansOnPaidSubscription
{
    public function handle(SubscriptionCreated $event): void
    {
        if (! config('subkit.end_local_plans_on_paid', true)) {
            return;
        }

        if (! $event->subscription || LocalSubscriptions::isLocal($event->subscription)) {
            return;
        }

        LocalSubscriptions::endAllFor($event->user);
    }
}
