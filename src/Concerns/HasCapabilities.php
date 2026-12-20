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
            "subkit.capabilities.{$this->getKey()}",
            300,
            fn () => $this->resolveCapabilities()
        );
    }

    public function flushCapabilitiesCache(): void
    {
        Cache::forget("subkit.capabilities.{$this->getKey()}");
    }

    private function resolveCapabilities(): array
    {
        $empty = ['limits' => []];

        // A billable can briefly hold several active subscriptions (a local demo plus a paid one).
        // The real subscription wins over a local one, then the newest; never row order.
        $subscription = $this->subscriptions()
            ->where('stripe_status', 'active')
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
