<?php

namespace SubKit\Services;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use Laravel\Cashier\Subscription as CashierSubscription;

/**
 * Thin seam over Stripe Subscription Schedules (Cashier has no API for them), so the plan-change
 * code can be tested without network. A schedule holds a downgrade until the paid period ends.
 */
class StripeSchedules
{
    /**
     * Keep the current price until the end of the paid period, then switch to $newPriceId without
     * proration. Replaces a change scheduled earlier. Returns the moment the new price starts.
     */
    public function scheduleChange(CashierSubscription $subscription, string $newPriceId): CarbonInterface
    {
        $stripe = $subscription->owner->stripe();

        $this->release($subscription);

        $item = $subscription->asStripeSubscription()->items->data[0];
        $quantity = $item->quantity ?? 1;

        $schedule = $stripe->subscriptionSchedules->create(['from_subscription' => $subscription->stripe_id]);
        $current = $schedule->phases[0];

        $stripe->subscriptionSchedules->update($schedule->id, [
            'end_behavior' => 'release',
            'metadata' => ['subkit_pending_price' => $newPriceId],
            'phases' => [
                [
                    'items' => [['price' => $item->price->id, 'quantity' => $quantity]],
                    'start_date' => $current->start_date,
                    'end_date' => $current->end_date,
                ],
                [
                    'items' => [['price' => $newPriceId, 'quantity' => $quantity]],
                    'iterations' => 1,
                    'proration_behavior' => 'none',
                ],
            ],
        ]);

        return Carbon::createFromTimestamp($current->end_date);
    }

    /** Drop the pending change (if any); the subscription then continues on its current price. */
    public function release(CashierSubscription $subscription): void
    {
        $schedule = $subscription->asStripeSubscription()->schedule ?? null;
        $id = is_object($schedule) ? $schedule->id : $schedule;

        if ($id) {
            $subscription->owner->stripe()->subscriptionSchedules->release($id);
        }
    }

    /** End of the current paid period. */
    public function periodEnd(CashierSubscription $subscription): ?CarbonInterface
    {
        $end = $subscription->asStripeSubscription()->items->data[0]->current_period_end ?? null;

        return $end ? Carbon::createFromTimestamp($end) : null;
    }
}
