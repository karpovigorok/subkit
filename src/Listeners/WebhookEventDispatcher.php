<?php

namespace SubKit\Listeners;

use Illuminate\Database\Eloquent\Model;
use Laravel\Cashier\Events\WebhookHandled;
use Laravel\Cashier\Events\WebhookReceived;
use Laravel\Cashier\Subscription as CashierSubscription;
use SubKit\Checkout\CheckoutOptions;
use SubKit\Events\SubscriptionActivated;
use SubKit\Events\SubscriptionCanceled;
use SubKit\Events\SubscriptionCancelScheduled;
use SubKit\Events\SubscriptionCreated;
use SubKit\Events\SubscriptionPastDue;
use SubKit\Events\SubscriptionPaused;
use SubKit\Events\SubscriptionPaymentMethodChanged;
use SubKit\Events\SubscriptionPlanChanged;
use SubKit\Events\SubscriptionResumed;
use SubKit\Events\SubscriptionTrialStarted;
use SubKit\Events\TopUpPurchased;
use SubKit\Models\PlanProviderPrice;
use SubKit\Models\ScheduledPlanChange;
use SubKit\Models\TopUp;
use SubKit\Services\PlanChangeResult;

class WebhookEventDispatcher
{
    /** Stripe events that can carry a paid Top-up (the async one covers delayed payment methods). */
    private const TOP_UP_EVENTS = [
        'checkout.session.completed',
        'checkout.session.async_payment_succeeded',
    ];

    /** A schedule that ended without our doing (dashboard, expiry): any pending downgrade is gone. */
    private const SCHEDULE_ENDED_EVENTS = [
        'subscription_schedule.canceled',
        'subscription_schedule.released',
    ];

    /**
     * Cashier dispatches WebhookHandled only for event types it has its own handler for
     * (subscriptions, invoices, ...). checkout.session.* has none, so Top-ups must be read from
     * WebhookReceived, which Cashier dispatches for every event. Each type is therefore handled
     * on exactly one of the two events, so nothing is dispatched twice.
     */
    public function handle(WebhookHandled|WebhookReceived $event): void
    {
        $payload = $event->payload;
        $isTopUp = in_array($payload['type'] ?? '', self::TOP_UP_EVENTS, true);
        $isScheduleEnd = in_array($payload['type'] ?? '', self::SCHEDULE_ENDED_EVENTS, true);

        // Top-up and schedule events have no Cashier handler, so they arrive only as WebhookReceived.
        if (($isTopUp || $isScheduleEnd) !== ($event instanceof WebhookReceived)) {
            return;
        }

        if ($isScheduleEnd) {
            $this->handleScheduleEnded($payload);

            return;
        }

        $user = $this->resolveUser($payload);
        if (! $user) {
            return;
        }

        if ($isTopUp) {
            $this->handleTopUp($user, $payload);

            return;
        }

        $subscription = $this->resolveSubscription($user, $payload);

        match ($payload['type'] ?? '') {
            'customer.subscription.created' => $this->handleCreated($user, $subscription, $payload),
            'customer.subscription.updated' => $this->handleUpdated($user, $subscription, $payload),
            'customer.subscription.deleted' => SubscriptionCanceled::dispatch($user, $subscription, $payload),
            default => null,
        };
    }

    /**
     * Turn a paid one-off Top-up checkout into the provider-neutral TopUpPurchased event.
     */
    private function handleTopUp(Model $user, array $payload): void
    {
        $session = $payload['data']['object'] ?? [];
        $metadata = $session['metadata'] ?? [];
        $code = $metadata['topup_code'] ?? null;

        if (($metadata['subkit_kind'] ?? null) !== 'top-up'
            || $code === null
            || ($session['payment_status'] ?? null) !== 'paid') {
            return;
        }

        $hostMetadata = array_diff_key($metadata, array_flip(CheckoutOptions::RESERVED_METADATA_KEYS));

        TopUpPurchased::dispatch(
            $user,
            (string) $code,
            TopUp::where('code', $code)->first(),
            'stripe',
            (string) ($session['id'] ?? ''),
            $hostMetadata,
            isset($session['amount_total']) ? (int) $session['amount_total'] : null,
            isset($session['currency']) ? strtoupper((string) $session['currency']) : null,
            $payload,
        );
    }

