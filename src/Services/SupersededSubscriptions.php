<?php

namespace SubKit\Services;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Laravel\Cashier\Subscription as CashierSubscription;
use SubKit\Events\SubscriptionPlanChanged;
use Throwable;

/**
 * Safety net for "one live subscription per group". The normal way to move between plans is
 * SubscriptionService::changePlan(); this class cleans up what slips through (two open checkouts,
 * an old checkout link, a subscription made in the provider's dashboard).
 *
 * A local ($0 demo) subscription is ended in the database. A real one is cancelled at the provider
 * immediately and without a refund: working out a prorated refund is not this class's job.
 * A subscription that is already cancelled at period end (`ends_at` set) is left to run out.
 */
class SupersededSubscriptions
{
    public function __construct(
        private readonly ProviderRegistry $registry,
        private readonly SubscriptionService $subscriptions,
    ) {}

    /**
     * End the other live subscriptions of $keep's group.
     *
     * @return Collection<int, CashierSubscription> the subscriptions that were ended
     */
    public function endSupersededBy(Model $billable, CashierSubscription $keep, bool $local = true, bool $paid = true): Collection
    {
        $others = $this->candidates($billable, $keep->type)
            ->reject(fn (CashierSubscription $s) => $s->id === $keep->id)
            ->filter(fn (CashierSubscription $s) => LocalSubscriptions::isLocal($s) ? $local : $paid);

        return $this->endAll($billable, $others, $keep);
    }

    /**
     * Leave one live subscription per group: a real one before a local one, then the newest
     * (on a tie the higher tier). With $dryRun nothing changes and the subscriptions that would be ended are returned.
     *
     * @return Collection<int, CashierSubscription>
     */
    public function sweep(Model $billable, bool $dryRun = false): Collection
    {
        $ended = collect();

        foreach ($this->candidates($billable)->groupBy('type') as $group) {
            if ($group->count() < 2) {
                continue;
            }

            $keep = $this->keeper($group);
            $others = $group->reject(fn (CashierSubscription $s) => $s->id === $keep->id);

            $ended = $ended->concat($dryRun ? $others : $this->endAll($billable, $others, $keep));
        }

        return $ended->values();
    }

    /**
     * Live subscriptions that are not already winding down.
     *
     * @return Collection<int, CashierSubscription>
     */
    private function candidates(Model $billable, ?string $group = null): Collection
    {
        return LocalSubscriptions::live($billable, $group)->filter(fn (CashierSubscription $s) => $s->ends_at === null);
    }

    /** @param  Collection<int, CashierSubscription>  $group */
    private function keeper(Collection $group): CashierSubscription
    {
        return $group->sortBy([
            fn ($a, $b) => LocalSubscriptions::isLocal($a) <=> LocalSubscriptions::isLocal($b),
            fn ($a, $b) => $b->created_at <=> $a->created_at,
            fn ($a, $b) => ($this->subscriptions->planOfSubscription($b)?->tier ?? 0) <=> ($this->subscriptions->planOfSubscription($a)?->tier ?? 0),
            fn ($a, $b) => $b->id <=> $a->id,
        ])->first();
    }

    /**
     * @param  Collection<int, CashierSubscription>  $others
     * @return Collection<int, CashierSubscription>
     */
    private function endAll(Model $billable, Collection $others, CashierSubscription $keep): Collection
    {
        $ended = $others->filter(fn (CashierSubscription $old) => $this->end($billable, $old, $keep))->values();

        if ($ended->isNotEmpty() && method_exists($billable, 'flushCapabilitiesCache')) {
            $billable->flushCapabilitiesCache();
        }

        return $ended;
    }

    private function end(Model $billable, CashierSubscription $old, CashierSubscription $keep): bool
    {
        if (LocalSubscriptions::isLocal($old)) {
            LocalSubscriptions::end($old);

            return true;
        }

        try {
            $this->registry->resolve('stripe')->cancelSubscription($old, true);
        } catch (Throwable $e) {
            // Do not fail the webhook that told us about the new subscription: `sweep` can retry later.
            report($e);

            return false;
        }

        $from = $this->subscriptions->planOfSubscription($old);
        $to = $this->subscriptions->planOfSubscription($keep);

        SubscriptionPlanChanged::dispatch(
            $billable,
            $old,
            $from,
            $to,
            $from && $to ? ($from->compareTo($to) > 0 ? PlanChangeResult::DOWNGRADE : PlanChangeResult::UPGRADE) : null,
            ['subkit_replaced_by' => $keep->stripe_id, 'subkit_reason' => 'superseded'],
        );

        return true;
    }
}
