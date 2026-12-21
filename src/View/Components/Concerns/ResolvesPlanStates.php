<?php

namespace SubKit\View\Components\Concerns;

use Carbon\CarbonInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Laravel\Cashier\Subscription as CashierSubscription;
use SubKit\Models\Plan;
use SubKit\Services\LocalSubscriptions;
use SubKit\Services\SubscriptionService;

/**
 * How each plan card relates to what the billable already pays for, so a card can say
 * "Current plan" / "Upgrade" / "Downgrade" instead of starting a second subscription.
 */
trait ResolvesPlanStates
{
    /**
     * The billable whose plans are compared: the one named by `company-id`, else the request's billable
     * (resolveBillableUsing(), else the user), only if the host's rule lets the user `view` it.
     */
    protected function resolveViewBillable(?string $companyId): ?Model
    {
        if (auth()->user() === null) {
            return null;
        }

        try {
            return app(SubscriptionService::class)->resolveBillable(request(), $companyId, SubscriptionService::ABILITY_VIEW);
        } catch (AuthorizationException) {
            return null;
        }
    }

    /**
     * @param  iterable<Plan>  $plans
     * @return array<int, array{state: string, subscription_id: int, effective_at: ?CarbonInterface, pending_plan: ?string}> keyed by plan id; plans without a state are left out
     *
     * States: `current`, `scheduled` (a downgrade to this plan is waiting), `upgrade`, `downgrade`,
     * `unavailable` (cannot be switched to, e.g. a free plan over a paid subscription). A plan in a
     * group where the billable has no subscription, or only a local demo one, has no state: it is
     * bought through checkout as usual.
     */
    protected function planStates(iterable $plans, ?Model $billable, string $provider): array
    {
        if ($billable === null) {
            return [];
        }

        $service = app(SubscriptionService::class);
        $perGroup = [];
        $states = [];

        foreach ($plans as $plan) {
            if (! array_key_exists($plan->group, $perGroup)) {
                $subscription = $service->currentSubscription($billable, $plan->group);
                $perGroup[$plan->group] = $subscription === null ? null : [
                    'subscription' => $subscription,
                    'plan' => $service->planOfSubscription($subscription),
                    'pending' => $service->scheduledPlanChange($subscription),
                ];
            }

            $group = $perGroup[$plan->group];

            if ($group === null || $group['plan'] === null) {
                continue;
            }

            /** @var CashierSubscription $subscription */
            $subscription = $group['subscription'];
            $current = $group['plan'];
            $pending = $group['pending'];
            $base = ['subscription_id' => $subscription->id, 'effective_at' => null, 'pending_plan' => null];

            if ($current->is($plan)) {
                $states[$plan->id] = ['state' => 'current', 'pending_plan' => $pending?->plan->name, 'effective_at' => $pending?->effective_at] + $base;

                continue;
            }

            // A demo (local) subscription moves to another plan through checkout.
            if (LocalSubscriptions::isLocal($subscription)) {
                continue;
            }

            if ($pending !== null && $pending->plan_id === $plan->id) {
                $states[$plan->id] = ['state' => 'scheduled', 'effective_at' => $pending->effective_at] + $base;
            } elseif ($plan->providerPrice($provider) === null) {
                $states[$plan->id] = ['state' => 'unavailable'] + $base;
            } else {
                $states[$plan->id] = ['state' => $current->compareTo($plan) > 0 ? 'downgrade' : 'upgrade'] + $base;
            }
        }

        return $states;
    }
}
