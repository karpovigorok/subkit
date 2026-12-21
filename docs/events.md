# Listening to subscription events

SubKit delegates all webhook processing to Cashier. To react to lifecycle changes, listen to Cashier's `WebhookHandled` event in your `AppServiceProvider`:

```php
use Laravel\Cashier\Events\WebhookHandled;

Event::listen(WebhookHandled::class, function (WebhookHandled $event) {
    if ($event->payload['type'] === 'customer.subscription.deleted') {
        // revoke access, send email, etc.
    }
});
```


## Top-up purchases

One-off Top-up purchases emit SubKit's own provider-neutral `TopUpPurchased` event. See [Top-ups](top-ups.md#3-grant-what-was-bought).


## SubKit events

SubKit turns the relevant Stripe webhooks into its own events (namespace `SubKit\Events`). The subscription events carry the billable (`$event->user`), the Cashier subscription (may be `null`) and the webhook `$payload`:

`SubscriptionCreated`, `SubscriptionActivated`, `SubscriptionTrialStarted`, `SubscriptionPastDue`, `SubscriptionPaused`, `SubscriptionCancelScheduled`, `SubscriptionCanceled`, `SubscriptionResumed`, `SubscriptionPaymentMethodChanged` and `SubscriptionPlanChanged`. `TopUpPurchased` has its own shape, see [Top-ups](top-ups.md#3-grant-what-was-bought).

### SubscriptionPlanChanged

Dispatched when the price of a subscription changes: an upgrade, a downgrade that reached the end of the period, a swap made in the Stripe dashboard, or a subscription cancelled because a newer one replaced it (see [Changing plans](plan-changes.md#two-subscriptions-in-one-group-safety-net)). A quantity change alone does not dispatch it.

```php
use SubKit\Events\SubscriptionPlanChanged;

Event::listen(SubscriptionPlanChanged::class, function (SubscriptionPlanChanged $event) {
    $event->user;          // the billable
    $event->subscription;  // Cashier subscription
    $event->from;          // ?Plan (null when the price matches no plan)
    $event->to;            // ?Plan
    $event->direction;     // 'upgrade', 'downgrade' or null when it cannot be told
    $event->payload;       // webhook payload; ['subkit_replaced_by' => ..., 'subkit_reason' => 'superseded'] for a replaced subscription
});
```

Events that Cashier does not handle itself (top-ups, `subscription_schedule.*`) arrive through `WebhookReceived`; SubKit listens to both.