    private function handleScheduleEnded(array $payload): void
    {
        $schedule = $payload['data']['object'] ?? [];
        $stripeSubscriptionId = $schedule['subscription'] ?? $schedule['released_subscription'] ?? null;

        if (! $stripeSubscriptionId) {
            return;
        }

        $subscription = CashierSubscription::where('stripe_id', $stripeSubscriptionId)->first();

        $pending = $subscription
            ? ScheduledPlanChange::where('subscription_id', $subscription->id)->first()
            : null;

        if ($pending === null) {
            return;
        }

        // Replacing a downgrade releases the old schedule first, and Stripe may deliver that
        // "released" event after the new downgrade was saved. An event older than the stored
        // downgrade is about the schedule it replaced, not about this one.
        $eventAt = $payload['created'] ?? null;
        if ($eventAt !== null && $pending->updated_at !== null && (int) $eventAt <= $pending->updated_at->getTimestamp()) {
            return;
        }

        $pending->delete();
    }

    private function handleCreated(Model $user, ?CashierSubscription $subscription, array $payload): void
    {
        SubscriptionCreated::dispatch($user, $subscription, $payload);

        if (($payload['data']['object']['status'] ?? '') === 'trialing') {
            SubscriptionTrialStarted::dispatch($user, $subscription, $payload);
        }
    }

    private function handleUpdated(Model $user, ?CashierSubscription $subscription, array $payload): void
    {
        $current = $payload['data']['object'];
        $previous = $payload['data']['previous_attributes'] ?? [];

        // Status transition
        $newStatus = $current['status'] ?? null;
        $prevStatus = $previous['status'] ?? null;

        if ($prevStatus !== null && $prevStatus !== $newStatus) {
            match ($newStatus) {
                'active' => SubscriptionActivated::dispatch($user, $subscription, $payload),
                'past_due' => SubscriptionPastDue::dispatch($user, $subscription, $payload),
                'paused' => SubscriptionPaused::dispatch($user, $subscription, $payload),
                default => null,
            };
        }

        // Price change (an item swapped); a quantity change alone is not a plan change
        $previousPrice = data_get($previous, 'items.data.0.price.id');
        $currentPrice = data_get($current, 'items.data.0.price.id');

        if ($previousPrice !== null && $currentPrice !== null && $previousPrice !== $currentPrice) {
            $from = PlanProviderPrice::where('provider_price_id', $previousPrice)->first()?->plan;
            $to = PlanProviderPrice::where('provider_price_id', $currentPrice)->first()?->plan;
            $direction = $from && $to
                ? ($from->compareTo($to) > 0 ? PlanChangeResult::DOWNGRADE : PlanChangeResult::UPGRADE)
                : null;

            SubscriptionPlanChanged::dispatch($user, $subscription, $from, $to, $direction, $payload);
        }

        // Card set after creation (Checkout) or replaced (billing portal): no status change involved
        if (array_key_exists('default_payment_method', $previous)
            && ($current['default_payment_method'] ?? null) !== $previous['default_payment_method']) {
            SubscriptionPaymentMethodChanged::dispatch($user, $subscription, $payload);
        }

        // cancel_at_period_end transition
        if (array_key_exists('cancel_at_period_end', $previous)) {
            $wasScheduled = (bool) $previous['cancel_at_period_end'];
            $isScheduled = (bool) ($current['cancel_at_period_end'] ?? false);

            if (! $wasScheduled && $isScheduled) {
                SubscriptionCancelScheduled::dispatch($user, $subscription, $payload);
            } elseif ($wasScheduled && ! $isScheduled) {
                SubscriptionResumed::dispatch($user, $subscription, $payload);
            }
        }
    }

    private function resolveUser(array $payload): ?Model
    {
        $stripeCustomerId = $payload['data']['object']['customer'] ?? null;
        if (! $stripeCustomerId) {
            return null;
        }

        // Same billable model SubscriptionService uses, so Team/Company billables resolve too.
        $userModel = config('subkit.billable_model')
            ?? config('auth.providers.users.model');

        return $userModel::where('stripe_id', $stripeCustomerId)->first();
    }

    private function resolveSubscription(Model $user, array $payload): ?CashierSubscription
    {
        $stripeSubscriptionId = $payload['data']['object']['id'] ?? null;
        if (! $stripeSubscriptionId) {
            return null;
        }

        return $user->subscriptions()->where('stripe_id', $stripeSubscriptionId)->first();
    }
}
