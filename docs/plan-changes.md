# Changing plans

A billable holds **one live subscription per plan group**. Moving from Starter to Pro changes the price of the existing subscription; it does not open a second one. See [Plan groups and tiers](plans.md#plan-groups-and-tiers) for how groups and tiers are set.

## Upgrade and downgrade

`Plan::compareTo()` ranks plans by `tier`, then by monthly-equivalent price (a yearly price is divided by 12). A higher rank is an upgrade.

| Direction | What happens | Money |
|-----------|--------------|-------|
| **Upgrade** | The price is swapped now. | Stripe prorates the unused time and invoices the difference immediately. If the payment fails, nothing changes and the user sees an error. Inside a trial nothing is invoiced. |
| **Downgrade** | Scheduled for the end of the paid period (a Stripe Subscription Schedule). Until then the user keeps the current plan. | No refund, no proration. |
| Same plan | Cancels a scheduled downgrade ("Keep current plan"). | None |
| Equal rank | Treated as an upgrade (switches now). | Prorated like an upgrade. |

A scheduled downgrade is stored in `subkit_scheduled_plan_changes`, so widgets can show "Changes to Starter on Jan 20" without asking Stripe. It is cleared when the price changes, the subscription ends, an upgrade replaces it, or the user keeps the current plan.

## From PHP

```php
use SubKit\Facades\SubKit;
use SubKit\Exceptions\PlanChangeException;

$subscription = SubKit::currentSubscription($team);          // group 'default'
$subscription = SubKit::currentSubscription($team, 'addons'); // another group
$plan         = SubKit::currentPlan($team);

// Plans the billable can move to, split by direction
['upgrades' => $up, 'downgrades' => $down] = SubKit::availablePlanChanges($subscription);

// What an upgrade would charge now (changes nothing)
$preview = SubKit::previewPlanChange($subscription, 'pro');
$preview->amountDue;   // minor units
$preview->currency;
$preview->immediate;   // false for a downgrade
$preview->effectiveAt;

try {
    $result = SubKit::changePlan($subscription, 'pro');
    $result->status;      // 'changed', 'scheduled' or 'unchanged'
    $result->direction;   // 'upgrade' or 'downgrade'
    $result->effectiveAt; // set when scheduled
} catch (PlanChangeException $e) {
    // $e->getMessage() is safe to show to the user
}
```

`PlanChangeException` is thrown when the plan is unknown or inactive, belongs to another group, is private and not assigned to the billable, has no price at the provider, when the current subscription is a local demo plan (it needs checkout, not a change), and when the provider cannot take the payment.

`SubKit::checkout()` for a group where the billable already has a live paid subscription throws `PlanChangeRequiredException` (it carries `subscription` and `planCode`) instead of opening a second subscription. The bundled endpoints handle it for you.

A **local ($0 demo) subscription** is not changed in place: choosing a paid plan goes through checkout, and when the paid subscription is created the demo one ends.

## From the widgets

`<x-subkit::pricing-table>` and `<x-subkit::personal-offers>` read the billable's subscription in each plan's group (the billable is the `company-id` prop, else `resolveBillableUsing()`, else the user). For a plan card they show:

- **Current plan**: a disabled button, plus "Changes to Starter on Jan 20" if a downgrade is waiting;
- **Upgrade** / **Downgrade**: a form posting to `subkit.manage.change-plan`, with a browser confirmation (without an amount; use the preview endpoint for your own UI);
- **Starts Jan 20**: the plan a downgrade is scheduled for;
- the usual checkout button when the billable has no paid subscription in the group, or only a demo one.

A plan without a price at the provider shows no button over a paid subscription.

`<x-subkit::manage-subscriptions>` shows one current subscription per group (cancelled, ended and superseded ones are hidden; add `show-history` to list everything), the pending downgrade and a **Keep current plan** button. Success and error messages from plan changes appear above the widget in every theme.

## Authorization

Changing a plan asks your `authorizeBillableUsing()` rule for the `change_plan` ability. Without a rule only the billable's own user may act. See [B2B usage](b2b.md#roles-the-ability-argument).

## Events

A change of price, whoever made it (SubKit, the Stripe dashboard, a schedule reaching its date), dispatches [`SubscriptionPlanChanged`](events.md#subscriptionplanchanged). A Stripe `customer.subscription.updated` webhook also flushes the capabilities cache, so `getCapabilities()` follows the new plan.

## Two subscriptions in one group (safety net)

Races (two open checkouts, an old checkout link) can still produce a second subscription. When a new paid subscription is created, SubKit ends the other live subscriptions of **its group**:

- a local demo subscription ends in the database (`subkit.end_local_plans_on_paid`, default `true`);
- another paid subscription is cancelled at Stripe immediately, **without a refund** (`subkit.end_superseded_paid_subscriptions`, default `true`). `SubscriptionPlanChanged` is dispatched for it with `subkit_replaced_by` in the payload.

A subscription already set to cancel at the end of the period is left to run out. A Stripe error is reported with `report()` and does not fail the webhook.

To clean up existing data:

```bash
php artisan subkit:end-superseded-subscriptions --dry-run
php artisan subkit:end-superseded-subscriptions
```

It keeps one live subscription per group (a real one before a local one, then the newest, on a tie the higher tier) and ends the rest. The old name `subkit:end-superseded-local-plans` still works. It needs `subkit.billable_model`.

## Limits of the current version

- Moving from a paid plan to a $0 plan is not supported (`PlanChangeException`); cancel the subscription instead.
- 3-D Secure / SCA is not handled: a payment that needs customer action is treated as failed and the plan stays unchanged.
- `getCapabilities()` still resolves one subscription across all groups.
