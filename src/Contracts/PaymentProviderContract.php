<?php

namespace SubKit\Contracts;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Laravel\Cashier\Subscription as CashierSubscription;
use SubKit\Exceptions\PlanChangeException;
use SubKit\Models\TopUp;
use SubKit\Services\PlanChangePreview;

interface PaymentProviderContract
{
    /**
     * Unique identifier for this provider, e.g. "stripe".
     */
    public function name(): string;

    /**
     * Create a hosted checkout session and return the redirect URL.
     *
     * @param  array<string, mixed>  $options  Provider-specific overrides passed to the checkout builder.
     * @param  array<string, mixed>  $extras  Validated output of the checkout hook (metadata, transfer_data,
     *                                        application_fee_percent). See SubKit\Checkout\CheckoutOptions.
     * @param  string  $type  Cashier subscription type: the plan's group.
     */
    public function createCheckoutSession(
        Model $user,
        string $priceId,
        string $successUrl,
        string $cancelUrl,
        ?int $trialDays = null,
        array $options = [],
        array $extras = [],
        string $type = 'default',
    ): string;

    /**
     * Create a hosted one-off (non-subscription) checkout session for a Top-up and return the redirect URL.
     *
     * The adapter receives the provider-neutral Top-up (name, display amount, currency) and this provider's
     * own reference for it ($priceId), so providers without a price catalog can build the payment themselves.
     *
     * @param  array<string, mixed>  $extras  Validated hook output, with SubKit's reserved metadata already merged
     *                                        (metadata, transfer_data, application_fee_amount).
     */
    public function createTopUpCheckoutSession(
        Model $user,
        TopUp $topUp,
        string $priceId,
        string $successUrl,
        string $cancelUrl,
        array $extras = [],
    ): string;

    /**
     * Cancel this specific subscription (a billable can hold several).
     * $immediately = false  →  cancel at period end (grace period)
     * $immediately = true   →  cancel right now
     */
    public function cancelSubscription(CashierSubscription $subscription, bool $immediately = false): void;

    /**
     * Resume this specific subscription, which is on a grace period (scheduled to cancel at period end).
     */
    public function resumeSubscription(CashierSubscription $subscription): void;

    /**
     * Switch the subscription to another price right now, prorating and invoicing the difference.
     * The plan must stay unchanged when the payment fails.
     *
     * @throws PlanChangeException when the payment fails.
     */
    public function changePlan(CashierSubscription $subscription, string $newPriceId): void;

    /**
     * Keep the current price until the end of the paid period, then switch to $newPriceId with no
     * charge or refund. Replaces a change scheduled earlier. Returns when the new price starts.
     */
    public function schedulePlanChange(CashierSubscription $subscription, string $newPriceId): CarbonInterface;

    /**
     * Drop a change scheduled by schedulePlanChange(); a no-op when none is pending.
     */
    public function cancelScheduledPlanChange(CashierSubscription $subscription): void;

    /**
     * What switching to $newPriceId would cost: right now ($immediately) or at the end of the period.
     */
    public function previewPlanChange(CashierSubscription $subscription, string $newPriceId, bool $immediately): PlanChangePreview;

    /**
     * Create a billing portal session and return its URL.
     */
    public function createBillingPortalSession(Model $user, string $returnUrl): string;
}
