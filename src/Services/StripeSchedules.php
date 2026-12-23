<?php

namespace SubKit\Services;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use Laravel\Cashier\Subscription as CashierSubscription;
use Stripe\Exception\InvalidRequestException;
use Throwable;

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

        $price = $stripe->prices->retrieve($newPriceId);
        $interval = $price->recurring->interval ?? 'month';
        $count = (int) ($price->recurring->interval_count ?? 1);

        $schedule = $stripe->subscriptionSchedules->create(['from_subscription' => $subscription->stripe_id]);
        $current = $schedule->phases[0];

        try {
            $this->setPhases($stripe, $schedule->id, $item->price->id, $quantity, $current, $newPriceId, $interval, $count);
        } catch (Throwable $e) {
            // Do not leave the subscription held by a one-phase schedule nobody asked for.
            try {
                $stripe->subscriptionSchedules->release($schedule->id);
            } catch (Throwable) {
            }

            throw $e;
        }

        return Carbon::createFromTimestamp($current->end_date);
    }

    /**
     * Current price until the end of the paid period, then the new price for one billing period
     * (after which the schedule releases the subscription). Stripe API versions since 2026 describe the
     * length of a phase as `duration`; older ones take `iterations`, so fall back when `duration` is unknown.
     */
    private function setPhases(object $stripe, string $scheduleId, string $currentPrice, int $quantity, object $current, string $newPriceId, string $interval, int $count): void
    {
        // The phases sent here replace the ones Stripe copied from the subscription: without its
        // trial_end a running trial would end now and the full current price would be invoiced.
        $trial = ($current->trial_end ?? null) ? ['trial_end' => $current->trial_end] : [];

        $payload = fn (array $length) => [
            'end_behavior' => 'release',
            'metadata' => ['subkit_pending_price' => $newPriceId],
            'phases' => [
                [
                    'items' => [['price' => $currentPrice, 'quantity' => $quantity]],
                    'start_date' => $current->start_date,
                    'end_date' => $current->end_date,
                ] + $trial,
                [
                    'items' => [['price' => $newPriceId, 'quantity' => $quantity]],
                    'proration_behavior' => 'none',
                ] + $length,
            ],
        ];

        try {
            $stripe->subscriptionSchedules->update($scheduleId, $payload(['duration' => ['interval' => $interval, 'interval_count' => $count]]));
        } catch (InvalidRequestException $e) {
            if (! str_contains($e->getMessage(), 'duration')) {
                throw $e;
            }

            $stripe->subscriptionSchedules->update($scheduleId, $payload(['iterations' => 1]));
        }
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
