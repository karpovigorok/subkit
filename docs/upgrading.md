# Upgrading

Notes for upgrading between SubKit versions. See [CHANGELOG.md](../CHANGELOG.md) for the full list of changes.

## v4.0.0-beta.1

This is a pre-release of 4.0.0. The final 4.0.0 may still change the provider contract (see ADR-004: a provider-neutral subscription record and capability interfaces), so pin the beta explicitly (`composer require karpovigorok/subkit:4.0.0-beta.1`) and read this section again at 4.0.0.

- **New migrations**: `group` and `tier` columns on `subkit_plans`, and the `subkit_scheduled_plan_changes` table. Re-publish and run them:

  ```bash
  php artisan vendor:publish --tag=subkit-migrations
  php artisan migrate
  ```

- **Custom payment providers must update their adapter** (breaking). `PaymentProviderContract` changed again; an adapter that is not updated fails with a fatal error when the class loads. Providers that only use the bundled Stripe adapter need no change.

  - `createCheckoutSession()` takes a trailing `string $type = 'default'`: the subscription type, which is the plan's `group`.
  - New methods: `cancelSubscription(CashierSubscription $subscription, bool $immediately = false)`, `resumeSubscription(CashierSubscription $subscription)`, `changePlan(CashierSubscription $subscription, string $newPriceId)`, `schedulePlanChange(...)` (returns the `CarbonInterface` when it takes effect), `cancelScheduledPlanChange(...)` and `previewPlanChange(CashierSubscription $subscription, string $priceId, bool $immediately): PlanChangePreview`. See [Changing plans](plan-changes.md).

- **Checkout refuses a second subscription in a group.** `SubKit::checkout()` throws `PlanChangeRequiredException` (web: back with an error; API: `409` with `change_plan_url`) when the billable already has a live paid subscription in the plan's group. Point upgrade buttons at `change-plan`; the pricing table and personal offers do this on their own now.

- **Private plans are enforced on the server** (behaviour change). `checkout()` and `changePlan()` refuse a private plan that is not assigned to the billable. Before, any active plan could be taken by posting its code. If you sell a private plan by code from your own code, create its `PlanAssignment` for the billable first (see [Private plans](private-plans.md#assignment-is-enforced-on-the-server)). Private plans assigned to a billable now also appear in `availablePlanChanges()`.

- **Published or custom themes must be updated by hand.** The widgets now show "Current plan" / "Upgrade" / "Downgrade", a waiting downgrade and the result of a plan change. A theme copied into `resources/views/vendor/subkit/themes/<name>/` keeps its old markup and shows none of it (the buttons still start a checkout, which is refused when the billable already pays for a plan of the group). Port three small changes from the bundled `default` theme: in `components/plan-card.blade.php` render `partials/plan-state-cta` when `$planState` is set; in `pricing-table.blade.php` pass `'planState' => $planStates[$plan->id] ?? null` to the card and `@include('subkit::partials.flash')`; in `manage-subscriptions.blade.php` add the flash include and the pending-change block with the "Keep current plan" form; in `personal-offers.blade.php` render the partial for `$planStates[$offer->id]`. See `git show` of the "Show plan state in widgets" commit for the exact diff.

- **Webhooks.** Add `subscription_schedule.released` and `subscription_schedule.canceled` in Stripe (see [Stripe setup](stripe.md)).

- **New ability `change_plan`** for `authorizeBillableUsing()`. A rule that does not match on the ability string treats it like the others; a `match` with a strict `default` already covers it.

- **`cancel()` / `resume()` act on the subscription you pass**, not on `subscription('default')`.

- **Capabilities.** An unknown or missing subscription gives `subkit.free_limits` (default `[]`); `trialing` and `past_due` count; the cache key is `subkit.capabilities.{morph class}.{id}`. A host that builds this key itself must follow the new format.

- **Superseded subscriptions.** A newly created paid subscription now also cancels another live paid subscription of the same group at Stripe, without a refund (`subkit.end_superseded_paid_subscriptions`, default `true`), and a demo plan ends only in its own group. The command `subkit:end-superseded-local-plans` is now `subkit:end-superseded-subscriptions` (old name kept as an alias). Run it with `--dry-run` once to see what existing data it would touch.

- **Card details.** `pm_type` / `pm_last_four` are copied from the subscription's default payment method (`subkit.sync_payment_method_from_subscription`, default `true`).

## v3.0.0

- **New migrations** (Top-ups, provider-neutral Top-ups). Re-publish and run them:

  ```bash
  php artisan vendor:publish --tag=subkit-migrations
  php artisan migrate
  ```

- **New models have no policy, so they are open in the admin.** If you registered policies for SubKit's models earlier, add one for `TopUp` and `TopUpProviderPrice` (and for `PlanAssignment` if you have not), or add a fail-closed `Gate::before`. Filament allows every action on a model without a policy. See [Access control](access-control.md).

- **Custom payment providers must update their adapter.** `PaymentProviderContract` changed in two places; an adapter that is not updated fails with a fatal error when the class loads. Providers that only use the bundled Stripe adapter need no change.

  1. `createCheckoutSession()` takes a trailing `array $extras = []`:

     ```php
     public function createCheckoutSession(
         Model $user,
         string $priceId,
         string $successUrl,
         string $cancelUrl,
         ?int $trialDays = null,
         array $options = [],
         array $extras = [],   // new
     ): string;
     ```

     `$extras` is the validated output of the [checkout hook](checkout-hook.md) and may contain `metadata`, `transfer_data` and `application_fee_percent`. It is `[]` when no hook is registered. Apply what your provider supports and ignore the rest.

  2. New method `createTopUpCheckoutSession()`, called by `SubKit::topUpCheckout()` for one-off [Top-ups](top-ups.md). Return the redirect URL of a one-time (non-subscription) checkout:

     ```php
     public function createTopUpCheckoutSession(
         Model $user,
         \SubKit\Models\TopUp $topUp,   // provider-neutral: name, display amount, currency
         string $priceId,               // this provider's own reference for the Top-up
         string $successUrl,
         string $cancelUrl,
         array $extras = [],            // metadata, transfer_data, application_fee_amount
     ): string;
     ```

     `$extras['metadata']` already contains SubKit's reserved keys (`subkit_kind`, `topup_code`). Pass it through to the provider so your webhook handler can recognise the purchase. If your provider does not support Top-ups, throw an exception here.

- **Identity is server-side.** API and form endpoints act for `$request->user()`; there is no `user_id` parameter. Add authentication middleware to `subkit.api.middleware` (see [REST API](api.md)). Acting for a company requires `SubKit::authorizeBillableUsing()`, and `SubKit::resolveBillableUsing()` names a default billable such as the current team (see [B2B](b2b.md)).
