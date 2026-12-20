<?php

namespace SubKit\Services;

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
     * End every active local subscription of the billable and flush its capabilities cache.
     *
     * @return int number of subscriptions ended
     */
    public static function endAllFor(Model $billable): int
    {
        $ended = 0;

        $billable->subscriptions()
            ->where('stripe_id', 'like', self::ID_LIKE)
            ->where('stripe_status', 'active')
            ->whereNull('ends_at')
            ->get()
            ->each(function (Subscription $subscription) use (&$ended): void {
                $subscription->forceFill(['stripe_status' => 'canceled', 'ends_at' => now()])->save();
                $ended++;
            });

        if ($ended > 0 && method_exists($billable, 'flushCapabilitiesCache')) {
            $billable->flushCapabilitiesCache();
        }

        return $ended;
    }
}
