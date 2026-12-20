<?php

namespace SubKit\Concerns;

use Illuminate\Support\Facades\Cache;
use SubKit\Models\Plan;
use SubKit\Services\LocalSubscriptions;

/**
 * Backend-only trait for host-app billable models (User, Team, etc.).
 *
 * Exposes technical limits for the model's active subscription plan.
 * Features (marketing/UI) are intentionally excluded — use the PricingTable
 * component for feature display; use this trait for engine logic.
 *
 * Usage:
 *   use SubKit\Concerns\HasCapabilities;
 *
 *   class User extends Authenticatable {
 *       use Billable, HasCapabilities;
 *   }
 *
 * Cache is flushed automatically when a subscription webhook is received,
 * provided 'subkit.billable_model' is set in config/subkit.php.
 */
trait HasCapabilities
{
    public function getCapabilities(): array
    {
        return Cache::remember(
            $this->capabilitiesCacheKey(),
            300,
            fn () => $this->resolveCapabilities()
        );
    }

    public function flushCapabilitiesCache(): void
    {
        Cache::forget($this->capabilitiesCacheKey());
    }

    /** Includes the model type: User #1 and Team #1 must not share a cache entry. */
    protected function capabilitiesCacheKey(): string
    {
        return 'subkit.capabilities.'.$this->getMorphClass().'.'.$this->getKey();
    }

    /**
     * Limits of a billable without a usable subscription (fail-closed): `subkit.free_limits`.
     * Empty by default, which hosts may read as "no limits"; configure it to restrict.
     */
    private function freeCapabilities(): array
    {
        return ['limits' => (array) config('subkit.free_limits', [])];
    }

    private function resolveCapabilities(): array
    {
        $empty = $this->freeCapabilities();

        // A billable can briefly hold several active subscriptions (a local demo plus a paid one).
        // The real subscription wins over a local one, then the newest; never row order.
        $subscription = $this->subscriptions()
            ->whereIn('stripe_status', ['active', 'trialing', 'past_due'])
            // A subscription cancelled at period end still counts until `ends_at` passes.
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', now()))
            ->get()
            ->sortBy([
                fn ($a, $b) => LocalSubscriptions::isLocal($a) <=> LocalSubscriptions::isLocal($b),
                fn ($a, $b) => $b->created_at <=> $a->created_at,
                fn ($a, $b) => $b->id <=> $a->id,
            ])
            ->first();

        if (! $subscription) {
            return $empty;
        }

        $stripePrice = $subscription->items->first()?->stripe_price
            ?? $subscription->stripe_price;

        if (! $stripePrice) {
            return $empty;
        }

        if (str_starts_with($stripePrice, 'local:')) {
            $plan = Plan::where('code', substr($stripePrice, 6))
                ->with('limits')
                ->first();
        } else {
            $plan = Plan::whereHas(
                'providerPrices',
                fn ($q) => $q->where('provider_price_id', $stripePrice)
            )->with('limits')->first();
        }

        if (! $plan) {
            return $empty;
        }

        return [
            'limits' => $plan->limits
                ->mapWithKeys(fn ($limit) => [$limit->key => $limit->casted_value])
                ->toArray(),
        ];
    }
}
