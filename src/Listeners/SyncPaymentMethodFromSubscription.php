<?php

namespace SubKit\Listeners;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use SubKit\Events\SubscriptionActivated;
use SubKit\Events\SubscriptionCreated;
use SubKit\Events\SubscriptionPaymentMethodChanged;
use SubKit\Services\LocalSubscriptions;
use SubKit\Services\StripePaymentMethods;

/**
 * Stripe Checkout stores the card as the subscription's default_payment_method, not in the
 * customer's invoice settings, so Cashier's customer-based sync leaves pm_type / pm_last_four
 * empty ("no card on file" after a successful payment). Copy the card from the subscription.
 * Controlled by `subkit.sync_payment_method_from_subscription`.
 */
class SyncPaymentMethodFromSubscription
{
    public function __construct(private readonly StripePaymentMethods $paymentMethods) {}

    public function handle(SubscriptionCreated|SubscriptionActivated|SubscriptionPaymentMethodChanged $event): void
    {
        if (! config('subkit.sync_payment_method_from_subscription', true)) {
            return;
        }

        $billable = $event->user;

        // Only billables with Cashier's pm_* columns can store a card label.
        if (! method_exists($billable, 'findPaymentMethod') || ! Schema::connection($billable->getConnectionName())->hasColumn($billable->getTable(), 'pm_type')) {
            return;
        }

        if (! $event->subscription || LocalSubscriptions::isLocal($event->subscription)) {
            return;
        }

        $paymentMethodId = $event->payload['data']['object']['default_payment_method'] ?? null;

        if (! is_string($paymentMethodId) || $paymentMethodId === '') {
            return;
        }

        try {
            $paymentMethod = $this->paymentMethods->find($billable, $paymentMethodId);

            if (! $paymentMethod) {
                return;
            }

            $type = $paymentMethod->type;

            $billable->forceFill([
                'pm_type' => $type === 'card' ? $paymentMethod->card->brand : $type,
                'pm_last_four' => $paymentMethod->{$type}->last4 ?? null,
            ])->save();
        } catch (\Throwable $e) {
            // A webhook must not fail because the card label could not be fetched.
            Log::warning('Could not sync the payment method from the subscription.', [
                'billable' => $billable::class.'#'.$billable->getKey(),
                'error' => $e->getMessage(),
            ]);
        }
    }
}
