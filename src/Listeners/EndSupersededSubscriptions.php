<?php

namespace SubKit\Listeners;

use SubKit\Events\SubscriptionCreated;
use SubKit\Services\LocalSubscriptions;
use SubKit\Services\SupersededSubscriptions;

/**
 * A new real subscription supersedes the other live subscriptions of its group:
 * a local ($0 demo) one ends (`subkit.end_local_plans_on_paid`), another paid one is cancelled
 * at the provider without a refund (`subkit.end_superseded_paid_subscriptions`).
 */
class EndSupersededSubscriptions
{
    public function __construct(private readonly SupersededSubscriptions $superseded) {}

    public function handle(SubscriptionCreated $event): void
    {
        if (! $event->subscription || LocalSubscriptions::isLocal($event->subscription)) {
            return;
        }

        $this->superseded->endSupersededBy(
            $event->user,
            $event->subscription,
            local: (bool) config('subkit.end_local_plans_on_paid', true),
            paid: (bool) config('subkit.end_superseded_paid_subscriptions', true),
        );
    }
}
