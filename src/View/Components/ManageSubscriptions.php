<?php

namespace SubKit\View\Components;

use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use SubKit\Models\Plan;
use SubKit\Models\PlanProviderPrice;
use SubKit\Services\SubscriptionService;

class ManageSubscriptions extends BaseSubscriptionComponent
{
    public readonly bool $isGuest;

    public readonly Collection $subscriptions;

    public readonly array $nextBillingDates;

    public readonly array $plans;

    public function __construct(
        private readonly SubscriptionService $service,
        ?string $theme = null,
        public readonly string $returnUrl = '',
        public readonly ?string $guestRedirectUrl = null,
        public readonly ?string $companyId = null,
    ) {
        parent::__construct($theme ?? 'default');

        $user = auth()->user();

        $this->isGuest = $user === null;

        $billable = $this->resolveBillable($service);

        $this->subscriptions = $billable !== null
            ? $service->forUser($billable)
            : new Collection;

        $this->nextBillingDates = $this->resolveNextBillingDates();
        $this->plans = $this->resolvePlans();
    }

    /**
     * The billable whose subscriptions are listed: the one named by the `company-id` prop, else the one
     * the cancel / resume / portal actions act for (resolveBillableUsing(), else the authenticated user).
     * A billable other than the user's own is listed only if the host's authorizeBillableUsing() rule
     * lets the user `view` it. Null for guests and for anyone not allowed.
     */
    private function resolveBillable(SubscriptionService $service): ?Model
    {
        if (auth()->user() === null) {
            return null;
        }

        try {
            return $service->resolveBillable(request(), $this->companyId, SubscriptionService::ABILITY_VIEW);
        } catch (AuthorizationException) {
            return null;
        }
    }

    protected function componentName(): string
    {
        return 'manage-subscriptions';
    }

    protected function getThemeData(): array
    {
        return [
            'theme' => $this->theme,
            'isGuest' => $this->isGuest,
            'subscriptions' => $this->subscriptions,
            'nextBillingDates' => $this->nextBillingDates,
            'plans' => $this->plans,
            'returnUrl' => $this->returnUrl,
            'guestRedirectUrl' => $this->guestRedirectUrl,
        ];
    }

    private function resolveNextBillingDates(): array
    {
        $dates = [];

        foreach ($this->subscriptions as $subscription) {
            if (! $subscription->active() || $subscription->ends_at) {
                continue;
            }

            try {
                $stripe = $subscription->asStripeSubscription();
                $periodEnd = $stripe->items->data[0]->current_period_end ?? null;
                $dates[$subscription->id] = $periodEnd ? Carbon::createFromTimestamp($periodEnd) : null;
            } catch (\Throwable) {
                // leave this subscription out of the dates map
            }
        }

        return $dates;
    }

    private function resolvePlans(): array
    {
        $plans = [];

        foreach ($this->subscriptions as $subscription) {
            $price = (string) $subscription->stripe_price;

            // Local ($0) subscriptions store `local:{plan code}` instead of a provider price id.
            $plans[$subscription->id] = str_starts_with($price, 'local:')
                ? Plan::where('code', substr($price, 6))->first()
                : PlanProviderPrice::where('provider_price_id', $price)->first()?->plan;
        }

        return $plans;
    }
}
