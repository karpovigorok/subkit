<?php

namespace SubKit\Services;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Laravel\Cashier\Subscription;

/**
 * Local subscriptions are the $0 plans created without Stripe (`stripe_id` = `local_<uuid>`).
 * They stand in until the billable pays; this class owns that convention in one place.
 */
final class LocalSubscriptions
{
    public const ID_PREFIX = 'local_';

    /**
     * SQL LIKE pattern for local subscription ids. `_` is a wildcard here on purpose:
     * escaping it is not portable (SQLite needs ESCAPE), and Stripe ids start with `sub_`.
     */
    public const ID_LIKE = 'local_%';

    /** Statuses of a subscription that still gives access (together with an `ends_at` that is empty or in the future). */
    public const LIVE_STATUSES = ['active', 'trialing', 'past_due'];

    public static function isLocal(Subscription $subscription): bool
    {
        return str_starts_with((string) $subscription->stripe_id, self::ID_PREFIX);
    }

    /**
     * The billable's subscriptions that still give access: a live status and an `ends_at` that is
     * empty or in the future (a cancellation at period end counts until then). Optionally one group.
     *
     * @return Collection<int, Subscription>
     */
    public static function live(Model $billable, ?string $group = null): Collection
    {
        return $billable->subscriptions()
            ->whereIn('stripe_status', self::LIVE_STATUSES)
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', now()))
            ->when($group !== null, fn ($q) => $q->where('type', $group))
            ->get();
    }

    /**
     * The one subscription that counts out of several: a real (Stripe) one before a local one, then
     * the newest (created_at, then id). Never row order.
     *
     * @param  Collection<int, Subscription>  $subscriptions
     */
    public static function preferred(Collection $subscriptions): ?Subscription
    {
        return $subscriptions
            ->sortBy([
                fn ($a, $b) => self::isLocal($a) <=> self::isLocal($b),
                fn ($a, $b) => $b->created_at <=> $a->created_at,
                fn ($a, $b) => $b->id <=> $a->id,
            ])
            ->first();
    }

    /** End one local subscription (database only; there is nothing at the provider). */
    public static function end(Subscription $subscription): void
    {
        $subscription->forceFill(['stripe_status' => 'canceled', 'ends_at' => now()])->save();
    }

    /**
     * End every active local subscription of the billable (of one group, when given) and flush its capabilities cache.
     *
     * @return int number of subscriptions ended
     */
    public static function endAllFor(Model $billable, ?string $group = null): int
    {
        $ended = 0;

        $billable->subscriptions()
            ->where('stripe_id', 'like', self::ID_LIKE)
            ->where('stripe_status', 'active')
            ->whereNull('ends_at')
            ->when($group !== null, fn ($q) => $q->where('type', $group))
            ->get()
            ->each(function (Subscription $subscription) use (&$ended): void {
                self::end($subscription);
                $ended++;
            });

        if ($ended > 0 && method_exists($billable, 'flushCapabilitiesCache')) {
            $billable->flushCapabilitiesCache();
        }

        return $ended;
    }
}
